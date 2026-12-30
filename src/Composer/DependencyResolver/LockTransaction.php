<?php declare(strict_types=1);

/*
 * This file is part of Composer.
 *
 * (c) Nils Adermann <naderman@naderman.de>
 *     Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Composer\DependencyResolver;

use Composer\Exception\SecurityException;
use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Package\Package;
use Composer\Pcre\Preg;
use Composer\Repository\ComposerRepository;
use Composer\Util\Perforce;
use Composer\Util\Url;

/**
 * @author Nils Adermann <naderman@naderman.de>
 * @internal
 */
class LockTransaction extends Transaction
{
    /**
     * packages in current lock file, platform repo or otherwise present
     *
     * Indexed by spl_object_id
     *
     * @var array<int, BasePackage>
     */
    protected $presentMap;

    /**
     * Packages which cannot be mapped, platform repo, root package, other fixed repos
     *
     * Indexed by package id
     *
     * @var array<int, BasePackage>
     */
    protected $unlockableMap;

    /**
     * @var array{dev: BasePackage[], non-dev: BasePackage[], all: BasePackage[]}
     */
    protected $resultPackages;

    /**
     * @param array<int, BasePackage> $presentMap
     * @param array<int, BasePackage> $unlockableMap
     */
    public function __construct(Pool $pool, array $presentMap, array $unlockableMap, Decisions $decisions)
    {
        $this->presentMap = $presentMap;
        $this->unlockableMap = $unlockableMap;

        $this->setResultPackages($pool, $decisions);
        foreach ($this->resultPackages['all'] as $package) {
            self::validateLocalPaths($package);
        }
        parent::__construct($this->presentMap, $this->resultPackages['all']);
    }

    /**
     * Local paths are only meant for packages from local repositories, and once in the lock file
     * the package's origin is lost, so remote ones are refused before they are locked.
     *
     * @internal
     * @throws SecurityException
     */
    public static function validateLocalPaths(BasePackage $package): void
    {
        $repo = $package->getRepository();
        if ($package instanceof AliasPackage || !$repo instanceof ComposerRepository || !Preg::isMatch('{^https?://}i', $repo->getRepoConfig()['url'])) {
            return;
        }

        if (strtolower(trim((string) $package->getDistType())) === 'path') {
            throw new SecurityException($package->getPrettyName().' from '.$repo->getRepoName().' has a path dist, which is only allowed in local repositories.');
        }

        // these are checked before placeholders are expanded, as the values used when installing from the lock file can differ
        $urls = [
            'source.url' => [$package->getSourceUrl()],
            'dist.url' => [$package->getDistUrl()],
            'source mirror' => array_column($package->getSourceMirrors() ?? [], 'url'),
            'dist mirror' => array_column($package->getDistMirrors() ?? [], 'url'),
        ];
        foreach ($urls as $field => $fieldUrls) {
            $isDist = 0 === strpos($field, 'dist');
            foreach ($fieldUrls as $url) {
                if ($url !== null && $url !== '' && !($isDist ? self::isRemoteDistUrl($url) : self::isRemoteSourceUrl($url, (string) $package->getSourceType()))) {
                    throw new SecurityException($package->getPrettyName().' from '.$repo->getRepoName().' has a '.$field.' which is not a supported remote URL, local paths are only allowed in local repositories: '.Url::sanitize($url));
                }
            }
        }
    }

    /**
     * This has to be an allowlist, as PHP treats URLs with an unknown scheme as local paths. That includes ftps if openssl is missing.
     */
    private static function isRemoteDistUrl(string $url): bool
    {
        return Preg::isMatch('{^(?:https?|ftp)://}i', $url);
    }

    /**
     * VCS clients may treat anything they do not know as a local path, including known schemes in uppercase
     */
    private static function isRemoteSourceUrl(string $url, string $type): bool
    {
        switch (strtolower($type)) {
            case 'perforce':
                return Perforce::isValidPort($url);
            case 'git':
                return Preg::isMatch('{^(?:
                    (?:https?|ssh|git|git\+ssh|ssh\+git|codecommit)://
                    | codecommit::[a-z0-9-]+://
                    | (?!file:)[^\s/\\\\:%][^/\\\\:%]+:(?!:|//) # host:path, with 2+ chars to exclude windows drive letters
                    | (?:[^\s/\\\\:%]+@)?\[[0-9a-fA-F:.]+\]: # [ipv6]:path
                )}x', $url);
            case 'hg':
                return Preg::isMatch('{^(?:https?|static-http|ssh)://}', $url);
            case 'svn':
                return Preg::isMatch('{^(?:https?|svn(?:\+[a-z0-9-]+)?)://}', $url);
            default:
                return Preg::isMatch('{^(?:https?|ssh)://}', $url);
        }
    }

    // TODO make this a bit prettier instead of the two text indexes?

    public function setResultPackages(Pool $pool, Decisions $decisions): void
    {
        $this->resultPackages = ['all' => [], 'non-dev' => [], 'dev' => []];
        foreach ($decisions as $i => $decision) {
            $literal = $decision[Decisions::DECISION_LITERAL];

            if ($literal > 0) {
                $package = $pool->literalToPackage($literal);

                $this->resultPackages['all'][] = $package;
                if (!isset($this->unlockableMap[$package->id])) {
                    $this->resultPackages['non-dev'][] = $package;
                }
            }
        }
    }

    public function setNonDevPackages(LockTransaction $extractionResult): void
    {
        $packages = $extractionResult->getNewLockPackages(false);

        $this->resultPackages['dev'] = $this->resultPackages['non-dev'];
        $this->resultPackages['non-dev'] = [];

        // A package and its aliases share a name.
        $indicesByName = [];
        foreach ($this->resultPackages['dev'] as $i => $package) {
            $indicesByName[$package->getName()][] = $i;
        }

        foreach ($packages as $package) {
            $name = $package->getName();
            foreach ($indicesByName[$name] ?? [] as $i) {
                $this->resultPackages['non-dev'][] = $this->resultPackages['dev'][$i];
                unset($this->resultPackages['dev'][$i]);
            }
            unset($indicesByName[$name]);
        }
    }

    // TODO additionalFixedRepository needs to be looked at here as well?
    /**
     * @return BasePackage[]
     */
    public function getNewLockPackages(bool $devMode, bool $updateMirrors = false): array
    {
        $packages = [];
        foreach ($this->resultPackages[$devMode ? 'dev' : 'non-dev'] as $package) {
            if ($package instanceof AliasPackage) {
                continue;
            }

            // if we're just updating mirrors we need to reset everything to the same as currently "present" packages' references to keep the lock file as-is
            if ($updateMirrors === true && !array_key_exists(spl_object_id($package), $this->presentMap)) {
                $package = $this->updateMirrorAndUrls($package);
            }

            $packages[] = $package;
        }

        return $packages;
    }

    /**
     * Try to return the original package from presentMap with updated URLs/mirrors
     *
     * If the type of source/dist changed, then we do not update those and keep them as they were
     */
    private function updateMirrorAndUrls(BasePackage $package): BasePackage
    {
        foreach ($this->presentMap as $presentPackage) {
            if ($package->getName() !== $presentPackage->getName()) {
                continue;
            }

            if ($package->getVersion() !== $presentPackage->getVersion()) {
                continue;
            }

            if ($presentPackage->getSourceReference() === null) {
                // dist-only packages keep their locked dist reference, except path repos whose metadata is local and always refreshed
                if ($presentPackage->getDistReference() === null || $presentPackage->getDistType() === 'path' || $package->getDistType() === 'path') {
                    continue;
                }
            } elseif ($presentPackage->getSourceType() !== $package->getSourceType()) {
                continue;
            } elseif ($presentPackage instanceof Package) {
                $presentPackage->setSourceUrl($package->getSourceUrl());
                $presentPackage->setSourceMirrors($package->getSourceMirrors());
            }

            // if the dist type changed, we only update the source url/mirrors
            if ($presentPackage->getDistType() !== $package->getDistType()) {
                return $presentPackage;
            }

            if ($package->getDistUrl() !== null && $presentPackage->getDistReference() !== null) {
                if ($presentPackage->getDistReference() === $package->getDistReference()) {
                    // same archive, so the new url (and checksum) can be used as is
                    $presentPackage->setDistUrl($package->getDistUrl());
                    if ($presentPackage instanceof Package) {
                        $presentPackage->setDistSha1Checksum($package->getDistSha1Checksum());
                    }
                } else {
                    // update dist url if it is in a known format, if the reference can't be swapped the new url points at the new archive so the locked one is kept
                    $newUrl = Package::replaceDistUrlReference($package->getDistUrl(), $presentPackage->getDistReference(), $count);
                    if ($newUrl !== null && $count > 0 && $newUrl !== $presentPackage->getDistUrl()) {
                        $presentPackage->setDistUrl($newUrl);
                        if ($presentPackage instanceof Package) {
                            // the checksum belonged to the archive at the old url
                            $presentPackage->setDistSha1Checksum(null);
                        }
                    }
                }
            }
            $presentPackage->setDistMirrors($package->getDistMirrors());

            return $presentPackage;
        }

        return $package;
    }

    /**
     * Checks which of the given aliases from composer.json are actually in use for the lock file
     * @param list<array{package: string, version: string, alias: string, alias_normalized: string}> $aliases
     * @return list<array{package: string, version: string, alias: string, alias_normalized: string}>
     */
    public function getAliases(array $aliases): array
    {
        $usedAliases = [];

        foreach ($this->resultPackages['all'] as $package) {
            if ($package instanceof AliasPackage) {
                foreach ($aliases as $index => $alias) {
                    if ($alias['package'] === $package->getName()) {
                        $usedAliases[] = $alias;
                        unset($aliases[$index]);
                    }
                }
            }
        }

        usort($usedAliases, static function ($a, $b): int {
            return strcmp($a['package'], $b['package']);
        });

        return $usedAliases;
    }
}
