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
    /** @var array<int, true> */
    private static $activeSelections = [];
    /** @var bool|null */
    private static $supportsWeakReference = null;
    /** @var bool|null */
    private static $supportsWeakMap = null;
    /** @var object|null WeakMap<DefaultPolicy, WeakMap<Pool, \stdClass>> on PHP 8.0+ */
    private static $weakMapCaches = null;
    /** @var array<int, array{owner: object, pool: object, prev: int, next: int}> */
    private static $weakRefCaches = [];
    /** @var int|null */
    private static $weakRefSweepCursor = null;
    /** @var bool */
    private static $weakRefSweeping = false;

    /** @var bool */
    private $preferStable;
    /** @var bool */
    private $preferLowest;
    /** @var bool */
    private $preferDevOverPrerelease;
    /** @var array<string, string>|null */
    private $preferredVersions;
    /** @var array<string, non-empty-list<int>>|null */
    private $preferredPackageResultCachePerPool = [];
    /** @var array<string, int>|null */
    private $sortingCachePerPool = [];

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

        // dev versions need to be compared as branches via matchSpecific's special treatment, the rest can be optimized with compiling matcher
        if (($a->isDev() && str_starts_with($a->getVersion(), 'dev-')) || ($b->isDev() && str_starts_with($b->getVersion(), 'dev-'))) {
            $constraint = new Constraint($operator, $b->getVersion());
            $version = new Constraint('==', $a->getVersion());

            return $constraint->matchSpecific($version, true);
        }

        return CompilingMatcher::match(new Constraint($operator, $b->getVersion()), Constraint::OP_EQ, $a->getVersion());
    }

    /**
     * @param  non-empty-list<int>  $literals
     * @return non-empty-list<int>
     */
    public function selectPreferredPackages(Pool $pool, array $literals, ?string $requiredPackage = null): array
    {
        if (self::$supportsWeakReference === null || self::$supportsWeakMap === null) {
            $hasMethods = static function (string $checkFn, string $className, string ...$methods): bool {
                if (!\function_exists($checkFn)) {
                    return false;
                }
                foreach ($methods as $method) {
                    if (!\method_exists($className, $method)) {
                        return false;
                    }
                }

                return true;
            };
            self::$supportsWeakReference = \PHP_VERSION_ID >= 70400
                && \class_exists(\WeakReference::class, false)
                && $hasMethods('method_exists', \WeakReference::class, 'create', 'get');
            self::$supportsWeakMap = self::$supportsWeakReference
                && \PHP_VERSION_ID >= 80000
                && \class_exists(\WeakMap::class, false)
                && $hasMethods('method_exists', \WeakMap::class, 'offsetExists', 'offsetGet', 'offsetSet', 'offsetUnset');
        }

        if (self::$supportsWeakMap || !self::$supportsWeakReference) {
            if ($this->preferredPackageResultCachePerPool !== []) {
                $this->preferredPackageResultCachePerPool = [];
            }
            if ($this->sortingCachePerPool !== []) {
                $this->sortingCachePerPool = [];
            }
        }

        $policyId = \spl_object_id($this);
        $isNested = isset(self::$activeSelections[$policyId]);
        if (!$isNested) {
            self::$activeSelections[$policyId] = true;
        }

        try {
            sort($literals);
            $requiredPackageKey = $requiredPackage !== null ? ':'.$requiredPackage : '';
            $resultCacheKey = implode(',', $literals).$requiredPackageKey;

            $entry = null;
            $isNewEntry = false;
            $tier2Active = false;
            $tier2Matched = false;

            if (!$isNested) {
                if (self::$supportsWeakMap && \class_exists(\WeakMap::class, false)) {
                    if (self::$weakMapCaches instanceof \WeakMap && self::$weakMapCaches->offsetExists($this)) {
                        $poolMap = self::$weakMapCaches->offsetGet($this);
                        if ($poolMap instanceof \WeakMap && $poolMap->offsetExists($pool)) {
                            $cachedEntry = $poolMap->offsetGet($pool);
                            if ($cachedEntry instanceof \stdClass) {
                                $entry = $cachedEntry;
                            }
                        }
                    }

                    if ($entry !== null) {
                        if (\is_array($entry->results) && isset($entry->results[$resultCacheKey])) {
                            /** @var non-empty-list<int> $cachedResult */
                            $cachedResult = $entry->results[$resultCacheKey];

                            return $cachedResult;
                        }
                    } else {
                        $entry = (object) [];
                        $entry->results = [];
                        $entry->sorting = [];
                        $isNewEntry = true;
                    }
                } elseif (self::$supportsWeakReference && \class_exists(\WeakReference::class, false)) {
                    $tier2Active = true;
                    $unlinkStale = false;
                    $cachedOwnerRef = null;
                    $cachedPoolRef = null;
                    if (isset(self::$weakRefCaches[$policyId])) {
                        $cachedOwnerRef = self::$weakRefCaches[$policyId]['owner'];
                        $cachedPoolRef = self::$weakRefCaches[$policyId]['pool'];
                        if (
                            $cachedOwnerRef instanceof \WeakReference
                            && $cachedPoolRef instanceof \WeakReference
                            && $cachedOwnerRef->get() === $this
                        ) {
                            if ($cachedPoolRef->get() === $pool) {
                                $tier2Matched = true;
                            } elseif ($cachedPoolRef->get() === null) {
                                $unlinkStale = true;
                            }
                        } else {
                            $unlinkStale = true;
                        }
                    } else {
                        if ($this->preferredPackageResultCachePerPool !== []) {
                            $this->preferredPackageResultCachePerPool = [];
                        }
                        if ($this->sortingCachePerPool !== []) {
                            $this->sortingCachePerPool = [];
                        }
                    }

                    if ($unlinkStale) {
                        if (
                            isset(self::$weakRefCaches[$policyId])
                            && self::$weakRefCaches[$policyId]['owner'] === $cachedOwnerRef
                            && self::$weakRefCaches[$policyId]['pool'] === $cachedPoolRef
                        ) {
                            $stalePrev = self::$weakRefCaches[$policyId]['prev'];
                            $staleNext = self::$weakRefCaches[$policyId]['next'];
                            if ($stalePrev === $policyId) {
                                self::$weakRefSweepCursor = null;
                            } else {
                                self::$weakRefCaches[$stalePrev]['next'] = $staleNext;
                                self::$weakRefCaches[$staleNext]['prev'] = $stalePrev;
                                if (self::$weakRefSweepCursor === $policyId) {
                                    self::$weakRefSweepCursor = $staleNext;
                                }
                            }
                            unset(self::$weakRefCaches[$policyId]);
                        }
                        if (!isset(self::$weakRefCaches[$policyId])) {
                            $this->preferredPackageResultCachePerPool = [];
                            $this->sortingCachePerPool = [];
                        }
                    }
                    unset($cachedOwnerRef, $cachedPoolRef);

                    if ($tier2Matched && $this->preferredPackageResultCachePerPool !== null && isset($this->preferredPackageResultCachePerPool[$resultCacheKey])) {
                        return $this->preferredPackageResultCachePerPool[$resultCacheKey];
                    }
                }
            }

            /** @var array<string, int> $stagedSorting */
            $stagedSorting = [];
            $packages = $this->groupLiteralsByName($pool, $literals);

            foreach ($packages as &$nameLiterals) {
                usort($nameLiterals, function ($a, $b) use ($pool, $requiredPackage, $requiredPackageKey, $entry, $tier2Matched, &$stagedSorting): int {
                    $cacheKey = 'i'.$a.'.'.$b.$requiredPackageKey; // i prefix -> ignoreReplace = true

                    if (isset($stagedSorting[$cacheKey])) {
                        return $stagedSorting[$cacheKey];
                    }
                    if ($entry !== null && \is_array($entry->sorting) && isset($entry->sorting[$cacheKey])) {
                        /** @var int $cachedComparison */
                        $cachedComparison = $entry->sorting[$cacheKey];

                        return $cachedComparison;
                    }
                    if ($tier2Matched && $this->sortingCachePerPool !== null && isset($this->sortingCachePerPool[$cacheKey])) {
                        return $this->sortingCachePerPool[$cacheKey];
                    }

                    return $stagedSorting[$cacheKey] = $this->compareByPriority($pool, $pool->literalToPackage($a), $pool->literalToPackage($b), $requiredPackage, true);
                });
            }

            foreach ($packages as &$sortedLiterals) {
                $sortedLiterals = $this->pruneToBestVersion($pool, $sortedLiterals);
                $sortedLiterals = $this->pruneRemoteAliases($pool, $sortedLiterals);
            }

            $selected = array_merge(...array_values($packages));

            // now sort the result across all packages to respect replaces across packages
            usort($selected, function ($a, $b) use ($pool, $requiredPackage, $requiredPackageKey, $entry, $tier2Matched, &$stagedSorting): int {
                $cacheKey = $a.'.'.$b.$requiredPackageKey; // no i prefix -> ignoreReplace = false

                if (isset($stagedSorting[$cacheKey])) {
                    return $stagedSorting[$cacheKey];
                }
                if ($entry !== null && \is_array($entry->sorting) && isset($entry->sorting[$cacheKey])) {
                    /** @var int $cachedComparison */
                    $cachedComparison = $entry->sorting[$cacheKey];

                    return $cachedComparison;
                }
                if ($tier2Matched && $this->sortingCachePerPool !== null && isset($this->sortingCachePerPool[$cacheKey])) {
                    return $this->sortingCachePerPool[$cacheKey];
                }

                return $stagedSorting[$cacheKey] = $this->compareByPriority($pool, $pool->literalToPackage($a), $pool->literalToPackage($b), $requiredPackage);
            });

            if ($entry !== null) {
                if ($entry->sorting === []) {
                    $entry->sorting = $stagedSorting;
                } else {
                    foreach ($stagedSorting as $cacheKey => $comparison) {
                        $entry->sorting[$cacheKey] = $comparison;
                    }
                }
                $entry->results[$resultCacheKey] = $selected;

                if ($isNewEntry && self::$supportsWeakMap && \class_exists(\WeakMap::class, false)) {
                    if (!self::$weakMapCaches instanceof \WeakMap) {
                        self::$weakMapCaches = new \WeakMap();
                    }
                    $poolMap = new \WeakMap();
                    $poolMap->offsetSet($pool, $entry);
                    self::$weakMapCaches->offsetSet($this, $poolMap);
                }
            } elseif ($tier2Active && \class_exists(\WeakReference::class, false)) {
                if ($tier2Matched) {
                    if ($this->sortingCachePerPool === [] || $this->sortingCachePerPool === null) {
                        $this->sortingCachePerPool = $stagedSorting;
                    } else {
                        foreach ($stagedSorting as $cacheKey => $comparison) {
                            $this->sortingCachePerPool[$cacheKey] = $comparison;
                        }
                    }
                    if ($this->preferredPackageResultCachePerPool === null) {
                        $this->preferredPackageResultCachePerPool = [$resultCacheKey => $selected];
                    } else {
                        $this->preferredPackageResultCachePerPool[$resultCacheKey] = $selected;
                    }
                } else {
                    $newOwnerRef = \WeakReference::create($this);
                    $newPoolRef = \WeakReference::create($pool);

                    if (!self::$weakRefSweeping) {
                        self::$weakRefSweeping = true;
                        try {
                            $liveInspected = 0;
                            $totalInspected = 0;
                            $maxTotal = \min(128, \count(self::$weakRefCaches));
                            while ($liveInspected < 8 && $totalInspected < $maxTotal && self::$weakRefSweepCursor !== null) {
                                $sweepId = self::$weakRefSweepCursor;
                                if (!isset(self::$weakRefCaches[$sweepId])) {
                                    self::$weakRefSweepCursor = null;
                                    break;
                                }
                                $totalInspected++;

                                if ($sweepId === $policyId) {
                                    self::$weakRefSweepCursor = self::$weakRefCaches[$sweepId]['next'];
                                    $liveInspected++;
                                    continue;
                                }

                                $ownerRef = self::$weakRefCaches[$sweepId]['owner'];
                                $poolRef = self::$weakRefCaches[$sweepId]['pool'];
                                $owner = $ownerRef instanceof \WeakReference ? $ownerRef->get() : null;
                                $isDeadOwner = !$owner instanceof self;
                                $isDeadPool = !$isDeadOwner && (!$poolRef instanceof \WeakReference || $poolRef->get() === null);

                                if (
                                    isset(self::$weakRefCaches[$sweepId])
                                    && self::$weakRefCaches[$sweepId]['owner'] === $ownerRef
                                    && self::$weakRefCaches[$sweepId]['pool'] === $poolRef
                                ) {
                                    if ($isDeadOwner || $isDeadPool) {
                                        $prevId = self::$weakRefCaches[$sweepId]['prev'];
                                        $nextId = self::$weakRefCaches[$sweepId]['next'];
                                        if ($prevId === $sweepId) {
                                            self::$weakRefSweepCursor = null;
                                        } else {
                                            self::$weakRefCaches[$prevId]['next'] = $nextId;
                                            self::$weakRefCaches[$nextId]['prev'] = $prevId;
                                            if (self::$weakRefSweepCursor === $sweepId) {
                                                self::$weakRefSweepCursor = $nextId;
                                            }
                                        }
                                        unset(self::$weakRefCaches[$sweepId]);
                                        if ($isDeadPool && $owner instanceof self && !isset(self::$weakRefCaches[$sweepId]) && !isset(self::$activeSelections[$sweepId])) {
                                            $owner->preferredPackageResultCachePerPool = [];
                                            $owner->sortingCachePerPool = [];
                                        }
                                    } else {
                                        if (self::$weakRefSweepCursor === $sweepId) {
                                            self::$weakRefSweepCursor = self::$weakRefCaches[$sweepId]['next'];
                                        }
                                        $liveInspected++;
                                    }
                                }
                                unset($ownerRef, $poolRef, $owner);
                            }
                        } finally {
                            self::$weakRefSweeping = false;
                        }
                    }

                    $this->sortingCachePerPool = $stagedSorting;
                    $this->preferredPackageResultCachePerPool = [$resultCacheKey => $selected];

                    if (isset(self::$weakRefCaches[$policyId])) {
                        self::$weakRefCaches[$policyId]['owner'] = $newOwnerRef;
                        self::$weakRefCaches[$policyId]['pool'] = $newPoolRef;
                    } elseif (self::$weakRefSweepCursor === null) {
                        self::$weakRefCaches[$policyId] = [
                            'owner' => $newOwnerRef,
                            'pool' => $newPoolRef,
                            'prev' => $policyId,
                            'next' => $policyId,
                        ];
                        self::$weakRefSweepCursor = $policyId;
                    } else {
                        $cursorId = self::$weakRefSweepCursor;
                        $tailId = self::$weakRefCaches[$cursorId]['prev'];
                        self::$weakRefCaches[$policyId] = [
                            'owner' => $newOwnerRef,
                            'pool' => $newPoolRef,
                            'prev' => $tailId,
                            'next' => $cursorId,
                        ];
                        self::$weakRefCaches[$tailId]['next'] = $policyId;
                        self::$weakRefCaches[$cursorId]['prev'] = $policyId;
                    }
                }
            }

            return $selected;
        } finally {
            if (!$isNested) {
                unset(self::$activeSelections[$policyId]);
            }
        }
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
        foreach ($literals as $i => $literal) {
            if (0 === $i) {
                continue;
            }

            $package = $pool->literalToPackage($literal);

            if ($this->versionCompare($package, $bestPackage, $operator)) {
                $bestPackage = $package;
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
