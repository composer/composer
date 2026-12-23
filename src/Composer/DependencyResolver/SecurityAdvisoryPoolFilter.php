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
use Composer\Package\PackageInterface;
use Composer\Package\RootPackageInterface;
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
    /** @var bool */
    private $keepLockedVersions;

    /**
     * @param bool $keepLockedVersions Whether the locked version of packages not named in a partial update stays allowed despite blocking
     */
    public function __construct(
        Auditor $auditor,
        PolicyConfig $policyConfig,
        IOInterface $io,
        bool $keepLockedVersions = false
    ) {
        $this->auditor = $auditor;
        $this->policyConfig = $policyConfig;
        $this->io = $io;
        $this->keepLockedVersions = $keepLockedVersions;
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

        $repoSet = new RepositorySet();
        foreach ($repositories as $repo) {
            $repoSet->addRepository($repo);
        }

        $packagesForAdvisories = [];
        foreach ($pool->getPackages() as $package) {
            $package = self::getAdvisoryTarget($package);
            if (!$package instanceof RootPackageInterface && !PlatformRepository::isPlatformPackage($package->getName()) && !$request->isLockedPackage($package) && !$this->isKeptLockedVersion($package, $request)) {
                $packagesForAdvisories[] = $package;
            }
        }

        $ignoreListForBlocking = $advisories->getIgnoreListForOperation('block');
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

        $ignoreAbandonedForBlocking = $abandoned->getFlatIgnoreForOperation('block');

        $packages = [];
        $policyRemovedVersions = $pool->getAllPolicyRemovedVersions();
        foreach ($pool->getPackages() as $package) {
            if ($this->isKeptLockedVersion($package, $request)) {
                $packages[] = $package;
                continue;
            }

            if ($abandoned->block && count($this->auditor->filterAbandonedPackages([$package], $ignoreAbandonedForBlocking)) !== 0) {
                Pool::recordPolicyRemoval($policyRemovedVersions, $package, PolicyRemovalReason::abandoned($package->getName(), $package->getPrettyVersion()));
                continue;
            }

            $matchingAdvisories = $this->getMatchingAdvisories($package, $advisoryMap);
            if (count($matchingAdvisories) > 0) {
                Pool::recordPolicyRemoval($policyRemovedVersions, $package, PolicyRemovalReason::advisories($package->getName(), $package->getPrettyVersion(), $matchingAdvisories));

                continue;
            }

            $packages[] = $package;
        }

        return new Pool($packages, $pool->getUnacceptableFixedOrLockedPackages(), $pool->getAllRemovedVersions(), $pool->getAllRemovedVersionsByPackage(), $policyRemovedVersions);
    }

    private function isKeptLockedVersion(PackageInterface $package, Request $request): bool
    {
        if (!$this->keepLockedVersions) {
            return false;
        }

        return $request->isLockedVersionOfUnlistedPackage($package)
            || ($package instanceof AliasPackage && $request->isLockedVersionOfUnlistedPackage($package->getAliasOf()));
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
            if (!isset($advisoryMap[$packageName])) {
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
