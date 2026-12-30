<?php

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
     * Indexed by spl_object_hash
     *
     * @var array<string, BasePackage>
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
     * @param array<string, BasePackage> $presentMap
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
     * @return void
     */
    public static function validateLocalPaths(BasePackage $package)
    {
        $repo = $package->getRepository();
        if ($package instanceof AliasPackage || !$repo instanceof ComposerRepository) {
            return;
        }
        $repoConfig = $repo->getRepoConfig();
        if (!Preg::isMatch('{^https?://}i', $repoConfig['url'])) {
            return;
        }

        if (strtolower(trim((string) $package->getDistType())) === 'path') {
            throw new SecurityException($package->getPrettyName().' from '.$repo->getRepoName().' has a path dist, which is only allowed in local repositories.');
        }

        // these are checked before placeholders are expanded, as the values used when installing from the lock file can differ
        $urls = array(
            'source.url' => array($package->getSourceUrl()),
            'dist.url' => array($package->getDistUrl()),
            'source mirror' => array(),
            'dist mirror' => array(),
        );
        foreach (array('source' => $package->getSourceMirrors(), 'dist' => $package->getDistMirrors()) as $type => $mirrors) {
            foreach ((array) $mirrors as $mirror) {
                $urls[$type.' mirror'][] = $mirror['url'];
            }
        }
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
     *
     * @param string $url
     * @return bool
     */
    private static function isRemoteDistUrl($url)
    {
        return Preg::isMatch('{^(?:https?|ftp)://}i', $url);
    }

    /**
     * VCS clients may treat anything they do not know as a local path, including known schemes in uppercase
     *
     * @param string $url
     * @param string $type
     * @return bool
     */
    private static function isRemoteSourceUrl($url, $type)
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
    /**
     * @return void
     */
    public function setResultPackages(Pool $pool, Decisions $decisions)
    {
        $this->resultPackages = array('all' => array(), 'non-dev' => array(), 'dev' => array());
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

    /**
     * @return void
     */
    public function setNonDevPackages(LockTransaction $extractionResult)
    {
        $packages = $extractionResult->getNewLockPackages(false);

        $this->resultPackages['dev'] = $this->resultPackages['non-dev'];
        $this->resultPackages['non-dev'] = array();

        foreach ($packages as $package) {
            foreach ($this->resultPackages['dev'] as $i => $resultPackage) {
                // TODO this comparison is probably insufficient, aliases, what about modified versions? I guess they aren't possible?
                if ($package->getName() == $resultPackage->getName()) {
                    $this->resultPackages['non-dev'][] = $resultPackage;
                    unset($this->resultPackages['dev'][$i]);
                }
            }
        }
    }

    // TODO additionalFixedRepository needs to be looked at here as well?
    /**
     * @param bool $devMode
     * @param bool $updateMirrors
     * @return BasePackage[]
     */
    public function getNewLockPackages($devMode, $updateMirrors = false)
    {
        $packages = array();
        foreach ($this->resultPackages[$devMode ? 'dev' : 'non-dev'] as $package) {
            if (!$package instanceof AliasPackage) {
                // if we're just updating mirrors we need to reset references to the same as currently "present" packages' references to keep the lock file as-is
                // we do not reset references if the currently present package didn't have any, or if the type of VCS has changed
                if ($updateMirrors && !isset($this->presentMap[spl_object_hash($package)])) {
                    foreach ($this->presentMap as $presentPackage) {
                        if ($package->getName() == $presentPackage->getName() && $package->getVersion() == $presentPackage->getVersion()) {
                            if ($presentPackage->getSourceReference() && $presentPackage->getSourceType() === $package->getSourceType()) {
                                $package->setSourceDistReferences($presentPackage->getSourceReference());
                            }
                            if ($presentPackage->getReleaseDate() && $package instanceof Package) {
                                $package->setReleaseDate($presentPackage->getReleaseDate());
                            }
                        }
                    }
                }
                $packages[] = $package;
            }
        }

        return $packages;
    }

    /**
     * Checks which of the given aliases from composer.json are actually in use for the lock file
     * @param array<array{package: string, version: string, alias: string, alias_normalized: string}> $aliases
     * @return array<array{package: string, version: string, alias: string, alias_normalized: string}>
     */
    public function getAliases($aliases)
    {
        $usedAliases = array();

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

        usort($usedAliases, function ($a, $b) {
            return strcmp($a['package'], $b['package']);
        });

        return $usedAliases;
    }
}
