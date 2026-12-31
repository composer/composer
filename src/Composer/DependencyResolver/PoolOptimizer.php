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
use Composer\Package\Version\VersionParser;
use Composer\Semver\CompilingMatcher;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\Intervals;

/**
 * Optimizes a given pool
 *
 * @author Yanick Witschi <yanick.witschi@terminal42.ch>
 */
class PoolOptimizer
{
    /**
     * @var PolicyInterface
     */
    private $policy;

    /**
     * @var array<int, true>
     */
    private $irremovablePackages = [];

    /**
     * @var array<string, array<string, ConstraintInterface>>
     */
    private $requireConstraintsPerPackage = [];

    /**
     * @var array<string, array<string, ConstraintInterface>>
     */
    private $conflictConstraintsPerPackage = [];

    /**
     * @var array<int, true>
     */
    private $packagesToRemove = [];

    /**
     * @var array<int, BasePackage[]>
     */
    private $aliasesPerPackage = [];

    /**
     * @var array<int, array<string, string>>
     */
    private $removedVersionsByPackage = [];

    public function __construct(PolicyInterface $policy)
    {
        $this->policy = $policy;
    }

    public function optimize(Request $request, Pool $pool): Pool
    {
        $this->prepare($request, $pool);

        $this->optimizeByIdenticalDependencies($request, $pool);

        $this->optimizeImpossiblePackagesAway($request, $pool);

        $optimizedPool = $this->applyRemovalsToPool($pool);

        // No need to run this recursively at the moment
        // because the current optimizations cannot provide
        // even more gains when ran again. Might change
        // in the future with additional optimizations.

        $this->irremovablePackages = [];
        $this->requireConstraintsPerPackage = [];
        $this->conflictConstraintsPerPackage = [];
        $this->packagesToRemove = [];
        $this->aliasesPerPackage = [];
        $this->removedVersionsByPackage = [];

        return $optimizedPool;
    }

    private function prepare(Request $request, Pool $pool): void
    {
        $irremovablePackageConstraintGroups = [];

        // Mark fixed or locked packages as irremovable
        foreach ($request->getFixedOrLockedPackages() as $package) {
            $irremovablePackageConstraintGroups[$package->getName()][] = new Constraint('==', $package->getVersion());
        }

        // Extract requested package requirements
        foreach ($request->getRequires() as $require => $constraint) {
            $this->extractRequireConstraintsPerPackage($require, $constraint);
        }

        // First pass over all packages to extract information and mark package constraints irremovable
        foreach ($pool->getPackages() as $package) {
            // Extract package requirements
            foreach ($package->getRequires() as $link) {
                $this->extractRequireConstraintsPerPackage($link->getTarget(), $link->getConstraint());
            }
            // Extract package conflicts
            foreach ($package->getConflicts() as $link) {
                $this->extractConflictConstraintsPerPackage($link->getTarget(), $link->getConstraint());
            }

            // Keep track of alias packages for every package so if either the alias or aliased is kept
            // we keep the others as they are a unit of packages really
            if ($package instanceof AliasPackage) {
                $this->aliasesPerPackage[$package->getAliasOf()->id][] = $package;
            }
        }

        $irremovablePackageConstraints = [];
        foreach ($irremovablePackageConstraintGroups as $packageName => $constraints) {
            $irremovablePackageConstraints[$packageName] = 1 === \count($constraints) ? $constraints[0] : new MultiConstraint($constraints, false);
        }
        unset($irremovablePackageConstraintGroups);

        // Mark the packages as irremovable based on the constraints
        foreach ($pool->getPackages() as $package) {
            if (!isset($irremovablePackageConstraints[$package->getName()])) {
                continue;
            }

            if (CompilingMatcher::match($irremovablePackageConstraints[$package->getName()], Constraint::OP_EQ, $package->getVersion())) {
                $this->markPackageIrremovable($package);
            }
        }
    }

    private function markPackageIrremovable(BasePackage $package): void
    {
        $this->irremovablePackages[$package->id] = true;
        if ($package instanceof AliasPackage) {
            // recursing here so aliasesPerPackage for the aliasOf can be checked
            // and all its aliases marked as irremovable as well
            $this->markPackageIrremovable($package->getAliasOf());
        }
        if (isset($this->aliasesPerPackage[$package->id])) {
            foreach ($this->aliasesPerPackage[$package->id] as $aliasPackage) {
                $this->irremovablePackages[$aliasPackage->id] = true;
            }
        }
    }

    /**
     * @return Pool Optimized pool
     */
    private function applyRemovalsToPool(Pool $pool): Pool
    {
        $packages = [];
        $removedVersions = [];
        foreach ($pool->getPackages() as $package) {
            if (!isset($this->packagesToRemove[$package->id])) {
                $packages[] = $package;
            } else {
                $removedVersions[$package->getName()][$package->getVersion()] = $package->getPrettyVersion();
            }
        }

        $optimizedPool = new Pool($packages, $pool->getUnacceptableFixedOrLockedPackages(), $removedVersions, $this->removedVersionsByPackage, $pool->getAllPolicyRemovedVersions());

        return $optimizedPool;
    }

    private function optimizeByIdenticalDependencies(Request $request, Pool $pool): void
    {
        $identicalDefinitionsPerPackage = [];
        $requireGroupIds = [];
        $lastRequireGroupId = 0;
        $packageIdsPerRequireGroups = [];

        foreach ($pool->getPackages() as $package) {

            // If that package was already marked irremovable, we can skip
            // the entire process for it
            if (isset($this->irremovablePackages[$package->id])) {
                continue;
            }

            $this->markPackageForRemoval($package->id);

            $dependencyHash = $this->calculateDependencyHash($package);

            $replaceHashParts = [];
            $packageVersion = $package->getVersion();
            foreach ($package->getReplaces() as $link) {
                if (CompilingMatcher::match($link->getConstraint(), Constraint::OP_EQ, $packageVersion)) {
                    // Use the same hash part as the regular require hash because that's what the replacement does
                    $replaceHashParts[] = 'require:' . (string) $link->getConstraint();
                }
            }

            $matchingRequireGroupIds = [];
            foreach ($package->getNames(false) as $packageName) {
                if (!isset($this->requireConstraintsPerPackage[$packageName])) {
                    continue;
                }

                $invariantHashParts = $replaceHashParts;
                if (isset($this->conflictConstraintsPerPackage[$packageName])) {
                    foreach ($this->conflictConstraintsPerPackage[$packageName] as $conflictConstraint) {
                        if (CompilingMatcher::match($conflictConstraint, Constraint::OP_EQ, $packageVersion)) {
                            $invariantHashParts[] = 'conflict:' . (string) $conflictConstraint;
                        }
                    }
                }

                $invariantHash = implode('', $invariantHashParts);
                $addedToInvariantGroup = false;
                foreach ($this->requireConstraintsPerPackage[$packageName] as $requireConstraint) {
                    if (CompilingMatcher::match($requireConstraint, Constraint::OP_EQ, $packageVersion)) {
                        $groupHash = 'require:' . (string) $requireConstraint . $invariantHash;
                        $requireGroupIds[$packageName][$groupHash] = $requireGroupIds[$packageName][$groupHash] ?? ++$lastRequireGroupId;
                        $matchingRequireGroupIds[] = $requireGroupIds[$packageName][$groupHash];
                    } else {
                        // Every non-matching constraint yields the same hash, only add the package to it once
                        if ($addedToInvariantGroup || '' === $invariantHash) {
                            continue;
                        }
                        $addedToInvariantGroup = true;
                        $groupHash = $invariantHash;
                    }

                    $identicalDefinitionsPerPackage[$packageName][$groupHash][$dependencyHash][] = $package->id;
                }
            }

            if (\count($matchingRequireGroupIds) > 0) {
                $packageIdsPerRequireGroups[$package->getName()][$dependencyHash][implode(',', $matchingRequireGroupIds)][] = $package->id;
            }
        }

        foreach ($identicalDefinitionsPerPackage as $packageName => $constraintGroups) {
            foreach ($constraintGroups as $constraintGroup) {
                foreach ($constraintGroup as $packageIds) {
                    $versions = $this->getGroupVersions($pool, $packageIds);

                    // Only one package in this constraint group has the same requirements, we're not allowed to remove that package
                    if (1 === \count($packageIds)) {
                        $this->keepPackageInGroup($pool->packageById($packageIds[0]), $packageName, $versions);
                        continue;
                    }

                    // Otherwise we find out which one is the preferred package in this constraint group which is
                    // then not allowed to be removed either
                    foreach ($this->policy->selectPreferredPackages($pool, $packageIds) as $preferredLiteral) {
                        $this->keepPackageInGroup($pool->literalToPackage($preferredLiteral), $packageName, $versions);
                    }
                }
            }
        }

        foreach ($packageIdsPerRequireGroups as $packageName => $dependencyGroups) {
            foreach ($dependencyGroups as $packageIdsPerGroups) {
                $this->keepPackagesMatchingSeveralGroups($pool, $packageName, $packageIdsPerGroups);
            }
        }
    }

    /**
     * Keeps the preferred one of the packages matching the same require constraints, for every combination of these
     *
     * The preferred packages of the single constraints do not always cover this. With the versions 1.0, 1.2 and 2.0, a locked 1.0
     * is preferred for "^1.0" when doing minimal changes and 2.0 is for ">=1.1", but only 1.2 matches both. The same can happen if 1.0
     * is the only stable one of these with prefer-stable, or if a constraint has a gap like "!=1.3".
     *
     * @param array<int|string, non-empty-list<int>> $packageIdsPerGroups Ids of packages with identical dependencies, indexed by the comma-separated ids of the require groups they are in
     */
    private function keepPackagesMatchingSeveralGroups(Pool $pool, string $packageName, array $packageIdsPerGroups): void
    {
        if (1 === \count($packageIdsPerGroups)) {
            return;
        }

        $groupIds = [];
        $keptPackages = [];
        foreach ($packageIdsPerGroups as $key => $packageIds) {
            $groupIds[$key] = array_flip(explode(',', (string) $key));
            foreach ($packageIds as $packageId) {
                if (!isset($this->packagesToRemove[$packageId])) {
                    $keptPackages[$packageId] = $key;
                }
            }
        }

        // Start with the packages matching the most constraints, as these can be the preferred ones for fewer constraints too
        uasort($groupIds, static function (array $a, array $b): int {
            return \count($b) <=> \count($a);
        });

        foreach ($groupIds as $key => $requiredGroupIds) {
            $packageIds = $packageIdsPerGroups[$key];
            foreach ($keptPackages as $packageId => $keptKey) {
                if ($keptKey !== $key && 0 === \count(array_diff_key($requiredGroupIds, $groupIds[$keptKey]))) {
                    $packageIds[] = $packageId;
                }
            }

            foreach ($this->policy->selectPreferredPackages($pool, $packageIds) as $preferredLiteral) {
                if (isset($this->packagesToRemove[$preferredLiteral])) {
                    $this->keepPackageInGroup($pool->literalToPackage($preferredLiteral), $packageName, $this->getGroupVersions($pool, $packageIds));
                    $keptPackages[$preferredLiteral] = $key;
                }
            }
        }
    }

    private function calculateDependencyHash(BasePackage $package): string
    {
        $hash = '';

        $hashRelevantLinks = [
            'requires' => $package->getRequires(),
            'conflicts' => $package->getConflicts(),
            'replaces' => $package->getReplaces(),
            'provides' => $package->getProvides(),
        ];

        foreach ($hashRelevantLinks as $key => $links) {
            if (0 === \count($links)) {
                continue;
            }

            // start new hash section
            $hash .= $key . ':';

            $subhash = [];

            foreach ($links as $link) {
                // Intervals::compactConstraint() would let equivalent constraints hash the same, but constraints are
                // nearly always written in their compact form already, so it only adds overhead without grouping more packages.
                $subhash[$link->getTarget()] = (string) $link->getConstraint();
            }

            // Sort for best result
            ksort($subhash);

            foreach ($subhash as $target => $constraint) {
                $hash .= $target . '@' . $constraint;
            }
        }

        return $hash;
    }

    private function markPackageForRemoval(int $id): void
    {
        // We are not allowed to remove packages if they have been marked as irremovable
        if (isset($this->irremovablePackages[$id])) {
            throw new \LogicException('Attempted removing a package which was previously marked irremovable');
        }

        $this->packagesToRemove[$id] = true;
    }

    /**
     * @param array<string, string> $versions
     */
    private function keepPackageInGroup(BasePackage $package, string $packageName, array $versions): void
    {
        // Always record versions even if already kept — the package may appear in
        // groups for multiple names (own name + replacement names)
        $this->recordRemovedVersionsForPackage($package, $packageName, $versions);

        // Already marked to keep — version recording done, skip unmarking/alias handling
        if (!isset($this->packagesToRemove[$package->id])) {
            return;
        }

        $this->unmarkPackageForRemoval($package);

        if ($package instanceof AliasPackage) {
            $this->unmarkPackageForRemoval($package->getAliasOf());
            $this->recordRemovedVersionsForPackage($package->getAliasOf(), $packageName, $versions);

            if (isset($this->aliasesPerPackage[$package->getAliasOf()->id])) {
                foreach ($this->aliasesPerPackage[$package->getAliasOf()->id] as $aliasPackage) {
                    $this->unmarkPackageForRemoval($aliasPackage);
                    $this->recordRemovedVersionsForPackage($aliasPackage, $packageName, $versions);
                }
            }

            return;
        }

        if (isset($this->aliasesPerPackage[$package->id])) {
            foreach ($this->aliasesPerPackage[$package->id] as $aliasPackage) {
                $this->unmarkPackageForRemoval($aliasPackage);
                $this->recordRemovedVersionsForPackage($aliasPackage, $packageName, $versions);
            }
        }
    }

    /**
     * @param list<int> $packageIds
     * @return array<string, string>
     */
    private function getGroupVersions(Pool $pool, array $packageIds): array
    {
        $versions = [];
        foreach ($packageIds as $packageId) {
            $groupPackage = $pool->packageById($packageId);
            if ($groupPackage instanceof AliasPackage && $groupPackage->getPrettyVersion() === VersionParser::DEFAULT_BRANCH_ALIAS) {
                $groupPackage = $groupPackage->getAliasOf();
            }
            $versions[$groupPackage->getVersion()] = $groupPackage->getPrettyVersion();
        }

        return $versions;
    }

    private function unmarkPackageForRemoval(BasePackage $package): void
    {
        unset($this->packagesToRemove[$package->id]);
    }

    /**
     * @param array<string, string> $versions
     */
    private function recordRemovedVersionsForPackage(BasePackage $package, string $packageName, array $versions): void
    {
        if (!in_array($packageName, $package->getNames(false), true)) {
            return;
        }

        // array_replace rather than += so the last pretty version wins, like a per-key assignment would
        $id = spl_object_id($package);
        $this->removedVersionsByPackage[$id] = isset($this->removedVersionsByPackage[$id])
            ? array_replace($this->removedVersionsByPackage[$id], $versions)
            : $versions;
    }

    /**
     * Use the list of locked packages to constrain the loaded packages
     * This will reduce packages with significant numbers of historical versions to a smaller number
     * and reduce the resulting rule set that is generated
     */
    private function optimizeImpossiblePackagesAway(Request $request, Pool $pool): void
    {
        if (\count($request->getLockedPackages()) === 0) {
            return;
        }

        $packageIndex = [];

        foreach ($pool->getPackages() as $package) {
            $id = $package->id;

            // Do not remove irremovable packages
            if (isset($this->irremovablePackages[$id])) {
                continue;
            }
            // Do not remove a package aliased by another package, nor aliases
            if (isset($this->aliasesPerPackage[$id]) || $package instanceof AliasPackage) {
                continue;
            }
            // Do not remove locked packages
            if ($request->isFixedPackage($package) || $request->isLockedPackage($package)) {
                continue;
            }

            $packageIndex[$package->getName()][$package->id] = $package;
        }

        $requiredPackageNames = $this->getRequiredPackageNames($request);

        foreach ($request->getLockedPackages() as $package) {
            // Only a locked package required by root, directly or through other such locked packages, is sure to remain installed,
            // others may get uninstalled by the update so do not apply their requirements
            $isUnusedPackage = true;
            foreach ($package->getNames(false) as $packageName) {
                if (isset($requiredPackageNames[$packageName])) {
                    $isUnusedPackage = false;
                    break;
                }
            }

            if ($isUnusedPackage) {
                continue;
            }

            foreach ($package->getRequires() as $link) {
                $require = $link->getTarget();
                if (!isset($packageIndex[$require])) {
                    continue;
                }

                $linkConstraint = $link->getConstraint();
                foreach ($packageIndex[$require] as $id => $requiredPkg) {
                    if (false === CompilingMatcher::match($linkConstraint, Constraint::OP_EQ, $requiredPkg->getVersion())) {
                        $this->markPackageForRemoval($id);
                        unset($packageIndex[$require][$id]);
                    }
                }
            }
        }
    }

    /**
     * Returns the names required by root, directly or through the requirements of the locked packages it requires
     *
     * Packages being updated are not followed, as the update may pick a version which does not have the same requirements.
     *
     * @return array<string, true>
     */
    private function getRequiredPackageNames(Request $request): array
    {
        $lockedPackagesPerName = [];
        foreach ($request->getLockedPackages() as $package) {
            foreach ($package->getNames(false) as $name) {
                $lockedPackagesPerName[$name][] = $package;
            }
        }

        $requiredNames = [];
        $names = array_keys($request->getRequires());
        while (\count($names) > 0) {
            $name = array_pop($names);
            if (isset($requiredNames[$name])) {
                continue;
            }

            $requiredNames[$name] = true;
            foreach ($lockedPackagesPerName[$name] ?? [] as $package) {
                foreach ($package->getRequires() as $link) {
                    $names[] = $link->getTarget();
                }
            }
        }

        return $requiredNames;
    }

    /**
     * Disjunctive require constraints need to be considered in their own group. E.g. "^2.14 || ^3.3" needs to generate
     * two require constraint groups in order for us to keep the best matching package for "^2.14" AND "^3.3" as otherwise, we'd
     * only keep either one which can cause trouble (e.g. when using --prefer-lowest).
     *
     * @return void
     */
    private function extractRequireConstraintsPerPackage(string $package, ConstraintInterface $constraint)
    {
        foreach ($this->expandDisjunctiveMultiConstraints($constraint) as $expanded) {
            $this->requireConstraintsPerPackage[$package][(string) $expanded] = $expanded;
        }
    }

    /**
     * Disjunctive conflict constraints need to be considered in their own group. E.g. "^2.14 || ^3.3" needs to generate
     * two conflict constraint groups in order for us to keep the best matching package for "^2.14" AND "^3.3" as otherwise, we'd
     * only keep either one which can cause trouble (e.g. when using --prefer-lowest).
     *
     * @return void
     */
    private function extractConflictConstraintsPerPackage(string $package, ConstraintInterface $constraint)
    {
        foreach ($this->expandDisjunctiveMultiConstraints($constraint) as $expanded) {
            $this->conflictConstraintsPerPackage[$package][(string) $expanded] = $expanded;
        }
    }

    /**
     * @return ConstraintInterface[]
     */
    private function expandDisjunctiveMultiConstraints(ConstraintInterface $constraint)
    {
        $constraint = Intervals::compactConstraint($constraint);

        if ($constraint instanceof MultiConstraint && $constraint->isDisjunctive()) {
            // No need to call ourselves recursively here because Intervals::compactConstraint() ensures that there
            // are no nested disjunctive MultiConstraint instances possible
            return $constraint->getConstraints();
        }

        // Regular constraints and conjunctive MultiConstraints
        return [$constraint];
    }
}
