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

use Composer\Advisory\Auditor;
use Composer\Advisory\PartialSecurityAdvisory;
use Composer\Advisory\SecurityAdvisory;
use Composer\IO\IOInterface;
use Composer\Package\AliasPackage;
use Composer\Package\CompletePackageInterface;
use Composer\Package\PackageInterface;
use Composer\Package\RootPackageInterface;
use Composer\Policy\IgnorePackageRule;
use Composer\Policy\ListPolicyConfig;
use Composer\Policy\PolicyConfig;
use Composer\Repository\PlatformRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Repository\RepositorySet;
use Composer\Semver\CompilingMatcher;
use Composer\Semver\Constraint\Constraint;

/**
 * @internal
 */
class SecurityAdvisoryPoolFilter
{
    /** @var Auditor */
    private $auditor;
    /** @var PolicyConfig */
    private $policyConfig;
    /** @var IOInterface */
    private $io;
    /** @var array<string, list<IgnorePackageRule>> */
    private $ignoreRulesCache = [];

    public function __construct(
        Auditor $auditor,
        PolicyConfig $policyConfig,
        IOInterface $io
    ) {
        $this->auditor = $auditor;
        $this->policyConfig = $policyConfig;
        $this->io = $io;
    }

    /**
     * @param array<RepositoryInterface> $repositories
     */
    public function filter(Pool $pool, array $repositories, Request $request): Pool
    {
        $advisories = $this->policyConfig->advisories;
        $abandoned = $this->policyConfig->abandoned;

        if (!$advisories->block) {
            return $pool;
        }

        $this->ignoreRulesCache = [];

        $repoSet = new RepositorySet();
        foreach ($repositories as $repo) {
            $repoSet->addRepository($repo);
        }

        $packagesForAdvisories = [];
        foreach ($pool->getPackages() as $package) {
            $package = self::getAdvisoryTarget($package);
            if (!$package instanceof RootPackageInterface && !PlatformRepository::isPlatformPackage($package->getName()) && !$request->isLockedPackage($package)) {
                $packagesForAdvisories[] = $package;
            }
        }

        // package-name ignores depend on each package version so they are checked in getMatchingAdvisories
        $ignoreListForBlocking = $advisories->getIgnoreIdForOperation('block');
        $ignoreSeverityForBlocking = $advisories->getIgnoreSeverityForOperation('block');
        $ignoreUnreachableUpdate = $this->policyConfig->ignoreUnreachable->update;

        $allAdvisories = $repoSet->getMatchingSecurityAdvisories($packagesForAdvisories, true, $ignoreUnreachableUpdate);
        if ($this->auditor->needsCompleteAdvisoryLoad($allAdvisories['advisories'], $ignoreListForBlocking, $ignoreSeverityForBlocking)) {
            $allAdvisories = $repoSet->getMatchingSecurityAdvisories($packagesForAdvisories, false, $ignoreUnreachableUpdate);
        }

        if ($ignoreUnreachableUpdate && count($allAdvisories['unreachableRepos']) > 0) {
            $this->io->writeError('<warning>Security advisory data could not be fetched from some repositories (ignored per policy.ignore-unreachable); matches may be incomplete:</warning>');
            foreach ($allAdvisories['unreachableRepos'] as $repo) {
                $this->io->writeError('  - ' . $repo);
            }
        }

        $advisoryMap = $this->auditor->processAdvisories($allAdvisories['advisories'], $ignoreListForBlocking, $ignoreSeverityForBlocking)['advisories'];

        $packages = [];
        $removalReasons = [];
        $policyRemovedVersions = $pool->getAllPolicyRemovedVersions();
        foreach ($pool->getPackages() as $package) {
            $target = self::getAdvisoryTarget($package);
            if ($abandoned->block && $target instanceof CompletePackageInterface && $target->isAbandoned() && count($this->getMatchingIgnoreRules($abandoned, $target->getName(), $target->getVersion())) === 0) {
                $removalReasons[spl_object_id($package)] = $reason = PolicyRemovalReason::abandoned($package->getName(), $package->getPrettyVersion());
                Pool::recordPolicyRemoval($policyRemovedVersions, $package, $reason);
                continue;
            }

            $matchingAdvisories = $this->getMatchingAdvisories($package, $advisoryMap);
            if (count($matchingAdvisories) > 0) {
                $removalReasons[spl_object_id($package)] = $reason = PolicyRemovalReason::advisories($package->getName(), $package->getPrettyVersion(), $matchingAdvisories);
                Pool::recordPolicyRemoval($policyRemovedVersions, $package, $reason);

                continue;
            }

            $packages[] = $package;
        }

        // ignore rules can match an alias version but not the version it aliases, and an alias cannot stay without its package
        foreach ($packages as $index => $package) {
            if (!$package instanceof AliasPackage || !isset($removalReasons[spl_object_id($package->getAliasOf())])) {
                continue;
            }

            $aliasOfReason = $removalReasons[spl_object_id($package->getAliasOf())];
            $reason = $aliasOfReason->getType() === PolicyRemovalReason::ABANDONED
                ? PolicyRemovalReason::abandoned($package->getName(), $package->getPrettyVersion())
                : PolicyRemovalReason::advisories($package->getName(), $package->getPrettyVersion(), $aliasOfReason->getAdvisories());
            Pool::recordPolicyRemoval($policyRemovedVersions, $package, $reason);
            unset($packages[$index]);
        }
        $packages = array_values($packages);

        return new Pool($packages, $pool->getUnacceptableFixedOrLockedPackages(), $pool->getAllRemovedVersions(), $pool->getAllRemovedVersionsByPackage(), $policyRemovedVersions);
    }

    /**
     * @param array<string, array<PartialSecurityAdvisory|SecurityAdvisory>> $advisoryMap
     * @return list<PartialSecurityAdvisory|SecurityAdvisory>
     */
    private function getMatchingAdvisories(PackageInterface $package, array $advisoryMap): array
    {
        $package = self::getAdvisoryTarget($package);

        if (RepositorySet::isUnversionedBranch($package)) {
            return [];
        }

        $version = $package->getVersion();
        $matchingAdvisories = [];

        foreach ($package->getNames(false) as $packageName) {
            if (!isset($advisoryMap[$packageName]) || count($this->getMatchingIgnoreRules($this->policyConfig->advisories, $packageName, $version)) > 0) {
                continue;
            }

            foreach ($advisoryMap[$packageName] as $advisory) {
                if (CompilingMatcher::match($advisory->affectedVersions, Constraint::OP_EQ, $version)) {
                    $matchingAdvisories[] = $advisory;
                }
            }
        }

        return $matchingAdvisories;
    }

    /**
     * Match the name patterns once per package name and filter() run, only the version check depends on the package version
     *
     * @return list<IgnorePackageRule>
     */
    private function getMatchingIgnoreRules(ListPolicyConfig $policy, string $packageName, string $version): array
    {
        $key = $policy->name.' '.$packageName;
        if (!isset($this->ignoreRulesCache[$key])) {
            $this->ignoreRulesCache[$key] = $policy->getIgnoreRulesForPackageName($packageName, 'block');
        }

        return ListPolicyConfig::filterRulesByVersion($this->ignoreRulesCache[$key], $version);
    }

    /**
     * A root alias version is chosen by the root package author and says nothing about the actual code, so advisories are checked against the aliased package
     */
    private static function getAdvisoryTarget(PackageInterface $package): PackageInterface
    {
        if ($package instanceof AliasPackage && $package->isRootPackageAlias()) {
            return $package->getAliasOf();
        }

        return $package;
    }
}
