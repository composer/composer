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

use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Package\PackageInterface;
use Composer\Semver\CompilingMatcher;
use Composer\Semver\Constraint\Constraint;
use Composer\Util\Platform;

/**
 * @author Nils Adermann <naderman@naderman.de>
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class DefaultPolicy implements PolicyInterface
{
    /** @var bool */
    private $preferStable;
    /** @var bool */
    private $preferLowest;
    /** @var bool */
    private $preferDevOverPrerelease;
    /** @var array<string, string>|null */
    private $preferredVersions;
    /** @var array<int, array<string, non-empty-list<int>>> */
    private $preferredPackageResultCachePerPool;
    /** @var array<int, array<string, int>> */
    private $sortingCachePerPool;

    /**
     * @param array<string, string>|null $preferredVersions Must be an array of package name => normalized version
     */
    public function __construct(bool $preferStable = false, bool $preferLowest = false, ?array $preferredVersions = null)
    {
        $this->preferStable = $preferStable;
        $this->preferLowest = $preferLowest;
        $this->preferredVersions = $preferredVersions;
        $this->preferDevOverPrerelease = (bool) Platform::getEnv('COMPOSER_PREFER_DEV_OVER_PRERELEASE');
    }

    /**
     * @param string $operator One of Constraint::STR_OP_*
     *
     * @phpstan-param Constraint::STR_OP_* $operator
     */
    public function versionCompare(PackageInterface $a, PackageInterface $b, string $operator): bool
    {
        if ($this->preferStable && ($stabA = $a->getStability()) !== ($stabB = $b->getStability())) {
            if ($this->preferLowest && $this->preferDevOverPrerelease && 'stable' !== $stabA && 'stable' !== $stabB) {
                // When COMPOSER_PREFER_DEV_OVER_PRERELEASE is set and no stable version has been
                // released, "dev" should be considered more stable than "alpha", "beta" or "RC";
                // this allows testing lowest versions with potential fixes applied
                $stabA = 'dev' === $stabA ? 'stable' : $stabA;
                $stabB = 'dev' === $stabB ? 'stable' : $stabB;
            }

            return BasePackage::STABILITIES[$stabA] < BasePackage::STABILITIES[$stabB];
        }

        $verA = $a->getVersion();
        $verB = $b->getVersion();
        $aIsDevBranch = str_starts_with($verA, 'dev-');
        $bIsDevBranch = str_starts_with($verB, 'dev-');

        // dev versions need to be compared as branches via matchSpecific's special treatment
        if (($a->isDev() && $aIsDevBranch) || ($b->isDev() && $bIsDevBranch)) {
            $constraint = new Constraint($operator, $verB);
            $version = new Constraint('==', $verA);

            return $constraint->matchSpecific($version, true);
        }

        if (!$aIsDevBranch && !$bIsDevBranch) {
            return version_compare($verA, $verB, $operator);
        }

        return CompilingMatcher::match(new Constraint($operator, $verB), Constraint::OP_EQ, $verA);
    }

    /**
     * @param  non-empty-list<int>  $literals
     * @return non-empty-list<int>
     */
    public function selectPreferredPackages(Pool $pool, array $literals, ?string $requiredPackage = null): array
    {
        sort($literals);
        $resultCacheKey = implode(',', $literals).':'.$requiredPackage;
        $poolId = spl_object_id($pool);

        if (isset($this->preferredPackageResultCachePerPool[$poolId][$resultCacheKey])) {
            return $this->preferredPackageResultCachePerPool[$poolId][$resultCacheKey];
        }

        $packages = $this->groupLiteralsByName($pool, $literals);

        $isDefaultPolicy = self::class === static::class;
        foreach ($packages as &$nameLiterals) {
            if (\count($nameLiterals) > 1) {
                if ($isDefaultPolicy && $nameLiterals[0] > 0) {
                    // $literals is sorted ascending by literal ID and all packages in $nameLiterals share the same name.
                    // compareByPriority(..., ignoreReplace: true) orders AliasPackage before non-AliasPackage, then by ascending package ID.
                    $aliases = [];
                    $nonAliases = [];
                    foreach ($nameLiterals as $literal) {
                        if ($pool->literalToPackage($literal) instanceof AliasPackage) {
                            $aliases[] = $literal;
                        } else {
                            $nonAliases[] = $literal;
                        }
                    }
                    $nameLiterals = [] === $aliases ? $nonAliases : array_merge($aliases, $nonAliases);
                } else {
                    usort($nameLiterals, function ($a, $b) use ($pool, $requiredPackage, $poolId): int {
                        $cacheKey = 'i'.$a.'.'.$b.':'.$requiredPackage; // i prefix -> ignoreReplace = true

                        if (isset($this->sortingCachePerPool[$poolId][$cacheKey])) {
                            return $this->sortingCachePerPool[$poolId][$cacheKey];
                        }

                        return $this->sortingCachePerPool[$poolId][$cacheKey] = $this->compareByPriority($pool, $pool->literalToPackage($a), $pool->literalToPackage($b), $requiredPackage, true);
                    });
                }

                $nameLiterals = $this->pruneToBestVersion($pool, $nameLiterals);
                $nameLiterals = $this->pruneRemoteAliases($pool, $nameLiterals);
            }
        }
        unset($nameLiterals);

        $selected = \count($packages) === 1
            ? $packages[array_key_first($packages)]
            : array_merge(...array_values($packages));

        // now sort the result across all packages to respect replaces across packages
        if (\count($selected) > 1) {
            usort($selected, function ($a, $b) use ($pool, $requiredPackage, $poolId): int {
                $cacheKey = $a.'.'.$b.':'.$requiredPackage; // no i prefix -> ignoreReplace = false

                if (isset($this->sortingCachePerPool[$poolId][$cacheKey])) {
                    return $this->sortingCachePerPool[$poolId][$cacheKey];
                }

                return $this->sortingCachePerPool[$poolId][$cacheKey] = $this->compareByPriority($pool, $pool->literalToPackage($a), $pool->literalToPackage($b), $requiredPackage);
            });
        }

        return $this->preferredPackageResultCachePerPool[$poolId][$resultCacheKey] = $selected;
    }

    /**
     * @param  non-empty-list<int> $literals
     * @return non-empty-array<string, non-empty-list<int>>
     */
    protected function groupLiteralsByName(Pool $pool, array $literals): array
    {
        $packages = [];
        foreach ($literals as $literal) {
            $packageName = $pool->literalToPackage($literal)->getName();

            if (!isset($packages[$packageName])) {
                $packages[$packageName] = [];
            }
            $packages[$packageName][] = $literal;
        }

        return $packages;
    }

    /**
     * @protected
     */
    public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
    {
        // prefer aliases to the original package
        if ($a->getName() === $b->getName()) {
            $aAliased = $a instanceof AliasPackage;
            $bAliased = $b instanceof AliasPackage;
            if ($aAliased && !$bAliased) {
                return -1; // use a
            }
            if (!$aAliased && $bAliased) {
                return 1; // use b
            }
        }

        if (!$ignoreReplace) {
            // return original, not replaced
            if ($this->replaces($a, $b)) {
                return 1; // use b
            }
            if ($this->replaces($b, $a)) {
                return -1; // use a
            }

            // for replacers not replacing each other, put a higher prio on replacing
            // packages with the same vendor as the required package
            if ($requiredPackage !== null && false !== ($pos = strpos($requiredPackage, '/'))) {
                $requiredVendor = substr($requiredPackage, 0, $pos);

                $aIsSameVendor = strpos($a->getName(), $requiredVendor) === 0;
                $bIsSameVendor = strpos($b->getName(), $requiredVendor) === 0;

                if ($bIsSameVendor !== $aIsSameVendor) {
                    return $aIsSameVendor ? -1 : 1;
                }
            }
        }

        // priority equal, sort by package id to make reproducible
        if ($a->id === $b->id) {
            return 0;
        }

        return ($a->id < $b->id) ? -1 : 1;
    }

    /**
     * Checks if source replaces a package with the same name as target.
     *
     * Replace constraints are ignored. This method should only be used for
     * prioritisation, not for actual constraint verification.
     */
    protected function replaces(BasePackage $source, BasePackage $target): bool
    {
        foreach ($source->getReplaces() as $link) {
            if ($link->getTarget() === $target->getName()
                // && (null === $link->getConstraint() ||
                // $link->getConstraint()->matches(new Constraint('==', $target->getVersion())))) {
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int> $literals
     * @return list<int>
     */
    protected function pruneToBestVersion(Pool $pool, array $literals): array
    {
        if ($this->preferredVersions !== null) {
            $name = $pool->literalToPackage($literals[0])->getName();
            if (isset($this->preferredVersions[$name])) {
                $preferredVersion = $this->preferredVersions[$name];
                $bestLiterals = [];
                foreach ($literals as $literal) {
                    if ($pool->literalToPackage($literal)->getVersion() === $preferredVersion) {
                        $bestLiterals[] = $literal;
                    }
                }
                if (\count($bestLiterals) > 0) {
                    return $bestLiterals;
                }
            }
        }

        $operator = $this->preferLowest ? '<' : '>';
        $bestLiterals = [$literals[0]];
        $bestPackage = $pool->literalToPackage($literals[0]);
        $useFastCompare = self::class === static::class;
        $bestVersion = $bestPackage->getVersion();
        $bestIsDevBranch = str_starts_with($bestVersion, 'dev-');
        $bestStability = $this->preferStable ? $bestPackage->getStability() : null;
        foreach ($literals as $i => $literal) {
            if (0 === $i) {
                continue;
            }

            $package = $pool->literalToPackage($literal);

            if ($useFastCompare) {
                $pkgVersion = $package->getVersion();
                $pkgIsDevBranch = str_starts_with($pkgVersion, 'dev-');

                if (!$bestIsDevBranch && !$pkgIsDevBranch) {
                    if ($this->preferStable && null !== $bestStability) {
                        $pkgStability = $package->getStability();
                        if ($pkgStability !== $bestStability) {
                            $stabA = $pkgStability;
                            $stabB = $bestStability;
                            if ($this->preferLowest && $this->preferDevOverPrerelease && 'stable' !== $stabA && 'stable' !== $stabB) {
                                $stabA = 'dev' === $stabA ? 'stable' : $stabA;
                                $stabB = 'dev' === $stabB ? 'stable' : $stabB;
                            }
                            if (BasePackage::STABILITIES[$stabA] < BasePackage::STABILITIES[$stabB]) {
                                $bestPackage = $package;
                                $bestVersion = $pkgVersion;
                                $bestIsDevBranch = false;
                                $bestStability = $pkgStability;
                                $bestLiterals = [$literal];
                            }
                            continue;
                        }
                    }

                    $cmp = version_compare($pkgVersion, $bestVersion);
                    if ($this->preferLowest ? $cmp < 0 : $cmp > 0) {
                        $bestPackage = $package;
                        $bestVersion = $pkgVersion;
                        $bestIsDevBranch = false;
                        $bestLiterals = [$literal];
                    } elseif (0 === $cmp) {
                        $bestLiterals[] = $literal;
                    }
                    continue;
                }
            }

            if ($this->versionCompare($package, $bestPackage, $operator)) {
                $bestPackage = $package;
                $bestVersion = $package->getVersion();
                $bestIsDevBranch = str_starts_with($bestVersion, 'dev-');
                $bestStability = $this->preferStable ? $package->getStability() : null;
                $bestLiterals = [$literal];
            } elseif ($this->versionCompare($package, $bestPackage, '==')) {
                $bestLiterals[] = $literal;
            }
        }

        return $bestLiterals;
    }

    /**
     * Assumes that locally aliased (in root package requires) packages take priority over branch-alias ones
     *
     * If no package is a local alias, nothing happens
     *
     * @param  list<int> $literals
     * @return list<int>
     */
    protected function pruneRemoteAliases(Pool $pool, array $literals): array
    {
        $hasLocalAlias = false;

        foreach ($literals as $literal) {
            $package = $pool->literalToPackage($literal);

            if ($package instanceof AliasPackage && $package->isRootPackageAlias()) {
                $hasLocalAlias = true;
                break;
            }
        }

        if (!$hasLocalAlias) {
            return $literals;
        }

        $selected = [];
        foreach ($literals as $literal) {
            $package = $pool->literalToPackage($literal);

            if ($package instanceof AliasPackage && $package->isRootPackageAlias()) {
                $selected[] = $literal;
            }
        }

        return $selected;
    }
}
