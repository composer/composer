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

namespace Composer\Package\Version;

use Composer\Filter\PlatformRequirementFilter\IgnoreAllPlatformRequirementFilter;
use Composer\Filter\PlatformRequirementFilter\IgnoreListPlatformRequirementFilter;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterFactory;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterInterface;
use Composer\IO\IOInterface;
use Composer\Package\BasePackage;
use Composer\Package\AliasPackage;
use Composer\Package\PackageInterface;
use Composer\Composer;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Dumper\ArrayDumper;
use Composer\Pcre\Preg;
use Composer\Policy\CooldownPolicyConfig;
use Composer\DependencyResolver\PolicyRemovalReason;
use Composer\Repository\RepositorySet;
use Composer\Repository\PlatformRepository;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;

/**
 * Selects the best possible version for a package
 *
 * @author Ryan Weaver <ryan@knpuniversity.com>
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class VersionSelector
{
    /** @var RepositorySet */
    private $repositorySet;

    /** @var array<string, ConstraintInterface[]> */
    private $platformConstraints = [];

    /** @var VersionParser */
    private $parser;

    /** @var ?CooldownPolicyConfig */
    private $cooldown;

    /** @var ?array{package: PackageInterface, releaseDate: \DateTimeInterface} */
    private $firstClearingWithheldCandidate = null;

    /** @var list<array{package: PackageInterface, releaseDate: \DateTimeInterface}> */
    private $withheldCandidates = [];

    /** @var list<PackageInterface> */
    private $platformRejectedCandidates = [];

    /**
     * @param PlatformRepository   $platformRepo If passed in, the versions found will be filtered against their requirements to eliminate any not matching the current platform packages
     * @param CooldownPolicyConfig $cooldown     If passed in, versions still within the configured cooldown are skipped
     */
    public function __construct(RepositorySet $repositorySet, ?PlatformRepository $platformRepo = null, ?CooldownPolicyConfig $cooldown = null)
    {
        $this->repositorySet = $repositorySet;
        $this->cooldown = $cooldown;
        if ($platformRepo) {
            foreach ($platformRepo->getPackages() as $package) {
                $this->platformConstraints[$package->getName()][] = new Constraint('==', $package->getVersion());
            }
        }
    }

    /**
     * Given a package name and optional version, returns the latest PackageInterface
     * that matches.
     *
     * @param PlatformRequirementFilterInterface|bool|string[] $platformRequirementFilter
     * @param IOInterface|null                                 $io                        If passed, warnings will be output there in case versions cannot be selected due to platform requirements
     * @param callable(PackageInterface):bool|bool             $showWarnings
     * @return PackageInterface|false
     */
    public function findBestCandidate(string $packageName, ?string $targetPackageVersion = null, string $preferredStability = 'stable', $platformRequirementFilter = null, int $repoSetFlags = 0, ?IOInterface $io = null, $showWarnings = true)
    {
        if (!isset(BasePackage::STABILITIES[$preferredStability])) {
            // If you get this, maybe you are still relying on the Composer 1.x signature where the 3rd arg was the php version
            throw new \UnexpectedValueException('Expected a valid stability name as 3rd argument, got '.$preferredStability);
        }

        if (null === $platformRequirementFilter) {
            $platformRequirementFilter = PlatformRequirementFilterFactory::ignoreNothing();
        } elseif (!($platformRequirementFilter instanceof PlatformRequirementFilterInterface)) {
            trigger_error('VersionSelector::findBestCandidate with ignored platform reqs as bool|array is deprecated since Composer 2.2, use an instance of PlatformRequirementFilterInterface instead.', E_USER_DEPRECATED);
            $platformRequirementFilter = PlatformRequirementFilterFactory::fromBoolOrList($platformRequirementFilter);
        }

        $constraint = $targetPackageVersion ? $this->getParser()->parseConstraints($targetPackageVersion) : null;
        $candidates = $this->repositorySet->findPackages(strtolower($packageName), $constraint, $repoSetFlags);

        $minPriority = BasePackage::STABILITIES[$preferredStability];
        usort($candidates, static function (PackageInterface $a, PackageInterface $b) use ($minPriority): int {
            $aPriority = $a->getStabilityPriority();
            $bPriority = $b->getStabilityPriority();

            // A is less stable than our preferred stability,
            // and B is more stable than A, select B
            if ($minPriority < $aPriority && $bPriority < $aPriority) {
                return 1;
            }

            // A is less stable than our preferred stability,
            // and B is less stable than A, select A
            if ($minPriority < $aPriority && $aPriority < $bPriority) {
                return -1;
            }

            // A is more stable than our preferred stability,
            // and B is less stable than preferred stability, select A
            if ($minPriority >= $aPriority && $minPriority < $bPriority) {
                return -1;
            }

            // select highest version of the two
            return version_compare($b->getVersion(), $a->getVersion());
        });

        $this->firstClearingWithheldCandidate = null;
        $this->withheldCandidates = [];
        $this->platformRejectedCandidates = [];
        if ($this->cooldown !== null && $this->cooldown->hasCooldown() && $this->cooldown->block) {
            $candidates = $this->filterCooldownCandidates($this->cooldown, $candidates, $io, $showWarnings);
        }

        if (count($this->platformConstraints) > 0 && !($platformRequirementFilter instanceof IgnoreAllPlatformRequirementFilter)) {
            /** @var array<string, true> $alreadyWarnedNames */
            $alreadyWarnedNames = [];
            /** @var array<string, true> $alreadySeenNames */
            $alreadySeenNames = [];

            foreach ($candidates as $pkg) {
                $reqs = $pkg->getRequires();
                $skip = false;
                foreach ($reqs as $name => $link) {
                    if (!PlatformRepository::isPlatformPackage($name) || $platformRequirementFilter->isIgnored($name)) {
                        continue;
                    }
                    if (isset($this->platformConstraints[$name])) {
                        foreach ($this->platformConstraints[$name] as $providedConstraint) {
                            if ($link->getConstraint()->matches($providedConstraint)) {
                                // constraint satisfied, go to next require
                                continue 2;
                            }
                            if ($platformRequirementFilter instanceof IgnoreListPlatformRequirementFilter && $platformRequirementFilter->isUpperBoundIgnored($name)) {
                                $filteredConstraint = $platformRequirementFilter->filterConstraint($name, $link->getConstraint());
                                if ($filteredConstraint->matches($providedConstraint)) {
                                    // constraint satisfied with the upper bound ignored, go to next require
                                    continue 2;
                                }
                            }
                        }

                        // constraint not satisfied
                        $reason = 'is not satisfied by your platform';
                    } else {
                        // Package requires a platform package that is unknown on current platform.
                        // It means that current platform cannot validate this constraint and so package is not installable.
                        $reason = 'is missing from your platform';
                    }

                    $isLatestVersion = !isset($alreadySeenNames[$pkg->getName()]);
                    $alreadySeenNames[$pkg->getName()] = true;
                    if ($io !== null && ($showWarnings === true || (is_callable($showWarnings) && $showWarnings($pkg)))) {
                        $isFirstWarning = !isset($alreadyWarnedNames[$pkg->getName().'/'.$link->getTarget()]);
                        $alreadyWarnedNames[$pkg->getName().'/'.$link->getTarget()] = true;
                        $latest = $isLatestVersion ? "'s latest version" : '';
                        $io->writeError(
                            '<warning>Cannot use '.$pkg->getPrettyName().$latest.' '.$pkg->getPrettyVersion().' as it '.$link->getDescription().' '.$link->getTarget().' '.$link->getPrettyConstraint().' which '.$reason.'.</>',
                            true,
                            $isFirstWarning ? IOInterface::NORMAL : IOInterface::VERBOSE
                        );
                    }

                    // skip candidate
                    $skip = true;
                }

                if ($skip) {
                    $this->platformRejectedCandidates[] = $pkg;
                    continue;
                }

                $package = $pkg;
                break;
            }
        } else {
            $package = count($candidates) > 0 ? $candidates[0] : null;
        }

        if (!isset($package)) {
            return false;
        }

        // if we end up with 9999999-dev as selected package, make sure we use the original version instead of the alias
        if ($package instanceof AliasPackage && $package->getVersion() === VersionParser::DEFAULT_BRANCH_ALIAS) {
            $package = $package->getAliasOf();
        }

        return $package;
    }

    /**
     * Returns the candidate withheld by the cooldown in the last findBestCandidate() call that becomes available first
     *
     * @return ?array{package: PackageInterface, releaseDate: \DateTimeInterface}
     * @internal
     */
    public function getFirstClearingWithheldCandidate(): ?array
    {
        return $this->firstClearingWithheldCandidate;
    }

    /**
     * Returns every candidate withheld by the cooldown in the last findBestCandidate() call, in candidate order
     *
     * @return list<array{package: PackageInterface, releaseDate: \DateTimeInterface}>
     * @internal
     */
    public function getWithheldCandidates(): array
    {
        return $this->withheldCandidates;
    }

    /**
     * Returns every candidate skipped for its platform requirements in the last findBestCandidate() call, in candidate order
     *
     * @return list<PackageInterface>
     * @internal
     */
    public function getPlatformRejectedCandidates(): array
    {
        return $this->platformRejectedCandidates;
    }

    /**
     * Drops candidates still inside the cooldown so the selected version is one the solver will accept
     *
     * @param PackageInterface[] $candidates
     * @param callable(PackageInterface):bool|bool $showWarnings
     * @return PackageInterface[]
     */
    private function filterCooldownCandidates(CooldownPolicyConfig $cooldown, array $candidates, ?IOInterface $io, $showWarnings): array
    {
        $now = new \DateTimeImmutable();
        /** @var array<string, true> $alreadySeenNames */
        $alreadySeenNames = [];
        /** @var array<string, true> $acceptedNames */
        $acceptedNames = [];
        /** @var array<string, array<string, true>> $withheldReleases */
        $withheldReleases = [];
        /** @var array<string, array<string, true>> $keptReleases */
        $keptReleases = [];
        /** @var array<int, true> $kept */
        $kept = [];
        /** @var list<PackageInterface> $devCandidates */
        $devCandidates = [];

        foreach ($candidates as $pkg) {
            // decide on the aliased package, as the pool filter does
            $target = $pkg instanceof AliasPackage ? $pkg->getAliasOf() : $pkg;
            if ($cooldown->isIgnored($target, 'block')) {
                $kept[spl_object_id($pkg)] = true;
                $acceptedNames[$pkg->getName()] = true;
                if (!$target->isDev()) {
                    $keptReleases[$target->getName()][$target->getVersion()] = true;
                }
                continue;
            }

            // Dev versions are mutable and have no release of their own, they are only
            // withheld when they would stand in for releases the cooldown removed, see below
            if ($target->isDev()) {
                $devCandidates[] = $pkg;
                continue;
            }

            $cooldown->assertPublishedTimeProvided($target);
            $releaseDate = $cooldown->getEffectiveDate($target);
            if ($releaseDate === null || !$cooldown->isWithinCooldown($releaseDate, $now)) {
                $kept[spl_object_id($pkg)] = true;
                $acceptedNames[$pkg->getName()] = true;
                $keptReleases[$target->getName()][$target->getVersion()] = true;
                continue;
            }

            $withheldReleases[$target->getName()][$target->getVersion()] = true;

            if ($this->firstClearingWithheldCandidate === null || $releaseDate < $this->firstClearingWithheldCandidate['releaseDate']) {
                $this->firstClearingWithheldCandidate = ['package' => $pkg, 'releaseDate' => $releaseDate];
            }
            $this->withheldCandidates[] = ['package' => $pkg, 'releaseDate' => $releaseDate];

            // ranked below a usable candidate (e.g. an LTS backport), so withholding it does not affect the pick
            if (isset($acceptedNames[$pkg->getName()])) {
                continue;
            }

            $isLatestVersion = !isset($alreadySeenNames[$pkg->getName()]);
            $alreadySeenNames[$pkg->getName()] = true;
            if ($io !== null && ($showWarnings === true || (is_callable($showWarnings) && $showWarnings($pkg)))) {
                $reason = PolicyRemovalReason::cooldown(
                    $pkg->getName(),
                    $pkg->getPrettyVersion(),
                    $releaseDate->format(\DateTimeInterface::ATOM),
                    $cooldown->formatTimeUntilAvailable($releaseDate, $now),
                    $target->getPublishedDate() !== null ? 'published-time' : 'time'
                );
                $io->writeError(
                    '<warning>Cannot use '.$pkg->getPrettyName().($isLatestVersion ? "'s latest version" : '').' '.$pkg->getPrettyVersion().' as it '.$reason->getVerb(false).' '.$reason->getDescription().'.</>',
                    true,
                    $isLatestVersion ? IOInterface::NORMAL : IOInterface::VERBOSE
                );
            }
        }

        // A dev branch has no waiting period, so it must not stand in for releases the cooldown
        // withheld. The candidates are already constrained, so a branch is only withheld when the
        // requirement matches a withheld release and no release past the cooldown matches, which
        // keeps a requirement asking for the branch itself working
        foreach ($devCandidates as $pkg) {
            $target = $pkg instanceof AliasPackage ? $pkg->getAliasOf() : $pkg;
            $name = $target->getName();

            if (!isset($withheldReleases[$name]) || isset($keptReleases[$name])) {
                $kept[spl_object_id($pkg)] = true;
                continue;
            }

            $branchDate = $cooldown->getEffectiveDate($target);
            if ($branchDate === null || !$cooldown->isWithinCooldown($branchDate, $now)) {
                $kept[spl_object_id($pkg)] = true;
                continue;
            }

            if ($io !== null && ($showWarnings === true || (is_callable($showWarnings) && $showWarnings($pkg)))) {
                $reason = PolicyRemovalReason::cooldown(
                    $pkg->getName(),
                    $pkg->getPrettyVersion(),
                    $branchDate->format(\DateTimeInterface::ATOM),
                    $cooldown->formatTimeUntilAvailable($branchDate, $now),
                    $target->getPublishedDate() !== null ? 'published-time' : 'time'
                );
                $io->writeError(
                    '<warning>Cannot use '.$pkg->getPrettyName().' '.$pkg->getPrettyVersion().' as it '.$reason->getVerb(false).' '.$reason->getDescription().'.</>',
                    true,
                    IOInterface::VERBOSE
                );
            }
        }

        $result = [];
        foreach ($candidates as $pkg) {
            if (isset($kept[spl_object_id($pkg)])) {
                $result[] = $pkg;
            }
        }

        return $result;
    }

    /**
     * Given a concrete version, this returns a ^ constraint (when possible)
     * that should be used, for example, in composer.json.
     *
     * For example:
     *  * 1.2.1         -> ^1.2
     *  * 1.2.1.2       -> ^1.2
     *  * 1.2           -> ^1.2
     *  * v3.2.1        -> ^3.2
     *  * 2.0-beta.1    -> ^2.0@beta
     *  * dev-master    -> ^2.1@dev      (dev version with alias)
     *  * dev-master    -> dev-master    (dev versions are untouched)
     */
    public function findRecommendedRequireVersion(PackageInterface $package): string
    {
        // Extensions which are versioned in sync with PHP should rather be required as "*" to simplify
        // the requires and have only one required version to change when bumping the php requirement
        if (0 === strpos($package->getName(), 'ext-')) {
            $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
            $extVersion = implode('.', array_slice(explode('.', $package->getVersion()), 0, 3));
            if ($phpVersion === $extVersion) {
                return '*';
            }
        }

        $version = $package->getVersion();
        if (!$package->isDev()) {
            return $this->transformVersion($version, $package->getPrettyVersion(), $package->getStability());
        }

        $loader = new ArrayLoader($this->getParser());
        $dumper = new ArrayDumper();
        $extra = $loader->getBranchAlias($dumper->dump($package));
        if ($extra && $extra !== VersionParser::DEFAULT_BRANCH_ALIAS) {
            $extra = Preg::replace('{^(\d+\.\d+\.\d+)(\.9999999)-dev$}', '$1.0', $extra, -1, $count);
            if ($count > 0) {
                $extra = str_replace('.9999999', '.0', $extra);

                return $this->transformVersion($extra, $extra, 'dev');
            }
        }

        return $package->getPrettyVersion();
    }

    private function transformVersion(string $version, string $prettyVersion, string $stability): string
    {
        // attempt to transform 2.1.1 to 2.1
        // this allows you to upgrade through minor versions
        $semanticVersionParts = explode('.', $version);

        // check to see if we have a semver-looking version
        if (count($semanticVersionParts) === 4 && Preg::isMatch('{^\d+\D?}', $semanticVersionParts[3])) {
            // remove the last parts (i.e. the patch version number and any extra)
            if ($semanticVersionParts[0] === '0') {
                unset($semanticVersionParts[3]);
            } else {
                unset($semanticVersionParts[2], $semanticVersionParts[3]);
            }
            $version = implode('.', $semanticVersionParts);
        } else {
            return $prettyVersion;
        }

        // append stability flag if not default
        if ($stability !== 'stable') {
            $version .= '@'.$stability;
        }

        // 2.1 -> ^2.1
        return '^' . $version;
    }

    private function getParser(): VersionParser
    {
        if ($this->parser === null) {
            $this->parser = new VersionParser();
        }

        return $this->parser;
    }
}
