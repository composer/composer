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

use Composer\Policy\CooldownPolicyConfig;
use Composer\Package\AliasPackage;
use Composer\Package\PackageInterface;
use Composer\Package\RootPackageInterface;
use Composer\Repository\PlatformRepository;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Withholds package versions published more recently than the configured cooldown period.
 *
 * Unlike the list-based policies (advisories/malware/custom lists) this filter is purely
 * time-based and has no remote sources to fetch, so it is wired as a dedicated pool filter
 * rather than through FilterListPoolFilter.
 *
 * @internal
 */
class CooldownPoolFilter
{
    /** @var CooldownPolicyConfig */
    private $config;

    /** @var DateTimeImmutable */
    private $now;

    /** @var array<int, ?DateTimeInterface> */
    private $effectiveDateCache = [];

    /** @var array<string, list<string>> Repository name => "name (version)" of versions judged without a repository-provided publication date */
    private $unverifiedVersions = [];

    /** @var bool */
    private $keepLockedVersions;

    /**
     * @param bool $keepLockedVersions Whether the locked version of packages not named in a partial update stays allowed despite the cooldown
     */
    public function __construct(CooldownPolicyConfig $config, ?DateTimeImmutable $now = null, bool $keepLockedVersions = false)
    {
        $this->config = $config;
        $this->now = $now ?? new DateTimeImmutable();
        $this->keepLockedVersions = $keepLockedVersions;
    }

    /**
     * Filter packages from the pool that have not yet cleared the cooldown
     */
    public function filter(Pool $pool, Request $request): Pool
    {
        if (!$this->config->hasCooldown() || !$this->config->block) {
            return $pool;
        }

        $this->effectiveDateCache = [];
        $this->unverifiedVersions = [];

        $packages = [];
        $policyRemovedVersions = $pool->getAllPolicyRemovedVersions();

        foreach ($pool->getPackages() as $package) {
            // An alias shares the release date of the package it aliases but reports its own
            // stability, so decide on the aliased package to keep the pair consistent
            $target = $package instanceof AliasPackage ? $package->getAliasOf() : $package;

            // Skip filtering for packages that should always be allowed through:
            // 1. Root packages
            // 2. Platform packages (php, ext-*, lib-*, etc.)
            // 3. Locked packages kept by a partial update, or their locked version when asked to keep it
            // 4. Dev versions (mutable, no stable release date concept)
            // 5. Ignored packages (matching configured policy.cooldown.ignore rules)
            if ($target instanceof RootPackageInterface
                || PlatformRepository::isPlatformPackage($target->getName())
                || $request->isLockedPackage($package)
                || $request->isLockedPackage($target)
                || ($this->keepLockedVersions && $request->isLockedVersionOfUnlistedPackage($target))
                || $target->isDev()
                || $this->config->isIgnored($target, 'block')
            ) {
                $packages[] = $package;
                continue;
            }

            // A Composer repository has to vouch for the publication date, see the policy config
            $this->config->assertPublishedTimeProvided($target);

            // Nothing vouches for the date of this version, keep track so the user learns the protection is weaker
            if ($target->getPublishedDate() === null && !$package instanceof AliasPackage && $target->getRepository() !== null) {
                $this->unverifiedVersions[$target->getRepository()->getRepoName()][] = $package->getPrettyName().' ('.$package->getPrettyVersion().')';
            }

            // 6. Packages without release date (conservative - don't block unverifiable)
            if ($this->effectiveDate($target) === null) {
                $packages[] = $package;
                continue;
            }

            // Check if package is old enough
            $releaseDate = $this->effectiveDate($target);
            if (!$this->config->isWithinCooldown($releaseDate, $this->now)) {
                $packages[] = $package;
                continue;
            }

            // Package is too new - filter it out and track for error messages
            Pool::recordPolicyRemoval($policyRemovedVersions, $package, PolicyRemovalReason::cooldown(
                $package->getName(),
                $package->getPrettyVersion(),
                $releaseDate->format(DateTimeInterface::ATOM),
                $this->config->formatTimeUntilAvailable($releaseDate, $this->now),
                $target->getPublishedDate() !== null ? 'published-time' : 'time'
            ));
        }

        return new Pool(
            $packages,
            $pool->getUnacceptableFixedOrLockedPackages(),
            $pool->getAllRemovedVersions(),
            $pool->getAllRemovedVersionsByPackage(),
            $policyRemovedVersions
        );
    }

    /**
     * Versions the last filter() run had to judge by the package-supplied time field, or by no date at
     * all, grouped by the name of the repository they came from
     *
     * @return array<string, list<string>>
     */
    public function getUnverifiedVersions(): array
    {
        return $this->unverifiedVersions;
    }

    /**
     * Resolve a package's effective date once per filter() run and reuse it across the
     * skip and cooldown checks.
     */
    private function effectiveDate(PackageInterface $package): ?DateTimeInterface
    {
        $key = spl_object_id($package);
        if (!array_key_exists($key, $this->effectiveDateCache)) {
            $this->effectiveDateCache[$key] = $this->config->getEffectiveDate($package);
        }

        return $this->effectiveDateCache[$key];
    }
}
