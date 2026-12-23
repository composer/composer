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

namespace Composer\Test\DependencyResolver;

use Composer\Repository\ArrayRepository;
use Composer\Repository\LockArrayRepository;
use Composer\DependencyResolver\DefaultPolicy;
use Composer\DependencyResolver\Pool;
use Composer\Package\Link;
use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Repository\RepositorySet;
use Composer\Semver\Constraint\Constraint;
use Composer\Test\TestCase;
use Composer\Util\Platform;

class DefaultPolicyTest extends TestCase
{
    /** @var RepositorySet */
    protected $repositorySet;
    /** @var ArrayRepository */
    protected $repo;
    /** @var LockArrayRepository */
    protected $repoLocked;
    /** @var DefaultPolicy */
    protected $policy;

    public function setUp(): void
    {
        $this->repositorySet = new RepositorySet('dev');
        $this->repo = new ArrayRepository;
        $this->repoLocked = new LockArrayRepository;

        $this->policy = new DefaultPolicy;
    }

    protected function tearDown(): void
    {
        Platform::clearEnv('COMPOSER_PREFER_DEV_OVER_PRERELEASE');
    }

    public function testSelectSingle(): void
    {
        $this->repo->addPackage($packageA = self::getPackage('A', '1.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA->getId()];
        $expected = [$packageA->getId()];

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testCustomPolicyCanPruneSinglePackageGroups(): void
    {
        $pool = new Pool([self::getPackage('a/a'), self::getPackage('b/b'), self::getPackage('c/c')]);
        $policy = new class extends DefaultPolicy {
            protected function pruneToBestVersion(Pool $pool, array $literals): array
            {
                return [1] === $literals ? [] : $literals;
            }

            protected function pruneRemoteAliases(Pool $pool, array $literals): array
            {
                return [2] === $literals ? [] : $literals;
            }
        };

        self::assertSame([3], $policy->selectPreferredPackages($pool, [1, 2, 3]));
    }

    public function testCustomPriorityStillDeterminesWhichBranchIsKept(): void
    {
        $pool = new Pool([self::getPackage('a/a', 'dev-main'), self::getPackage('a/a', 'dev-next')]);
        $policy = new class extends DefaultPolicy {
            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                return $b->id <=> $a->id;
            }
        };

        self::assertSame([2], $policy->selectPreferredPackages($pool, [1, 2]));
    }

    public function testNegativeLiteralsAreOrderedByPackageId(): void
    {
        $pool = new Pool([self::getPackage('a/a', 'dev-main'), self::getPackage('a/a', 'dev-next')]);

        self::assertSame([-1], $this->policy->selectPreferredPackages($pool, [-2, -1]));
    }

    public function testSelectNewest(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '2.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA2->getId()];

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectNewestPicksLatest(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '1.0.1-alpha'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA2->getId()];

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectNewestPicksLatestStableWithPreferStable(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '1.0.1-alpha'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA1->getId()];

        $policy = new DefaultPolicy(true);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    /**
     * @testWith ["alpha1"]
     *           ["beta1"]
     *           ["RC1"]
     */
    public function testSelectLowestWithPreferDevOverPrerelease(string $stability): void
    {
        Platform::putEnv('COMPOSER_PREFER_DEV_OVER_PRERELEASE', '1');
        $this->repo->addPackage($devPackage = self::getPackage('A', 'dev-master'));
        $this->repo->addPackage($prereleasePackage = self::getPackage('A', '1.0.0-' . $stability));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$devPackage->getId(), $prereleasePackage->getId()];
        $expected = [$devPackage->getId()];

        $policy = new DefaultPolicy(true, true);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    /**
     * @testWith ["alpha1"]
     *           ["beta1"]
     *           ["RC1"]
     */
    public function testSelectLowestPrefersPrereleaseOverDev(string $stability): void
    {
        $this->repo->addPackage($devPackage = self::getPackage('A', 'dev-master'));
        $this->repo->addPackage($prereleasePackage = self::getPackage('A', '1.0.0-' . $stability));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$prereleasePackage->getId(), $devPackage->getId()];
        $expected = [$prereleasePackage->getId()];

        $policy = new DefaultPolicy(true, true);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectLowestWithPreferStableStillPrefersStable(): void
    {
        Platform::putEnv('COMPOSER_PREFER_DEV_OVER_PRERELEASE', '1');
        $this->repo->addPackage($stablePackage = self::getPackage('A', '1.0.0'));
        $this->repo->addPackage($devPackage = self::getPackage('A', 'dev-master'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$stablePackage->getId(), $devPackage->getId()];
        $expected = [$stablePackage->getId()];

        $policy = new DefaultPolicy(true, true);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectNewestWithDevPicksNonDev(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', 'dev-foo'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '1.0.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA2->getId()];

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectNewestWithPreferredVersionPicksPreferredVersionIfAvailable(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '1.1.0'));
        $this->repo->addPackage($packageA2b = self::getPackage('A', '1.1.0'));
        $this->repo->addPackage($packageA3 = self::getPackage('A', '1.2.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId(), $packageA2b->getId(), $packageA3->getId()];
        $expected = [$packageA2->getId(), $packageA2b->getId()];

        $policy = new DefaultPolicy(false, false, ['a' => '1.1.0.0']);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectNewestWithPreferredVersionPicksNewestOtherwise(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '1.2.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA2->getId()];

        $policy = new DefaultPolicy(false, false, ['a' => '1.1.0.0']);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectNewestWithPreferredVersionPicksLowestIfPreferLowest(): void
    {
        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '1.2.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA1->getId()];

        $policy = new DefaultPolicy(false, true, ['a' => '1.1.0.0']);
        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testRepositoryOrderingAffectsPriority(): void
    {
        $repo1 = new ArrayRepository;
        $repo2 = new ArrayRepository;

        $repo1->addPackage($package1 = self::getPackage('A', '1.0'));
        $repo1->addPackage($package2 = self::getPackage('A', '1.1'));
        $repo2->addPackage($package3 = self::getPackage('A', '1.1'));
        $repo2->addPackage($package4 = self::getPackage('A', '1.2'));

        $this->repositorySet->addRepository($repo1);
        $this->repositorySet->addRepository($repo2);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$package1->getId(), $package2->getId(), $package3->getId(), $package4->getId()];
        $expected = [$package2->getId()];
        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);

        $this->repositorySet = new RepositorySet('dev');
        $this->repositorySet->addRepository($repo2);
        $this->repositorySet->addRepository($repo1);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $expected = [$package4->getId()];
        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectLocalReposFirst(): void
    {
        $repoImportant = new ArrayRepository;

        $this->repo->addPackage($packageA = self::getPackage('A', 'dev-master'));
        $this->repo->addPackage($packageAAlias = new AliasPackage($packageA, '2.1.9999999.9999999-dev', '2.1.x-dev'));
        $repoImportant->addPackage($packageAImportant = self::getPackage('A', 'dev-feature-a'));
        $repoImportant->addPackage($packageAAliasImportant = new AliasPackage($packageAImportant, '2.1.9999999.9999999-dev', '2.1.x-dev'));
        $repoImportant->addPackage($packageA2Important = self::getPackage('A', 'dev-master'));
        $repoImportant->addPackage($packageA2AliasImportant = new AliasPackage($packageA2Important, '2.1.9999999.9999999-dev', '2.1.x-dev'));
        $packageAAliasImportant->setRootPackageAlias(true);

        $this->repositorySet->addRepository($repoImportant);
        $this->repositorySet->addRepository($this->repo);
        $this->repositorySet->addRepository($this->repoLocked);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $packages = $pool->whatProvides('a', new Constraint('=', '2.1.9999999.9999999-dev'));
        self::assertNotEmpty($packages);
        $literals = [];
        foreach ($packages as $package) {
            $literals[] = $package->getId();
        }

        $expected = [$packageAAliasImportant->getId()];

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testSelectAllProviders(): void
    {
        $this->repo->addPackage($packageA = self::getPackage('A', '1.0'));
        $this->repo->addPackage($packageB = self::getPackage('B', '2.0'));

        $packageA->setProvides(['x' => new Link('A', 'X', new Constraint('==', '1.0'), Link::TYPE_PROVIDE)]);
        $packageB->setProvides(['x' => new Link('B', 'X', new Constraint('==', '1.0'), Link::TYPE_PROVIDE)]);

        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackages(['A', 'B'], $this->repoLocked);

        $literals = [$packageA->getId(), $packageB->getId()];
        $expected = $literals;

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testPreferNonReplacingFromSameRepo(): void
    {
        $this->repo->addPackage($packageA = self::getPackage('A', '1.0'));
        $this->repo->addPackage($packageB = self::getPackage('B', '2.0'));

        $packageB->setReplaces(['a' => new Link('B', 'A', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);

        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackages(['A', 'B'], $this->repoLocked);

        $literals = [$packageA->getId(), $packageB->getId()];
        $expected = $literals;

        $selected = $this->policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testPreferReplacingPackageFromSameVendor(): void
    {
        // test with default order
        $this->repo->addPackage($packageB = self::getPackage('vendor-b/replacer', '1.0'));
        $this->repo->addPackage($packageA = self::getPackage('vendor-a/replacer', '1.0'));

        $packageA->setReplaces(['vendor-a/package' => new Link('vendor-a/replacer', 'vendor-a/package', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $packageB->setReplaces(['vendor-a/package' => new Link('vendor-b/replacer', 'vendor-a/package', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);

        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackages(['vendor-a/replacer', 'vendor-b/replacer'], $this->repoLocked);

        $literals = [$packageA->getId(), $packageB->getId()];
        $expected = $literals;

        $selected = $this->policy->selectPreferredPackages($pool, $literals, 'vendor-a/package');
        self::assertEquals($expected, $selected);

        // test with reversed order in repo
        $repo = new ArrayRepository;
        $repo->addPackage($packageA = clone $packageA);
        $repo->addPackage($packageB = clone $packageB);

        $repositorySet = new RepositorySet('dev');
        $repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackages(['vendor-a/replacer', 'vendor-b/replacer'], $this->repoLocked);

        $literals = [$packageA->getId(), $packageB->getId()];
        $expected = $literals;

        $selected = $this->policy->selectPreferredPackages($pool, $literals, 'vendor-a/package');
        self::assertSame($expected, $selected);
    }

    public function testSelectLowest(): void
    {
        $policy = new DefaultPolicy(false, true);

        $this->repo->addPackage($packageA1 = self::getPackage('A', '1.0'));
        $this->repo->addPackage($packageA2 = self::getPackage('A', '2.0'));
        $this->repositorySet->addRepository($this->repo);

        $pool = $this->repositorySet->createPoolForPackage('A', $this->repoLocked);

        $literals = [$packageA1->getId(), $packageA2->getId()];
        $expected = [$packageA1->getId()];

        $selected = $policy->selectPreferredPackages($pool, $literals);

        self::assertSame($expected, $selected);
    }

    public function testResultCacheKeyDoesNotCollideWithNumericPrefixedVendorName(): void
    {
        $pkg1 = self::getPackage('other/replacer', '1.0');
        $pkg1->setReplaces([
            '10up/pkg' => new Link('other/replacer', '10up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
            'up/pkg' => new Link('other/replacer', 'up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $pkg2 = self::getPackage('10up/replacer', '1.0');
        $pkg2->setReplaces([
            '10up/pkg' => new Link('10up/replacer', '10up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $packages = [$pkg1, $pkg2];
        for ($i = 3; $i <= 209; $i++) {
            $packages[] = self::getPackage('filler/pkg-' . $i, '1.0');
        }

        $pkg210 = self::getPackage('zzz/replacer', '1.0');
        $pkg210->setReplaces([
            'up/pkg' => new Link('zzz/replacer', 'up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);
        $packages[] = $pkg210;

        $pool = new Pool($packages);

        self::assertSame([2, 1], $this->policy->selectPreferredPackages($pool, [1, 2], '10up/pkg'));
        self::assertSame([1, 210], $this->policy->selectPreferredPackages($pool, [1, 210], 'up/pkg'));
    }

    public function testSortingCacheKeyDoesNotCollideWithNumericPrefixedVendorName(): void
    {
        $pkg1 = self::getPackage('other/replacer', '2.0');
        $pkg1->setReplaces([
            '10up/pkg' => new Link('other/replacer', '10up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
            'up/pkg' => new Link('other/replacer', 'up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $pkg2 = self::getPackage('10up/replacer', '1.0');
        $pkg2->setReplaces([
            '10up/pkg' => new Link('10up/replacer', '10up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $pkg3 = self::getPackage('other/replacer', '1.0');
        $pkg3->setReplaces([
            '10up/pkg' => new Link('other/replacer', '10up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
            'up/pkg' => new Link('other/replacer', 'up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $packages = [$pkg1, $pkg2, $pkg3];
        for ($i = 4; $i <= 209; $i++) {
            $packages[] = self::getPackage('filler/pkg-' . $i, '1.0');
        }

        $pkg210 = self::getPackage('zzz/replacer', '1.0');
        $pkg210->setReplaces([
            'up/pkg' => new Link('zzz/replacer', 'up/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);
        $packages[] = $pkg210;

        $pool = new Pool($packages);

        // Result cache keys differ ('1,2,3...' vs '1,210...'), isolating the sorting cache key ('1.2' + '10up/pkg' vs '1.210' + 'up/pkg')
        self::assertSame([2, 1], $this->policy->selectPreferredPackages($pool, [1, 2, 3], '10up/pkg'));
        self::assertSame([1, 210], $this->policy->selectPreferredPackages($pool, [1, 210], 'up/pkg'));
    }

    public function testWithinGroupSortingCacheKeyDoesNotCollideWithNumericPrefixedVendorName(): void
    {
        $pkg1 = self::getPackage('pkg/foo', 'dev-a');
        $pkg2 = new AliasPackage(self::getPackage('pkg/foo', 'dev-origin'), 'dev-b', 'dev-b');
        $pkg3 = self::getPackage('extra/pkg', '1.0');

        $packages = [$pkg1, $pkg2, $pkg3];
        for ($i = 4; $i <= 209; $i++) {
            $packages[] = self::getPackage('filler/pkg-' . $i, '1.0');
        }

        $pkg210 = self::getPackage('pkg/foo', 'dev-c');
        $packages[] = $pkg210;

        $pool = new Pool($packages);

        // Distinct dev branches preserve within-group usort order through pruneToBestVersion;
        // 'i1.2' + '10up/pkg' (AliasPackage id 2 beats id 1) must not collide with 'i1.210' + 'up/pkg' (id 1 beats id 210).
        self::assertSame([2, 3], $this->policy->selectPreferredPackages($pool, [1, 2, 3], '10up/pkg'));
        self::assertSame([1], $this->policy->selectPreferredPackages($pool, [1, 210], 'up/pkg'));
    }
}
