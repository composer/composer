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
use Composer\Package\BasePackage;
use Composer\Package\Link;
use Composer\Package\AliasPackage;
use Composer\Repository\RepositorySet;
use Composer\Semver\Constraint\Constraint;
use Composer\Test\TestCase;
use Composer\Util\Platform;
use Symfony\Component\Process\Process;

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

    /**
     * @param list<string> $methods
     */
    private static function hasEnabledMethods(string $className, array $methods): bool
    {
        foreach ($methods as $method) {
            if (!\method_exists($className, $method)) {
                return false;
            }
        }

        return true;
    }

    private static function supportsWeakReferences(): bool
    {
        return \PHP_VERSION_ID >= 70400
            && \class_exists(\WeakReference::class, false)
            && self::hasEnabledMethods(\WeakReference::class, ['create', 'get']);
    }

    private static function supportsWeakMap(): bool
    {
        return \PHP_VERSION_ID >= 80000
            && self::supportsWeakReferences()
            && \class_exists(\WeakMap::class, false)
            && self::hasEnabledMethods(\WeakMap::class, ['offsetExists', 'offsetGet', 'offsetSet', 'offsetUnset']);
    }

    private static function getStoredPolicyCacheEntry(DefaultPolicy $policy): ?\stdClass
    {
        if (self::supportsWeakMap() && \class_exists(\WeakMap::class, false)) {
            $prop = new \ReflectionProperty(DefaultPolicy::class, 'weakMapCaches');
            if (\PHP_VERSION_ID < 80100) {
                $prop->setAccessible(true);
            }
            $map = $prop->getValue();
            if ($map instanceof \WeakMap && $map->offsetExists($policy)) {
                $poolMap = $map->offsetGet($policy);
                if ($poolMap instanceof \WeakMap) {
                    foreach ($poolMap as $entry) {
                        if ($entry instanceof \stdClass) {
                            return $entry;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return array{results: array<string, non-empty-list<int>>, sorting: array<string, int>}|null
     */
    private static function getStoredPolicyCache(DefaultPolicy $policy): ?array
    {
        if (self::supportsWeakMap()) {
            $entry = self::getStoredPolicyCacheEntry($policy);
            if ($entry === null) {
                return null;
            }

            /** @var array<string, non-empty-list<int>> $results */
            $results = $entry->results;
            /** @var array<string, int> $sorting */
            $sorting = $entry->sorting;

            return [
                'results' => $results,
                'sorting' => $sorting,
            ];
        }

        if (self::supportsWeakReferences() && \class_exists(\WeakReference::class, false)) {
            $prop = new \ReflectionProperty(DefaultPolicy::class, 'weakRefCaches');
            if (\PHP_VERSION_ID < 80100) {
                $prop->setAccessible(true);
            }
            /** @var array<int, array{owner: object, pool: object, prev: int, next: int}> $entries */
            $entries = $prop->getValue();
            $policyId = \spl_object_id($policy);
            if (
                isset($entries[$policyId])
                && $entries[$policyId]['owner'] instanceof \WeakReference
                && $entries[$policyId]['owner']->get() === $policy
            ) {
                $resProp = new \ReflectionProperty(DefaultPolicy::class, 'preferredPackageResultCachePerPool');
                $sortProp = new \ReflectionProperty(DefaultPolicy::class, 'sortingCachePerPool');
                if (\PHP_VERSION_ID < 80100) {
                    $resProp->setAccessible(true);
                    $sortProp->setAccessible(true);
                }
                /** @var array<string, non-empty-list<int>> $results */
                $results = $resProp->getValue($policy);
                /** @var array<string, int> $sorting */
                $sorting = $sortProp->getValue($policy);

                return [
                    'results' => $results,
                    'sorting' => $sorting,
                ];
            }
        }

        return null;
    }

    public function testRecycledPoolObjectIdDoesNotPoisonCache(): void
    {
        $bReplacesA1 = self::getPackage('b/pkg', '1.0');
        $bReplacesA1->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $a1 = self::getPackage('a/pkg', '1.0');
        $c1 = self::getPackage('c/pkg', '1.0');

        $a2 = self::getPackage('a/pkg', '1.0');
        $bReplacesA2 = self::getPackage('b/pkg', '1.0');
        $bReplacesA2->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $c2 = self::getPackage('c/pkg', '1.0');

        $pool1 = new Pool([$bReplacesA1, $a1, $c1]);
        $pool1ObjectId = spl_object_id($pool1);

        self::assertSame([2, 1], $this->policy->selectPreferredPackages($pool1, [1, 2]));
        unset($pool1);

        $pool2 = null;
        $spacers = [];
        for ($i = 0; $i < 32; $i++) {
            $candidate = new Pool([$a2, $bReplacesA2, $c2]);
            if (spl_object_id($candidate) === $pool1ObjectId) {
                $pool2 = $candidate;
                break;
            }
            unset($candidate);
            $spacers[] = new \stdClass();
        }
        unset($spacers);

        if ($pool2 === null) {
            $this->markTestSkipped('PHP did not recycle the destroyed Pool object id within 32 allocations.');
        }

        self::assertSame($pool1ObjectId, spl_object_id($pool2));
        self::assertSame([1, 2, 3], $this->policy->selectPreferredPackages($pool2, [1, 2, 3]));
        self::assertSame([1, 2], $this->policy->selectPreferredPackages($pool2, [1, 2]));
    }

    public function testPolicyDoesNotRetainPoolReference(): void
    {
        $state = new class() {
            /** @var bool */
            public $destroyed = false;
        };
        $onDestruct = static function () use ($state): void {
            $state->destroyed = true;
        };
        $pool = new class([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')], $onDestruct) extends Pool {
            /** @var callable */
            private $onDestruct;

            /**
             * @param BasePackage[] $packages
             */
            public function __construct(array $packages, callable $onDestruct)
            {
                parent::__construct($packages);
                $this->onDestruct = $onDestruct;
            }

            public function __destruct()
            {
                ($this->onDestruct)();
            }
        };

        $weakRef = \class_exists(\WeakReference::class, false) && self::supportsWeakReferences() ? \WeakReference::create($pool) : null;

        self::assertSame([2], $this->policy->selectPreferredPackages($pool, [1, 2]));
        unset($pool);

        self::assertTrue($state->destroyed);
        if ($weakRef !== null && \class_exists(\WeakReference::class, false)) {
            self::assertNull($weakRef->get());
        }
    }

    public function testOutgoingPoolIsNotPinnedDuringPoolSwitchCallback(): void
    {
        $state = new \stdClass();
        $state->destroyed = false;
        $onDestruct = static function () use ($state): void {
            $state->destroyed = true;
        };
        $poolA = new class([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')], $onDestruct) extends Pool {
            /** @var callable */
            private $onDestruct;

            /**
             * @param BasePackage[] $packages
             */
            public function __construct(array $packages, callable $onDestruct)
            {
                parent::__construct($packages);
                $this->onDestruct = $onDestruct;
            }

            public function __destruct()
            {
                ($this->onDestruct)();
            }
        };
        $poolB = new Pool([self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0')]);
        $holder = new \stdClass();
        $holder->pool = $poolA;

        $policy = new class($poolB, $holder, $state) extends DefaultPolicy {
            /** @var Pool */
            private $targetPool;
            /** @var \stdClass */
            private $holder;
            /** @var \stdClass */
            private $state;
            /** @var bool */
            public $outgoingCollectedDuringCallback = false;
            /** @var int */
            public $poolBGroupCalls = 0;

            public function __construct(Pool $targetPool, \stdClass $holder, \stdClass $state)
            {
                parent::__construct();
                $this->targetPool = $targetPool;
                $this->holder = $holder;
                $this->state = $state;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                if ($pool === $this->targetPool) {
                    $this->poolBGroupCalls++;
                    if ($this->holder->pool !== null) {
                        $this->holder->pool = null;
                        $this->outgoingCollectedDuringCallback = (bool) $this->state->destroyed;
                    }
                }

                return parent::groupLiteralsByName($pool, $literals);
            }
        };

        self::assertSame([2], $policy->selectPreferredPackages($poolA, [1, 2]));
        unset($poolA);

        self::assertSame([1], $policy->selectPreferredPackages($poolB, [1, 2]));
        self::assertTrue($policy->outgoingCollectedDuringCallback);
        self::assertSame(1, $policy->poolBGroupCalls);

        // Switching away from a dead outgoing pool must still leave pool B cached for subsequent calls
        self::assertSame([1], $policy->selectPreferredPackages($poolB, [2, 1]));
        if (self::supportsWeakReferences()) {
            self::assertSame(1, $policy->poolBGroupCalls);
        }
    }

    public function testSwitchingBetweenLivePoolsEvictsPreviousCacheBuckets(): void
    {
        $bReplacesA = self::getPackage('b/pkg', '1.0');
        $bReplacesA->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $pool1 = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0'), $bReplacesA]);
        $pool2 = new Pool([self::getPackage('c/pkg', '1.0'), self::getPackage('d/pkg', '1.0'), self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0')]);

        $policy = new class() extends DefaultPolicy {
            /** @var int */
            public $groupCalls = 0;

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;

                return parent::groupLiteralsByName($pool, $literals);
            }
        };

        self::assertSame([2, 3], $policy->selectPreferredPackages($pool1, [1, 2, 3]));
        self::assertSame(1, $policy->groupCalls);
        $entry1 = self::getStoredPolicyCache($policy);
        $entry1SortingKeys = [];
        if (self::supportsWeakReferences()) {
            self::assertNotNull($entry1);
            self::assertArrayHasKey('1,2,3', $entry1['results']);
            self::assertNotEmpty($entry1['sorting']);
            $entry1SortingKeys = array_keys($entry1['sorting']);
        }

        self::assertSame([3], $policy->selectPreferredPackages($pool2, [3, 4]));
        self::assertSame(2, $policy->groupCalls);
        if (self::supportsWeakReferences()) {
            $entry2 = self::getStoredPolicyCache($policy);
            self::assertNotNull($entry2);
            self::assertSame(['3,4'], array_keys($entry2['results']));
            self::assertSame([], array_intersect($entry1SortingKeys, array_keys($entry2['sorting'])));
        }

        self::assertSame([2, 3], $policy->selectPreferredPackages($pool1, [1, 2, 3]));
        self::assertSame(3, $policy->groupCalls);
        if (self::supportsWeakReferences()) {
            $entry3 = self::getStoredPolicyCache($policy);
            self::assertNotNull($entry3);
            self::assertSame(['1,2,3'], array_keys($entry3['results']));
        }
    }

    public function testCacheHitsAvoidRecomputingResultsAndSortingComparisons(): void
    {
        if (!self::supportsWeakReferences()) {
            $this->markTestSkipped('Persistent cross-call cache requires WeakReference.');
        }

        $bReplacesA = self::getPackage('b/pkg', '1.0');
        $bReplacesA->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $pool = new Pool([self::getPackage('a/pkg', '2.0'), $bReplacesA, self::getPackage('a/pkg', '1.0')]);

        $policy = new class() extends DefaultPolicy {
            /** @var int */
            public $groupCalls = 0;
            /** @var int */
            public $withinGroupCompares = 0;
            /** @var int */
            public $crossNameCompares = 0;

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;

                return parent::groupLiteralsByName($pool, $literals);
            }

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                if ($ignoreReplace) {
                    $this->withinGroupCompares++;
                } else {
                    $this->crossNameCompares++;
                }

                return parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);
            }
        };

        self::assertSame([1, 2], $policy->selectPreferredPackages($pool, [1, 2]));
        self::assertSame(1, $policy->groupCalls);
        self::assertSame(0, $policy->withinGroupCompares);
        self::assertSame(1, $policy->crossNameCompares);

        // Equivalent literal set in different order hits the result cache
        self::assertSame([1, 2], $policy->selectPreferredPackages($pool, [2, 1]));
        self::assertSame(1, $policy->groupCalls);
        self::assertSame(0, $policy->withinGroupCompares);
        self::assertSame(1, $policy->crossNameCompares);

        // Different literal set misses result cache, compares (1, 3) within-group, and hits sorting cache for cross-name (1, 2)
        self::assertSame([1, 2], $policy->selectPreferredPackages($pool, [1, 2, 3]));
        self::assertSame(2, $policy->groupCalls);
        self::assertSame(1, $policy->withinGroupCompares);
        self::assertSame(1, $policy->crossNameCompares);

        // Another distinct result key sharing same-name pair (1, 3) hits the within-group sorting cache
        self::assertSame([1], $policy->selectPreferredPackages($pool, [1, 3]));
        self::assertSame(3, $policy->groupCalls);
        self::assertSame(1, $policy->withinGroupCompares);
        self::assertSame(1, $policy->crossNameCompares);
    }

    public function testNestedSelectPreferredPackagesOnDifferentPoolDoesNotContaminateCache(): void
    {
        $aReplacesX1 = self::getPackage('y/pkg', '1.0');
        $aReplacesX1->setReplaces(['x/pkg' => new Link('y/pkg', 'x/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $poolA = new Pool([
            self::getPackage('pkg/foo', 'dev-a'),
            new AliasPackage(self::getPackage('pkg/foo', 'dev-origin'), 'dev-b', 'dev-b'),
            self::getPackage('x/pkg', '1.0'),
            $aReplacesX1,
        ]);

        $aReplacesX2 = self::getPackage('y/pkg', '1.0');
        $aReplacesX2->setReplaces(['x/pkg' => new Link('y/pkg', 'x/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $poolB = new Pool([
            new AliasPackage(self::getPackage('pkg/foo', 'dev-origin'), 'dev-a', 'dev-a'),
            self::getPackage('pkg/foo', 'dev-b'),
            $aReplacesX2,
            self::getPackage('x/pkg', '1.0'),
        ]);

        $policy = new class($poolA, $poolB) extends DefaultPolicy {
            /** @var Pool */
            private $outerPool;
            /** @var Pool */
            private $innerPool;
            /** @var int */
            public $nestedCount = 0;
            /** @var int[] */
            public $innerResult = [];

            public function __construct(Pool $outerPool, Pool $innerPool)
            {
                parent::__construct();
                $this->outerPool = $outerPool;
                $this->innerPool = $innerPool;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                if ($this->nestedCount === 0 && $pool === $this->outerPool) {
                    $this->nestedCount++;
                    $this->innerResult = $this->selectPreferredPackages($this->innerPool, [1, 2, 3, 4]);
                }

                return parent::groupLiteralsByName($pool, $literals);
            }
        };

        self::assertSame([2, 3, 4], $policy->selectPreferredPackages($poolA, [1, 2, 3, 4]));
        self::assertSame(1, $policy->nestedCount);
        self::assertSame([1, 4, 3], $policy->innerResult);
        self::assertSame([2], $policy->selectPreferredPackages($poolA, [1, 2]));
        self::assertSame([1, 4, 3], $policy->selectPreferredPackages($poolB, [1, 2, 3, 4]));
        self::assertSame([1], $policy->selectPreferredPackages($poolB, [1, 2]));
    }

    public function testNestedSamePoolAndABAReentrancyDoNotContaminateCache(): void
    {
        $bReplacesA1 = self::getPackage('b/pkg', '1.0');
        $bReplacesA1->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $poolA = new Pool([self::getPackage('a/pkg', '1.0'), $bReplacesA1]);

        $bReplacesA2 = self::getPackage('b/pkg', '1.0');
        $bReplacesA2->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $poolB = new Pool([$bReplacesA2, self::getPackage('a/pkg', '1.0')]);

        // Same-pool nested call (A -> A) with temporarily reversed priority
        $samePoolPolicy = new class($poolA) extends DefaultPolicy {
            /** @var Pool */
            private $poolA;
            /** @var bool */
            private $triggered = false;
            /** @var bool */
            private $reversePriority = false;
            /** @var int[] */
            public $innerResult = [];

            public function __construct(Pool $poolA)
            {
                parent::__construct();
                $this->poolA = $poolA;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                if (!$this->triggered && $pool === $this->poolA) {
                    $this->triggered = true;
                    $this->reversePriority = true;
                    $this->innerResult = $this->selectPreferredPackages($this->poolA, [1, 2]);
                    $this->reversePriority = false;
                }

                return parent::groupLiteralsByName($pool, $literals);
            }

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                $cmp = parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);

                return $this->reversePriority ? -$cmp : $cmp;
            }
        };

        self::assertSame([1, 2], $samePoolPolicy->selectPreferredPackages($poolA, [1, 2]));
        self::assertSame([2, 1], $samePoolPolicy->innerResult);
        self::assertSame([1, 2], $samePoolPolicy->selectPreferredPackages($poolA, [1, 2]));

        // A -> B -> A nested call with temporarily reversed priority on inner A
        $abaPolicy = new class($poolA, $poolB) extends DefaultPolicy {
            /** @var Pool */
            private $poolA;
            /** @var Pool */
            private $poolB;
            /** @var int */
            private $step = 0;
            /** @var bool */
            private $reversePriority = false;
            /** @var int[] */
            public $innerB = [];
            /** @var int[] */
            public $innerA = [];

            public function __construct(Pool $poolA, Pool $poolB)
            {
                parent::__construct();
                $this->poolA = $poolA;
                $this->poolB = $poolB;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                if ($this->step === 0 && $pool === $this->poolA) {
                    $this->step = 1;
                    $this->innerB = $this->selectPreferredPackages($this->poolB, [1, 2]);
                } elseif ($this->step === 1 && $pool === $this->poolB) {
                    $this->step = 2;
                    $this->reversePriority = true;
                    $this->innerA = $this->selectPreferredPackages($this->poolA, [1, 2]);
                    $this->reversePriority = false;
                }

                return parent::groupLiteralsByName($pool, $literals);
            }

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                $cmp = parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);

                return $this->reversePriority ? -$cmp : $cmp;
            }
        };

        self::assertSame([1, 2], $abaPolicy->selectPreferredPackages($poolA, [1, 2]));
        self::assertSame([2, 1], $abaPolicy->innerB);
        self::assertSame([2, 1], $abaPolicy->innerA);
        self::assertSame([1, 2], $abaPolicy->selectPreferredPackages($poolA, [1, 2]));

        // Nested read guard: pre-warmed A([1, 2]) must not be served to inner reversed-priority A([1, 2]) calls,
        // including a second sibling nested call inside the same outer callback
        $poolAWithExtra = new Pool([self::getPackage('a/pkg', '1.0'), $bReplacesA1, self::getPackage('c/pkg', '1.0')]);
        $nestedReadPolicy = new class($poolAWithExtra) extends DefaultPolicy {
            /** @var Pool */
            private $pool;
            /** @var bool */
            public $triggerNested = false;
            /** @var bool */
            private $reversePriority = false;
            /** @var int[] */
            public $innerResult = [];
            /** @var int[] */
            public $siblingInnerResult = [];

            public function __construct(Pool $pool)
            {
                parent::__construct();
                $this->pool = $pool;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                if ($this->triggerNested && $pool === $this->pool) {
                    $this->triggerNested = false;
                    $this->reversePriority = true;
                    $this->innerResult = $this->selectPreferredPackages($this->pool, [1, 2]);
                    $this->siblingInnerResult = $this->selectPreferredPackages($this->pool, [1, 2]);
                    $this->reversePriority = false;
                }

                return parent::groupLiteralsByName($pool, $literals);
            }

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                $cmp = parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);

                return $this->reversePriority ? -$cmp : $cmp;
            }
        };

        self::assertSame([1, 2], $nestedReadPolicy->selectPreferredPackages($poolAWithExtra, [1, 2]));
        $nestedReadPolicy->triggerNested = true;
        self::assertSame([1, 2, 3], $nestedReadPolicy->selectPreferredPackages($poolAWithExtra, [1, 2, 3]));
        self::assertSame([2, 1], $nestedReadPolicy->innerResult);
        self::assertSame([2, 1], $nestedReadPolicy->siblingInnerResult);
        self::assertSame([1, 2], $nestedReadPolicy->selectPreferredPackages($poolAWithExtra, [1, 2]));

        // Nested write guard: a successful inner call on B followed by an outer exception on A must not publish B into cache
        $nestedWritePolicy = new class($poolA, $poolB) extends DefaultPolicy {
            /** @var Pool */
            private $poolA;
            /** @var Pool */
            private $poolB;
            /** @var bool */
            public $triggerAndFail = false;
            /** @var int */
            public $poolBGroupCalls = 0;
            /** @var int[] */
            public $innerB = [];

            public function __construct(Pool $poolA, Pool $poolB)
            {
                parent::__construct();
                $this->poolA = $poolA;
                $this->poolB = $poolB;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                if ($pool === $this->poolB) {
                    $this->poolBGroupCalls++;
                }
                if ($this->triggerAndFail && $pool === $this->poolA) {
                    $this->triggerAndFail = false;
                    $this->innerB = $this->selectPreferredPackages($this->poolB, [1, 2]);

                    throw new \RuntimeException('Outer failure after inner B');
                }

                return parent::groupLiteralsByName($pool, $literals);
            }
        };

        $nestedWritePolicy->triggerAndFail = true;
        try {
            $nestedWritePolicy->selectPreferredPackages($poolA, [1, 2]);
            self::fail('Expected outer failure after inner B');
        } catch (\RuntimeException $e) {
            self::assertSame('Outer failure after inner B', $e->getMessage());
        }
        self::assertSame([2, 1], $nestedWritePolicy->innerB);
        self::assertSame(1, $nestedWritePolicy->poolBGroupCalls);

        self::assertSame([2, 1], $nestedWritePolicy->selectPreferredPackages($poolB, [1, 2]));
        self::assertSame(2, $nestedWritePolicy->poolBGroupCalls);
    }

    public function testDestroyingCachedPoolAutomaticallyEvictsCachePayload(): void
    {
        if (!self::supportsWeakMap() || !\class_exists(\WeakReference::class, false)) {
            $this->markTestSkipped('Automatic pool-keyed payload eviction requires PHP 8.0+ WeakMap.');
        }

        $pool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        self::assertSame([2], $this->policy->selectPreferredPackages($pool, [1, 2]));

        $entry = self::getStoredPolicyCacheEntry($this->policy);
        self::assertInstanceOf(\stdClass::class, $entry);
        $entryWeak = \WeakReference::create($entry);
        unset($entry, $pool);

        // Policy is still alive, yet destroying the Pool immediately frees the cached \stdClass payload
        self::assertNull($entryWeak->get());
    }

    public function testFailedPoolSwitchPreservesPreviousLivePoolCache(): void
    {
        $poolA = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        $poolB = new Pool([self::getPackage('b/pkg', '1.0'), self::getPackage('b/pkg', '2.0')]);

        $policy = new class($poolB) extends DefaultPolicy {
            /** @var Pool */
            private $failingPool;
            /** @var int */
            public $groupCalls = 0;

            public function __construct(Pool $failingPool)
            {
                parent::__construct();
                $this->failingPool = $failingPool;
            }

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;

                return parent::groupLiteralsByName($pool, $literals);
            }

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                if ($pool === $this->failingPool) {
                    throw new \RuntimeException('Pool B failed');
                }

                return parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);
            }
        };

        self::assertSame([2], $policy->selectPreferredPackages($poolA, [1, 2]));
        self::assertSame(1, $policy->groupCalls);

        try {
            $policy->selectPreferredPackages($poolB, [1, 2]);
            self::fail('Expected Pool B failure');
        } catch (\RuntimeException $e) {
            self::assertSame('Pool B failed', $e->getMessage());
        }
        self::assertSame(2, $policy->groupCalls);

        // Live pool A must still hit its existing cache rather than having been evicted before pool B succeeded
        self::assertSame([2], $policy->selectPreferredPackages($poolA, [1, 2]));
        if (self::supportsWeakReferences()) {
            self::assertSame(2, $policy->groupCalls);
        }
    }

    public function testWeakReferenceCachePrunesDeadEntriesOnWrite(): void
    {
        if (!self::supportsWeakReferences() || self::supportsWeakMap()) {
            $this->markTestSkipped('WeakReference-only pruning path runs when WeakReference is enabled and WeakMap is unavailable.');
        }

        $pool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);

        // Part 1: dead policies are swept and only the new live policy remains
        $policies = [];
        for ($i = 0; $i < 65; $i++) {
            $p = new DefaultPolicy();
            self::assertSame([2], $p->selectPreferredPackages($pool, [1, 2]));
            $policies[] = $p;
        }
        unset($policies, $p);

        $freshPolicy = new DefaultPolicy();
        self::assertSame([2], $freshPolicy->selectPreferredPackages($pool, [1, 2]));

        $prop = new \ReflectionProperty(DefaultPolicy::class, 'weakRefCaches');
        $resProp = new \ReflectionProperty(DefaultPolicy::class, 'preferredPackageResultCachePerPool');
        $sortProp = new \ReflectionProperty(DefaultPolicy::class, 'sortingCachePerPool');
        if (\PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
            $resProp->setAccessible(true);
            $sortProp->setAccessible(true);
        }
        /** @var array<int, mixed> $entries */
        $entries = $prop->getValue();
        self::assertCount(1, $entries);
        unset($freshPolicy);

        // Part 2: dead pools on still-live policies are swept and their instance payloads cleared,
        // while a surviving live policy/pool pair stays cached intact
        $survivingPolicy = new class() extends DefaultPolicy {
            /** @var int */
            public $groupCalls = 0;

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;

                return parent::groupLiteralsByName($pool, $literals);
            }
        };
        $survivingPool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        self::assertSame([2], $survivingPolicy->selectPreferredPackages($survivingPool, [1, 2]));
        self::assertSame(1, $survivingPolicy->groupCalls);

        $livePoliciesWithDeadPools = [];
        $deadPools = [];
        for ($i = 0; $i < 10; $i++) {
            $lp = new DefaultPolicy();
            $dp = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
            self::assertSame([2], $lp->selectPreferredPackages($dp, [1, 2]));
            $livePoliciesWithDeadPools[] = $lp;
            $deadPools[] = $dp;
        }
        unset($deadPools, $dp, $lp);

        $triggerPolicy = new DefaultPolicy();
        $triggerPool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        self::assertSame([2], $triggerPolicy->selectPreferredPackages($triggerPool, [1, 2]));

        /** @var array<int, mixed> $remainingEntries */
        $remainingEntries = $prop->getValue();
        self::assertCount(2, $remainingEntries);

        foreach ($livePoliciesWithDeadPools as $livePolicy) {
            self::assertSame([], $resProp->getValue($livePolicy));
            self::assertSame([], $sortProp->getValue($livePolicy));
        }

        // Surviving live policy/pool pair still hits its cached entry
        self::assertSame([2], $survivingPolicy->selectPreferredPackages($survivingPool, [2, 1]));
        self::assertSame(1, $survivingPolicy->groupCalls);

        // Part 3: a dead record placed beyond 8 live records is pruned as successive writes advance the rotating cursor
        $liveHead = [];
        for ($i = 0; $i < 10; $i++) {
            $hp = new DefaultPolicy();
            self::assertSame([2], $hp->selectPreferredPackages($survivingPool, [1, 2]));
            $liveHead[] = $hp;
        }
        unset($hp);

        $deadTailPolicy = new DefaultPolicy();
        $deadTailId = \spl_object_id($deadTailPolicy);
        $deadTailPool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        self::assertSame([2], $deadTailPolicy->selectPreferredPackages($deadTailPool, [1, 2]));
        unset($deadTailPool);

        $advancers = [];
        for ($i = 0; $i < 4; $i++) {
            $ap = new DefaultPolicy();
            self::assertSame([2], $ap->selectPreferredPackages($survivingPool, [1, 2]));
            $advancers[] = $ap;
        }
        unset($ap);

        /** @var array<int, mixed> $afterRotation */
        $afterRotation = $prop->getValue();
        self::assertArrayNotHasKey($deadTailId, $afterRotation);
        self::assertSame([], $resProp->getValue($deadTailPolicy));
        self::assertSame([], $sortProp->getValue($deadTailPolicy));
        self::assertCount(10, $liveHead);
        self::assertCount(4, $advancers);
    }

    public function testTier2SweepDestructorReentrancyPreservesCircularListInvariants(): void
    {
        if (!self::supportsWeakReferences() || self::supportsWeakMap() || !\function_exists('gc_status')) {
            $this->markTestSkipped('Tier 2 sweep reentrancy test runs when WeakReference and gc_status() are enabled and WeakMap is unavailable.');
        }

        $pool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        $reentrantPool = new Pool([self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0')]);

        $state = new \stdClass();
        $state->reentered = 0;
        $state->reentrantPolicy = null;

        $onDestruct = static function () use ($state, $reentrantPool): void {
            if ($state->reentrantPolicy instanceof DefaultPolicy) {
                $state->reentered++;
                self::assertSame([1], $state->reentrantPolicy->selectPreferredPackages($reentrantPool, [1, 2]));
            }
        };

        $createTriggerPolicy = static function (int $offset) use ($onDestruct): DefaultPolicy {
            return new class($onDestruct, $offset) extends DefaultPolicy {
                /** @var callable */
                private $onDestruct;
                /** @var int */
                private $offset;

                public function __construct(callable $onDestruct, int $offset)
                {
                    parent::__construct();
                    $this->onDestruct = $onDestruct;
                    $this->offset = $offset;
                }

                protected function pruneRemoteAliases(Pool $pool, array $literals): array
                {
                    $res = parent::pruneRemoteAliases($pool, $literals);

                    if (!\function_exists('gc_status')) {
                        return $res;
                    }

                    $c1 = new class($this->onDestruct) {
                        /** @var \stdClass|null */
                        public $other = null;
                        /** @var callable */
                        private $cb;

                        public function __construct(callable $cb)
                        {
                            $this->cb = $cb;
                        }

                        public function __destruct()
                        {
                            ($this->cb)();
                        }
                    };
                    $c2 = new \stdClass();
                    $c1->other = $c2;
                    $c2->other = $c1;
                    unset($c1, $c2);

                    $status = \gc_status();
                    $target = $status['threshold'] - $this->offset;
                    for ($k = 0; $k < 20000 && \gc_status()['roots'] < $target; $k++) {
                        $x = new \stdClass();
                        $y = new \stdClass();
                        $x->y = $y;
                        $y->x = $x;
                        unset($x, $y);
                    }

                    return $res;
                }
            };
        };

        $cachesProp = new \ReflectionProperty(DefaultPolicy::class, 'weakRefCaches');
        $cursorProp = new \ReflectionProperty(DefaultPolicy::class, 'weakRefSweepCursor');
        if (\PHP_VERSION_ID < 80100) {
            $cachesProp->setAccessible(true);
            $cursorProp->setAccessible(true);
        }

        $gcWasEnabled = \gc_enabled();
        \gc_enable();

        try {
            // Test offsets 1..4 so cyclic GC triggers directly during sweep unlink
            for ($offset = 1; $offset <= 4; $offset++) {
                \gc_collect_cycles();
                $dead1 = new DefaultPolicy();
                self::assertSame([2], $dead1->selectPreferredPackages($pool, [1, 2]));
                $dead2 = new DefaultPolicy();
                self::assertSame([2], $dead2->selectPreferredPackages($pool, [1, 2]));
                unset($dead1, $dead2);

                $state->reentrantPolicy = new DefaultPolicy();
                $triggerPolicy = $createTriggerPolicy($offset);

                self::assertSame([2], $triggerPolicy->selectPreferredPackages($pool, [1, 2]));

                // Verify circular doubly-linked list invariants after GC reentrancy
                /** @var array<int, array{owner: object, pool: object, prev: int, next: int}> $entries */
                $entries = $cachesProp->getValue();
                $cursor = $cursorProp->getValue();
                self::assertNotEmpty($entries);
                self::assertIsInt($cursor);
                self::assertArrayHasKey($cursor, $entries);
                foreach ($entries as $id => $record) {
                    self::assertArrayHasKey($record['prev'], $entries);
                    self::assertArrayHasKey($record['next'], $entries);
                    self::assertSame($id, $entries[$record['prev']]['next']);
                    self::assertSame($id, $entries[$record['next']]['prev']);
                }

                $state->reentrantPolicy = null;
                unset($triggerPolicy);
            }

            self::assertGreaterThan(0, $state->reentered);
        } finally {
            if (!$gcWasEnabled) {
                \gc_disable();
            }
        }
    }

    public function testTier2SweepGetReentrancyUnlinkingInspectedNodePreservesInvariants(): void
    {
        if (!self::supportsWeakReferences() || self::supportsWeakMap() || !\function_exists('gc_status')) {
            $this->markTestSkipped('Tier 2 sweep ->get() reentrancy test runs when WeakReference and gc_status() are enabled and WeakMap is unavailable.');
        }

        $poolTrigger = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        $poolForLive = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        $failingPoolB = new Pool([self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0')]);
        $nextPoolB = new Pool([self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0')]);

        $createFailingPolicyB = static function () use ($failingPoolB): DefaultPolicy {
            return new class($failingPoolB) extends DefaultPolicy {
                /** @var Pool */
                private $failPool;

                public function __construct(Pool $failPool)
                {
                    parent::__construct();
                    $this->failPool = $failPool;
                }

                protected function groupLiteralsByName(Pool $pool, array $literals): array
                {
                    if ($pool === $this->failPool) {
                        throw new \RuntimeException('Abort after entry unlink');
                    }

                    return parent::groupLiteralsByName($pool, $literals);
                }
            };
        };

        $createTriggerPolicy = static function (callable $cb, int $offset): DefaultPolicy {
            return new class($cb, $offset) extends DefaultPolicy {
                /** @var callable */
                private $cb;
                /** @var int */
                private $offset;

                public function __construct(callable $cb, int $offset)
                {
                    parent::__construct();
                    $this->cb = $cb;
                    $this->offset = $offset;
                }

                protected function pruneRemoteAliases(Pool $pool, array $literals): array
                {
                    $res = parent::pruneRemoteAliases($pool, $literals);
                    if (!\function_exists('gc_status')) {
                        return $res;
                    }

                    \gc_collect_cycles();
                    $c1 = new class($this->cb) {
                        /** @var \stdClass|null */
                        public $other = null;
                        /** @var callable */
                        private $cb;

                        public function __construct(callable $cb)
                        {
                            $this->cb = $cb;
                        }

                        public function __destruct()
                        {
                            ($this->cb)();
                        }
                    };
                    $c2 = new \stdClass();
                    $c1->other = $c2;
                    $c2->other = $c1;
                    unset($c1, $c2);

                    $status = \gc_status();
                    $target = $status['threshold'] - $this->offset;
                    for ($k = 0; $k < 20000 && \gc_status()['roots'] < $target; $k++) {
                        $x = new \stdClass();
                        $y = new \stdClass();
                        $x->y = $y;
                        $y->x = $x;
                        unset($x, $y);
                    }

                    return $res;
                }
            };
        };

        $cachesProp = new \ReflectionProperty(DefaultPolicy::class, 'weakRefCaches');
        $cursorProp = new \ReflectionProperty(DefaultPolicy::class, 'weakRefSweepCursor');
        if (\PHP_VERSION_ID < 80100) {
            $cachesProp->setAccessible(true);
            $cursorProp->setAccessible(true);
        }

        $assertCircularInvariants = static function () use ($cachesProp, $cursorProp): void {
            /** @var array<int, array{owner: object, pool: object, prev: int, next: int}> $entries */
            $entries = $cachesProp->getValue();
            $cursor = $cursorProp->getValue();
            self::assertNotEmpty($entries);
            self::assertIsInt($cursor);
            self::assertArrayHasKey($cursor, $entries);
            foreach ($entries as $id => $record) {
                self::assertArrayHasKey($record['prev'], $entries);
                self::assertArrayHasKey($record['next'], $entries);
                self::assertSame($id, $entries[$record['prev']]['next']);
                self::assertSame($id, $entries[$record['next']]['prev']);
            }
        };

        $gcWasEnabled = \gc_enabled();
        \gc_enable();

        try {
            $reenteredUnlink = 0;
            $reenteredReplace = 0;

            // Offsets 5..10 sweep across usort cleanup, ->get() on owner/pool, and sweep unlink
            for ($offset = 5; $offset <= 10; $offset++) {
                // Case A: destructor unlinks policyB (currently the next node in the sweep) without re-inserting
                $policyLive = new DefaultPolicy();
                self::assertSame([2], $policyLive->selectPreferredPackages($poolForLive, [1, 2]));

                $policyB = $createFailingPolicyB();
                $oldPoolB = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
                self::assertSame([2], $policyB->selectPreferredPackages($oldPoolB, [1, 2]));
                unset($oldPoolB);

                $cbA = static function () use (&$reenteredUnlink, $policyB, $failingPoolB): void {
                    $reenteredUnlink++;
                    try {
                        $policyB->selectPreferredPackages($failingPoolB, [1, 2]);
                    } catch (\RuntimeException $e) {
                        // expected after entry unlink
                    }
                };

                $tpA = $createTriggerPolicy($cbA, $offset);
                self::assertSame([2], $tpA->selectPreferredPackages($poolTrigger, [1, 2]));
                $assertCircularInvariants();
                unset($tpA, $policyB, $policyLive);

                // Case B: destructor replaces policyB's dead entry with a fresh live pool entry during sweep
                $policyLive2 = new DefaultPolicy();
                self::assertSame([2], $policyLive2->selectPreferredPackages($poolForLive, [1, 2]));

                $policyB2 = new class() extends DefaultPolicy {
                    /** @var int */
                    public $groupCalls = 0;

                    protected function groupLiteralsByName(Pool $pool, array $literals): array
                    {
                        $this->groupCalls++;

                        return parent::groupLiteralsByName($pool, $literals);
                    }
                };
                $oldPoolB2 = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
                self::assertSame([2], $policyB2->selectPreferredPackages($oldPoolB2, [1, 2]));
                unset($oldPoolB2);

                $cbB = static function () use (&$reenteredReplace, $policyB2, $nextPoolB): void {
                    $reenteredReplace++;
                    self::assertSame([1], $policyB2->selectPreferredPackages($nextPoolB, [1, 2]));
                };

                $tpB = $createTriggerPolicy($cbB, $offset);
                self::assertSame([2], $tpB->selectPreferredPackages($poolTrigger, [1, 2]));
                $assertCircularInvariants();

                if ($policyB2->groupCalls === 2) {
                    // Outer sweep must not have wiped policyB2's brand-new nextPoolB cache
                    self::assertSame([1], $policyB2->selectPreferredPackages($nextPoolB, [2, 1]));
                    self::assertSame(2, $policyB2->groupCalls);
                }
                unset($tpB, $policyB2, $policyLive2);
            }

            self::assertGreaterThan(0, $reenteredUnlink);
            self::assertGreaterThan(0, $reenteredReplace);
        } finally {
            if (!$gcWasEnabled) {
                \gc_disable();
            }
        }
    }

    public function testExceptionMidSelectionDoesNotPolluteSortingCache(): void
    {
        $bReplacesA = self::getPackage('b/pkg', '1.0');
        $bReplacesA->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $cReplacesA = self::getPackage('c/pkg', '1.0');
        $cReplacesA->setReplaces(['a/pkg' => new Link('c/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $pool = new Pool([self::getPackage('a/pkg', '1.0'), $bReplacesA, $cReplacesA, self::getPackage('a/pkg', '0.9')]);

        $policy = new class() extends DefaultPolicy {
            /** @var bool */
            public $failInCrossNameCompare = false;
            /** @var int */
            public $withinGroupComparesDuringFailure = 0;
            /** @var int */
            public $groupCalls = 0;

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;

                return parent::groupLiteralsByName($pool, $literals);
            }

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                $cmp = parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);
                if ($this->failInCrossNameCompare) {
                    if ($ignoreReplace) {
                        $this->withinGroupComparesDuringFailure++;

                        return -$cmp;
                    }

                    throw new \RuntimeException('Simulated cross-name comparator failure');
                }

                return $cmp;
            }
        };

        // Pre-warm both results and sorting tables before arming the throwing comparator
        self::assertSame([3], $policy->selectPreferredPackages($pool, [3]));
        self::assertSame([2, 3], $policy->selectPreferredPackages($pool, [2, 3]));
        $snapshotBeforeFailure = self::getStoredPolicyCache($policy);
        if (self::supportsWeakReferences()) {
            self::assertNotNull($snapshotBeforeFailure);
            self::assertNotEmpty($snapshotBeforeFailure['results']);
            self::assertNotEmpty($snapshotBeforeFailure['sorting']);
        }

        // [1, 2, 3, 4] runs a new reversed within-group comparison ('i1.4') before throwing in cross-name usort
        $policy->failInCrossNameCompare = true;
        try {
            $policy->selectPreferredPackages($pool, [1, 2, 3, 4]);
            self::fail('Expected RuntimeException from comparator');
        } catch (\RuntimeException $e) {
            self::assertSame('Simulated cross-name comparator failure', $e->getMessage());
        }
        self::assertSame(1, $policy->withinGroupComparesDuringFailure);

        if (self::supportsWeakReferences()) {
            self::assertSame($snapshotBeforeFailure, self::getStoredPolicyCache($policy));
        }

        $policy->failInCrossNameCompare = false;
        self::assertSame([1, 2], $policy->selectPreferredPackages($pool, [1, 2]));
        self::assertSame([1, 2, 3], $policy->selectPreferredPackages($pool, [1, 2, 3, 4]));
        $callsBeforeHit = $policy->groupCalls;
        self::assertSame([1, 2, 3], $policy->selectPreferredPackages($pool, [4, 3, 2, 1]));
        if (self::supportsWeakReferences()) {
            self::assertSame($callsBeforeHit, $policy->groupCalls);
        }

        // Caught and propagated nested exceptions both leave the policy caching normally afterward
        $nestedExPolicy = new class() extends DefaultPolicy {
            /** @var int */
            public $mode = 0;
            /** @var int */
            public $groupCalls = 0;

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;
                if ($this->mode === 1) {
                    $this->mode = 2;
                    try {
                        $this->selectPreferredPackages($pool, $literals);
                    } catch (\RuntimeException $e) {
                        // swallowed inside outer hook
                    }
                } elseif ($this->mode === 2) {
                    $this->mode = 0;

                    throw new \RuntimeException('Nested boom');
                } elseif ($this->mode === 3) {
                    $this->mode = 4;
                    $this->selectPreferredPackages($pool, $literals);
                } elseif ($this->mode === 4) {
                    $this->mode = 0;

                    throw new \RuntimeException('Propagated nested boom');
                }

                return parent::groupLiteralsByName($pool, $literals);
            }
        };

        $nestedExPolicy->mode = 1;
        self::assertSame([1, 2], $nestedExPolicy->selectPreferredPackages($pool, [1, 2]));
        $callsAfterCaught = $nestedExPolicy->groupCalls;
        self::assertSame([1, 2], $nestedExPolicy->selectPreferredPackages($pool, [2, 1]));
        if (self::supportsWeakReferences()) {
            self::assertSame($callsAfterCaught, $nestedExPolicy->groupCalls);
        }

        $nestedExPolicy->mode = 3;
        try {
            $nestedExPolicy->selectPreferredPackages($pool, [1, 3]);
            self::fail('Expected propagated nested exception');
        } catch (\RuntimeException $e) {
            self::assertSame('Propagated nested boom', $e->getMessage());
        }

        self::assertSame([1, 3], $nestedExPolicy->selectPreferredPackages($pool, [1, 3]));
        $callsAfterPropagated = $nestedExPolicy->groupCalls;
        self::assertSame([1, 3], $nestedExPolicy->selectPreferredPackages($pool, [3, 1]));
        if (self::supportsWeakReferences()) {
            self::assertSame($callsAfterPropagated, $nestedExPolicy->groupCalls);
        }
    }

    public function testLegacySerializedPolicyUnserializesWithoutDynamicPropertyDeprecation(): void
    {
        $serializeProp = static function (string $name, $value): string {
            return serialize("\0" . DefaultPolicy::class . "\0" . $name) . serialize($value);
        };

        $payloads = [
            'warm' => [
                $serializeProp('preferStable', false),
                $serializeProp('preferLowest', false),
                $serializeProp('preferDevOverPrerelease', false),
                $serializeProp('preferredVersions', null),
                $serializeProp('preferredPackageResultCachePerPool', [999 => ['1,2' => [1]]]),
                $serializeProp('sortingCachePerPool', [999 => ['1.2' => -1]]),
            ],
            // Base 7d519e57e left both private cache properties uninitialized (null) on cold instances
            'cold' => [
                $serializeProp('preferStable', false),
                $serializeProp('preferLowest', false),
                $serializeProp('preferDevOverPrerelease', false),
                $serializeProp('preferredVersions', null),
                $serializeProp('preferredPackageResultCachePerPool', null),
                $serializeProp('sortingCachePerPool', null),
            ],
        ];

        $pool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        $resProp = new \ReflectionProperty(DefaultPolicy::class, 'preferredPackageResultCachePerPool');
        $sortProp = new \ReflectionProperty(DefaultPolicy::class, 'sortingCachePerPool');
        if (\PHP_VERSION_ID < 80100) {
            $resProp->setAccessible(true);
            $sortProp->setAccessible(true);
        }

        foreach ($payloads as $label => $fields) {
            $legacyPayload = sprintf('O:%d:"%s":%d:{%s}', \strlen(DefaultPolicy::class), DefaultPolicy::class, \count($fields), implode('', $fields));

            set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
                throw new \ErrorException($message, 0, $severity, $file, $line);
            });
            try {
                $restored = unserialize($legacyPayload);
            } finally {
                restore_error_handler();
            }

            self::assertInstanceOf(DefaultPolicy::class, $restored, 'Failed for payload: ' . $label);
            self::assertSame([2], $restored->selectPreferredPackages($pool, [1, 2]), 'Failed selection for payload: ' . $label);
            $resVal = $resProp->getValue($restored);
            $sortVal = $sortProp->getValue($restored);
            self::assertIsArray($resVal, 'Legacy result cache not normalized for payload: ' . $label);
            self::assertIsArray($sortVal, 'Legacy sorting cache not normalized for payload: ' . $label);
            self::assertArrayNotHasKey(999, $resVal, 'Legacy result cache entry survived for payload: ' . $label);
            self::assertArrayNotHasKey(999, $sortVal, 'Legacy sorting cache entry survived for payload: ' . $label);
            if (self::supportsWeakMap() || !self::supportsWeakReferences()) {
                self::assertSame([], $resVal, 'Legacy result cache not cleared for payload: ' . $label);
                self::assertSame([], $sortVal, 'Legacy sorting cache not cleared for payload: ' . $label);
            } else {
                self::assertSame(['1,2' => [2]], $resVal, 'Tier 2 policy-owned result cache mismatch for payload: ' . $label);
            }
        }
    }

    public function testWarmedPolicyWithNonDefaultOptionsRoundTripsWithAllowedClasses(): void
    {
        $pool = new Pool([
            self::getPackage('a/pkg', '1.0.0-alpha'),
            self::getPackage('a/pkg', '1.0.0'),
            self::getPackage('a/pkg', '2.0.0'),
            self::getPackage('b/pkg', '1.0.0'),
            self::getPackage('b/pkg', '1.1.0'),
            self::getPackage('b/pkg', '2.0.0'),
        ]);

        $policy = new DefaultPolicy(true, true, ['b/pkg' => '1.1.0.0']);
        self::assertSame([2], $policy->selectPreferredPackages($pool, [1, 2, 3]));
        self::assertSame([5], $policy->selectPreferredPackages($pool, [4, 5, 6]));

        $restored = unserialize(serialize($policy), ['allowed_classes' => [DefaultPolicy::class]]);
        self::assertInstanceOf(DefaultPolicy::class, $restored);
        self::assertSame([2], $restored->selectPreferredPackages($pool, [1, 2, 3]));
        self::assertSame([5], $restored->selectPreferredPackages($pool, [4, 5, 6]));
    }

    public function testClonedPolicyDoesNotShareMutableCacheWithOriginal(): void
    {
        $bReplacesA = self::getPackage('b/pkg', '1.0');
        $bReplacesA->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $cReplacesA = self::getPackage('c/pkg', '1.0');
        $cReplacesA->setReplaces(['a/pkg' => new Link('c/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $pool = new Pool([self::getPackage('a/pkg', '1.0'), $bReplacesA, $cReplacesA]);

        $original = new class() extends DefaultPolicy {
            /** @var bool */
            public $reversePriority = false;

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                $cmp = parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);

                return $this->reversePriority ? -$cmp : $cmp;
            }
        };

        self::assertSame([1, 2], $original->selectPreferredPackages($pool, [1, 2]));

        $cloned = clone $original;
        $cloned->reversePriority = true;

        self::assertSame([3, 1], $cloned->selectPreferredPackages($pool, [1, 3]));
        self::assertSame([2, 1], $cloned->selectPreferredPackages($pool, [1, 2]));

        self::assertSame([1, 3], $original->selectPreferredPackages($pool, [1, 3]));
        self::assertSame([1, 2], $original->selectPreferredPackages($pool, [1, 2]));
    }

    public function testCloneOfCloneWithRecycledOriginalObjectIdDoesNotShareCache(): void
    {
        $bReplacesA = self::getPackage('b/pkg', '1.0');
        $bReplacesA->setReplaces(['a/pkg' => new Link('b/pkg', 'a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE)]);
        $pool = new Pool([self::getPackage('a/pkg', '1.0'), $bReplacesA]);

        $original = new class() extends DefaultPolicy {
            /** @var bool */
            public $reversePriority = false;

            public function compareByPriority(Pool $pool, BasePackage $a, BasePackage $b, ?string $requiredPackage = null, bool $ignoreReplace = false): int
            {
                $cmp = parent::compareByPriority($pool, $a, $b, $requiredPackage, $ignoreReplace);

                return $this->reversePriority ? -$cmp : $cmp;
            }
        };

        self::assertSame([1, 2], $original->selectPreferredPackages($pool, [1, 2]));
        $origId = spl_object_id($original);
        $origWeak = \class_exists(\WeakReference::class, false) && self::supportsWeakReferences() ? \WeakReference::create($original) : null;
        $middle = clone $original;
        unset($original);

        if ($origWeak !== null && \class_exists(\WeakReference::class, false)) {
            self::assertNull($origWeak->get());
        }

        $cloneOfClone = clone $middle;
        $spacers = [];
        for ($i = 0; $i < 32 && spl_object_id($cloneOfClone) !== $origId; $i++) {
            unset($cloneOfClone);
            $spacers[] = new \stdClass();
            $cloneOfClone = clone $middle;
        }
        unset($spacers);

        if (spl_object_id($cloneOfClone) !== $origId) {
            $this->markTestSkipped('PHP did not recycle the destroyed DefaultPolicy object id within 32 allocations.');
        }

        self::assertSame($origId, spl_object_id($cloneOfClone));
        $cloneOfClone->reversePriority = true;
        self::assertSame([2, 1], $cloneOfClone->selectPreferredPackages($pool, [1, 2]));
        self::assertSame([1, 2], $middle->selectPreferredPackages($pool, [1, 2]));
    }

    public function testCloneAndSerializeDuringActiveSelectionRemainCacheable(): void
    {
        $pool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);

        // Clone $this from inside groupLiteralsByName() while selection is active
        $cloningPolicy = new class() extends DefaultPolicy {
            /** @var int */
            public $groupCalls = 0;
            /** @var self|null */
            public $capturedClone = null;

            protected function groupLiteralsByName(Pool $pool, array $literals): array
            {
                $this->groupCalls++;
                if ($this->capturedClone === null) {
                    $this->capturedClone = clone $this;
                    $this->capturedClone->groupCalls = 0;
                }

                return parent::groupLiteralsByName($pool, $literals);
            }
        };

        self::assertSame([2], $cloningPolicy->selectPreferredPackages($pool, [1, 2]));
        self::assertNotNull($cloningPolicy->capturedClone);
        self::assertSame([2], $cloningPolicy->capturedClone->selectPreferredPackages($pool, [1, 2]));
        self::assertSame([2], $cloningPolicy->capturedClone->selectPreferredPackages($pool, [2, 1]));
        if (self::supportsWeakReferences()) {
            self::assertSame(1, $cloningPolicy->capturedClone->groupCalls);
        }

        // Serialize plain DefaultPolicy while selectPreferredPackages() is actively executing
        $plainPolicy = new DefaultPolicy(false, true);
        $captured = new \stdClass();
        $captured->serialized = '';
        $hookingPool = new class([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')], $plainPolicy, $captured) extends Pool {
            /** @var DefaultPolicy */
            private $policy;
            /** @var \stdClass */
            private $captured;

            /**
             * @param BasePackage[] $packages
             */
            public function __construct(array $packages, DefaultPolicy $policy, \stdClass $captured)
            {
                parent::__construct($packages);
                $this->policy = $policy;
                $this->captured = $captured;
            }

            public function literalToPackage(int $literal): BasePackage
            {
                if ($this->captured->serialized === '') {
                    $this->captured->serialized = serialize($this->policy);
                }

                return parent::literalToPackage($literal);
            }
        };

        self::assertSame([1], $plainPolicy->selectPreferredPackages($hookingPool, [1, 2]));
        self::assertIsString($captured->serialized);
        self::assertNotSame('', $captured->serialized);

        $restored = unserialize($captured->serialized, ['allowed_classes' => [DefaultPolicy::class]]);
        self::assertInstanceOf(DefaultPolicy::class, $restored);
        self::assertSame([1], $restored->selectPreferredPackages($pool, [1, 2]));
        if (self::supportsWeakReferences()) {
            self::assertNotNull(self::getStoredPolicyCache($restored));
        }
    }

    public function testClonedDeserializedAndSubclassedPoolsDoNotShareCache(): void
    {
        $packagesProp = new \ReflectionProperty(Pool::class, 'packages');
        if (\PHP_VERSION_ID < 80100) {
            $packagesProp->setAccessible(true);
        }

        $replacePackages = static function (Pool $target, BasePackage $first, BasePackage $second) use ($packagesProp): void {
            $first->id = 1;
            $second->id = 2;
            $packagesProp->setValue($target, [$first, $second]);
        };

        $pool = new Pool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        self::assertSame([2], $this->policy->selectPreferredPackages($pool, [1, 2]));

        $clonedPool = clone $pool;
        $replacePackages($clonedPool, self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0'));
        self::assertSame([1], $this->policy->selectPreferredPackages($clonedPool, [1, 2]));

        self::assertSame([2], $this->policy->selectPreferredPackages($pool, [1, 2]));

        $unserializedPool = unserialize(serialize($pool));
        self::assertInstanceOf(Pool::class, $unserializedPool);
        $replacePackages($unserializedPool, self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0'));
        self::assertSame([1], $this->policy->selectPreferredPackages($unserializedPool, [1, 2]));

        $createSubclassedPool = static function (array $pkgs): Pool {
            /** @var list<BasePackage> $pkgs */
            return new class($pkgs) extends Pool {
                /**
                 * @param list<BasePackage> $pkgs
                 */
                // @phpstan-ignore constructor.missingParentCall
                public function __construct(array $pkgs)
                {
                    foreach ($pkgs as $i => $pkg) {
                        $pkg->id = $i + 1;
                        $this->packages[] = $pkg;
                    }
                }
            };
        };

        $subPool1 = $createSubclassedPool([self::getPackage('a/pkg', '1.0'), self::getPackage('a/pkg', '2.0')]);
        $subPool2 = $createSubclassedPool([self::getPackage('a/pkg', '2.0'), self::getPackage('a/pkg', '1.0')]);

        self::assertSame([2], $this->policy->selectPreferredPackages($subPool1, [1, 2]));
        self::assertSame([1], $this->policy->selectPreferredPackages($subPool2, [1, 2]));
        self::assertSame([2], $this->policy->selectPreferredPackages($subPool1, [1, 2]));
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

    public function testRequiredPackageSeparatesResultAndSortingCacheKeys(): void
    {
        $vendorAV2 = self::getPackage('vendor-a/replacer', '2.0');
        $vendorAV2->setReplaces([
            'vendor-a/pkg' => new Link('vendor-a/replacer', 'vendor-a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
            'vendor-b/pkg' => new Link('vendor-a/replacer', 'vendor-b/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $vendorB = self::getPackage('vendor-b/replacer', '1.0');
        $vendorB->setReplaces([
            'vendor-a/pkg' => new Link('vendor-b/replacer', 'vendor-a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
            'vendor-b/pkg' => new Link('vendor-b/replacer', 'vendor-b/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $vendorAV1 = self::getPackage('vendor-a/replacer', '1.0');
        $vendorAV1->setReplaces([
            'vendor-a/pkg' => new Link('vendor-a/replacer', 'vendor-a/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
            'vendor-b/pkg' => new Link('vendor-a/replacer', 'vendor-b/pkg', new Constraint('==', '1.0'), Link::TYPE_REPLACE),
        ]);

        $pool = new Pool([$vendorAV2, $vendorB, $vendorAV1]);

        // Changing only $requiredPackage for identical literals tests the result cache key
        self::assertSame([1, 2], $this->policy->selectPreferredPackages($pool, [1, 2], 'vendor-a/pkg'));
        self::assertSame([2, 1], $this->policy->selectPreferredPackages($pool, [1, 2], 'vendor-b/pkg'));
        self::assertSame([1, 2], $this->policy->selectPreferredPackages($pool, [1, 2], null));

        // Varying the literal list ([1, 2, 3] -> prunes to [1, 2]) forces a result-cache miss and isolates $requiredPackage in the cross-name sorting cache key
        $freshPolicy = new DefaultPolicy();
        self::assertSame([2, 1], $freshPolicy->selectPreferredPackages($pool, [1, 2, 3], 'vendor-b/pkg'));
        self::assertSame([1, 2], $freshPolicy->selectPreferredPackages($pool, [1, 2], 'vendor-a/pkg'));
    }

    /**
     * @testWith ["WeakReference"]
     *           ["WeakMap"]
     *           ["ReflectionClass"]
     *           ["stdClass"]
     *           ["WeakMap,WeakReference,ReflectionClass"]
     */
    public function testDisabledClassesSubprocesses(string $disabledClasses): void
    {
        if (\ini_get('disable_classes') === false) {
            $this->markTestSkipped('Current PHP runtime does not support disable_classes.');
        }

        $autoload = \dirname(__DIR__, 4) . '/vendor/autoload.php';
        $script = <<<'PHP'
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

require $argv[1];

use Composer\DependencyResolver\DefaultPolicy;
use Composer\DependencyResolver\Pool;
use Composer\Package\Package;

$disabledList = array_filter(array_map('trim', explode(',', $argv[2])));
$expectCacheHit = \PHP_VERSION_ID >= 70400 && !in_array('WeakReference', $disabledList, true);

$policy = new class() extends DefaultPolicy {
    public $groupCalls = 0;
    protected function groupLiteralsByName(Pool $pool, array $literals): array
    {
        $this->groupCalls++;
        return parent::groupLiteralsByName($pool, $literals);
    }
};

$destroyed = false;
$pool1 = new class([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')], $destroyed) extends Pool {
    private $flag;
    public function __construct(array $pkgs, bool &$destroyed)
    {
        parent::__construct($pkgs);
        $this->flag = &$destroyed;
    }
    public function __destruct()
    {
        $this->flag = true;
    }
};

if ($policy->selectPreferredPackages($pool1, [1, 2]) !== [2]) {
    fwrite(STDERR, "pool1 initial selection failed\n");
    exit(1);
}
if ($policy->selectPreferredPackages($pool1, [2, 1]) !== [2]) {
    fwrite(STDERR, "pool1 repeated selection failed\n");
    exit(2);
}
$expectedCalls = $expectCacheHit ? 1 : 2;
if ($policy->groupCalls !== $expectedCalls) {
    fwrite(STDERR, "unexpected groupCalls: {$policy->groupCalls} vs {$expectedCalls}\n");
    exit(3);
}

unset($pool1);
if (!$destroyed) {
    fwrite(STDERR, "pool1 was not released immediately\n");
    exit(4);
}

$pool2 = new Pool([new Package('a/pkg', '2.0.0.0', '2.0.0'), new Package('a/pkg', '1.0.0.0', '1.0.0')]);
if ($policy->selectPreferredPackages($pool2, [1, 2]) !== [1]) {
    fwrite(STDERR, "pool2 selection failed\n");
    exit(5);
}

$plain = new DefaultPolicy(false, true);
if ($plain->selectPreferredPackages($pool2, [1, 2]) !== [2]) {
    fwrite(STDERR, "plain policy failed\n");
    exit(6);
}
$restored = unserialize(serialize($plain), ['allowed_classes' => [DefaultPolicy::class]]);
if (!$restored instanceof DefaultPolicy || $restored->selectPreferredPackages($pool2, [1, 2]) !== [2]) {
    fwrite(STDERR, "serialized plain policy failed\n");
    exit(7);
}

if ($expectCacheHit && in_array('WeakMap', $disabledList, true) && !in_array('ReflectionClass', $disabledList, true)) {
    // Verify dead-policy pruning
    $policies = [];
    for ($i = 0; $i < 65; $i++) {
        $p = new DefaultPolicy();
        if ($p->selectPreferredPackages($pool2, [1, 2]) !== [1]) {
            fwrite(STDERR, "pruning warmup failed\n");
            exit(8);
        }
        $policies[] = $p;
    }
    unset($policies, $p, $policy, $plain, $restored);
    $fresh = new DefaultPolicy();
    if ($fresh->selectPreferredPackages($pool2, [1, 2]) !== [1]) {
        fwrite(STDERR, "pruning 66th policy failed\n");
        exit(9);
    }
    $prop = new \ReflectionProperty(DefaultPolicy::class, 'weakRefCaches');
    $resProp = new \ReflectionProperty(DefaultPolicy::class, 'preferredPackageResultCachePerPool');
    $sortProp = new \ReflectionProperty(DefaultPolicy::class, 'sortingCachePerPool');
    if (\PHP_VERSION_ID < 80100) {
        $prop->setAccessible(true);
        $resProp->setAccessible(true);
        $sortProp->setAccessible(true);
    }
    $remaining = count($prop->getValue());
    if ($remaining !== 1) {
        fwrite(STDERR, "weakRefCaches not pruned: {$remaining}\n");
        exit(10);
    }
    unset($fresh);

    // Verify dead-pool pruning while warmed policies remain alive
    $surviving = new class() extends DefaultPolicy {
        public $groupCalls = 0;
        protected function groupLiteralsByName(Pool $pool, array $literals): array
        {
            $this->groupCalls++;
            return parent::groupLiteralsByName($pool, $literals);
        }
    };
    $survivingPool = new Pool([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')]);
    if ($surviving->selectPreferredPackages($survivingPool, [1, 2]) !== [2] || $surviving->groupCalls !== 1) {
        fwrite(STDERR, "surviving policy warmup failed\n");
        exit(11);
    }

    $livePolicies = [];
    $deadPools = [];
    for ($i = 0; $i < 10; $i++) {
        $lp = new DefaultPolicy();
        $dp = new Pool([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')]);
        if ($lp->selectPreferredPackages($dp, [1, 2]) !== [2]) {
            fwrite(STDERR, "live policy dead-pool warmup failed\n");
            exit(12);
        }
        $livePolicies[] = $lp;
        $deadPools[] = $dp;
    }
    unset($deadPools, $dp, $lp);

    $trigger = new DefaultPolicy();
    if ($trigger->selectPreferredPackages($pool2, [1, 2]) !== [1]) {
        fwrite(STDERR, "dead-pool sweep trigger failed\n");
        exit(13);
    }
    $afterSweep = count($prop->getValue());
    if ($afterSweep !== 2) {
        fwrite(STDERR, "dead-pool entries not pruned: {$afterSweep}\n");
        exit(14);
    }
    foreach ($livePolicies as $livePolicy) {
        if ($resProp->getValue($livePolicy) !== [] || $sortProp->getValue($livePolicy) !== []) {
            fwrite(STDERR, "dead-pool policy payload not cleared\n");
            exit(15);
        }
    }
    if ($surviving->selectPreferredPackages($survivingPool, [2, 1]) !== [2] || $surviving->groupCalls !== 1) {
        fwrite(STDERR, "surviving policy cache was disturbed\n");
        exit(16);
    }

    // Verify GC-triggered destructor reentrancy during Tier 2 sweep preserves circular list invariants
    gc_enable();
    $reentrantState = new \stdClass();
    $reentrantState->reentered = 0;
    $reentrantState->policy = null;
    $reentrantCb = static function () use ($reentrantState, $pool2): void {
        if ($reentrantState->policy instanceof DefaultPolicy) {
            $reentrantState->reentered++;
            if ($reentrantState->policy->selectPreferredPackages($pool2, [1, 2]) !== [1]) {
                throw new \RuntimeException('reentrant selection failed');
            }
        }
    };
    $cursorProp = new \ReflectionProperty(DefaultPolicy::class, 'weakRefSweepCursor');
    if (\PHP_VERSION_ID < 80100) {
        $cursorProp->setAccessible(true);
    }
    for ($offset = 1; $offset <= 3; $offset++) {
        gc_collect_cycles();
        $d1 = new DefaultPolicy();
        $d1->selectPreferredPackages($survivingPool, [1, 2]);
        $d2 = new DefaultPolicy();
        $d2->selectPreferredPackages($survivingPool, [1, 2]);
        unset($d1, $d2);
        $reentrantState->policy = new DefaultPolicy();
        $tp = new class($reentrantCb, $offset) extends DefaultPolicy {
            private $cb;
            private $offset;
            public function __construct(callable $cb, int $offset) { parent::__construct(); $this->cb = $cb; $this->offset = $offset; }
            protected function pruneRemoteAliases(Pool $pool, array $literals): array {
                $res = parent::pruneRemoteAliases($pool, $literals);
                $c1 = new class($this->cb) {
                    public $other;
                    private $cb;
                    public function __construct(callable $cb) { $this->cb = $cb; }
                    public function __destruct() { ($this->cb)(); }
                };
                $c2 = new \stdClass();
                $c1->other = $c2;
                $c2->other = $c1;
                unset($c1, $c2);
                $status = gc_status();
                $target = $status['threshold'] - $this->offset;
                for ($k = 0; $k < 20000 && gc_status()['roots'] < $target; $k++) {
                    $x = new \stdClass(); $y = new \stdClass(); $x->y = $y; $y->x = $x; unset($x, $y);
                }
                return $res;
            }
        };
        if ($tp->selectPreferredPackages($survivingPool, [1, 2]) !== [2]) {
            fwrite(STDERR, "gc reentrancy trigger failed\n");
            exit(17);
        }
        $entries = $prop->getValue();
        $cursor = $cursorProp->getValue();
        if (!isset($entries[$cursor])) {
            fwrite(STDERR, "invalid sweep cursor after gc reentrancy\n");
            exit(18);
        }
        foreach ($entries as $id => $rec) {
            if (!isset($entries[$rec['prev']], $entries[$rec['next']]) || $entries[$rec['prev']]['next'] !== $id || $entries[$rec['next']]['prev'] !== $id) {
                fwrite(STDERR, "corrupted circular list after gc reentrancy\n");
                exit(19);
            }
        }
        $reentrantState->policy = null;
        unset($tp);
    }
    if ($reentrantState->reentered === 0) {
        fwrite(STDERR, "gc reentrancy did not fire\n");
        exit(20);
    }

    // Also verify GC firing during ->get() where destructor unlinks the neighbor/inspected node
    $poolForLiveSub = new Pool([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')]);
    $failingPoolSub = new Pool([new Package('a/pkg', '2.0.0.0', '2.0.0'), new Package('a/pkg', '1.0.0.0', '1.0.0')]);
    $getReentered = 0;
    for ($offset = 5; $offset <= 10; $offset++) {
        $pLive = new DefaultPolicy();
        $pLive->selectPreferredPackages($poolForLiveSub, [1, 2]);
        $pB = new class($failingPoolSub) extends DefaultPolicy {
            private $failPool;
            public function __construct(Pool $p) { parent::__construct(); $this->failPool = $p; }
            protected function groupLiteralsByName(Pool $pool, array $literals): array {
                if ($pool === $this->failPool) { throw new \RuntimeException('abort after unlink'); }
                return parent::groupLiteralsByName($pool, $literals);
            }
        };
        $oldPB = new Pool([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')]);
        $pB->selectPreferredPackages($oldPB, [1, 2]);
        unset($oldPB);

        $cbGet = static function () use (&$getReentered, $pB, $failingPoolSub): void {
            $getReentered++;
            try { $pB->selectPreferredPackages($failingPoolSub, [1, 2]); } catch (\RuntimeException $e) {}
        };
        $tpGet = new class($cbGet, $offset) extends DefaultPolicy {
            private $cb;
            private $offset;
            public function __construct(callable $cb, int $offset) { parent::__construct(); $this->cb = $cb; $this->offset = $offset; }
            protected function pruneRemoteAliases(Pool $pool, array $literals): array {
                $res = parent::pruneRemoteAliases($pool, $literals);
                gc_collect_cycles();
                $c1 = new class($this->cb) {
                    public $other;
                    private $cb;
                    public function __construct(callable $cb) { $this->cb = $cb; }
                    public function __destruct() { ($this->cb)(); }
                };
                $c2 = new \stdClass();
                $c1->other = $c2;
                $c2->other = $c1;
                unset($c1, $c2);
                $status = gc_status();
                $target = $status['threshold'] - $this->offset;
                for ($k = 0; $k < 20000 && gc_status()['roots'] < $target; $k++) {
                    $x = new \stdClass(); $y = new \stdClass(); $x->y = $y; $y->x = $x; unset($x, $y);
                }
                return $res;
            }
        };
        if ($tpGet->selectPreferredPackages($survivingPool, [1, 2]) !== [2]) {
            fwrite(STDERR, "gc ->get() reentrancy trigger failed\n");
            exit(21);
        }
        $entries = $prop->getValue();
        $cursor = $cursorProp->getValue();
        if (!isset($entries[$cursor])) {
            fwrite(STDERR, "invalid sweep cursor after ->get() gc reentrancy\n");
            exit(22);
        }
        foreach ($entries as $id => $rec) {
            if (!isset($entries[$rec['prev']], $entries[$rec['next']]) || $entries[$rec['prev']]['next'] !== $id || $entries[$rec['next']]['prev'] !== $id) {
                fwrite(STDERR, "corrupted circular list after ->get() gc reentrancy\n");
                exit(23);
            }
        }
        unset($tpGet, $pB, $pLive);
    }
    if ($getReentered === 0) {
        fwrite(STDERR, "gc ->get() reentrancy did not fire\n");
        exit(24);
    }
}

echo "OK\n";
PHP;

        $process = new Process([PHP_BINARY, '-ddisable_classes=' . $disabledClasses, '-r', $script, '--', $autoload, $disabledClasses]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), 'Subprocess failed: ' . $process->getErrorOutput() . $process->getOutput());
        self::assertSame('', trim($process->getErrorOutput()));
        self::assertSame('OK', trim($process->getOutput()));
    }

    public function testDisableFunctionsGetClassMethodsSubprocess(): void
    {
        $autoload = \dirname(__DIR__, 4) . '/vendor/autoload.php';
        $script = <<<'PHP'
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

require $argv[1];

use Composer\DependencyResolver\DefaultPolicy;
use Composer\DependencyResolver\Pool;
use Composer\Package\Package;

$policy = new class() extends DefaultPolicy {
    public $groupCalls = 0;
    protected function groupLiteralsByName(Pool $pool, array $literals): array
    {
        $this->groupCalls++;
        return parent::groupLiteralsByName($pool, $literals);
    }
};

$pool = new Pool([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')]);
if ($policy->selectPreferredPackages($pool, [1, 2]) !== [2]) {
    fwrite(STDERR, "selection 1 failed\n");
    exit(1);
}
if ($policy->selectPreferredPackages($pool, [2, 1]) !== [2]) {
    fwrite(STDERR, "selection 2 failed\n");
    exit(2);
}
if (\PHP_VERSION_ID >= 70400 && $policy->groupCalls !== 1) {
    fwrite(STDERR, "expected cache hit, got {$policy->groupCalls}\n");
    exit(3);
}
echo "OK\n";
PHP;

        $cmd = [PHP_BINARY, '-ddisable_functions=get_class_methods'];
        if (\ini_get('disable_classes') !== false) {
            $cmd[] = '-ddisable_classes=';
        }
        $cmd[] = '-r';
        $cmd[] = $script;
        $cmd[] = '--';
        $cmd[] = $autoload;

        $process = new Process($cmd);
        $process->run();

        self::assertSame(0, $process->getExitCode(), 'Subprocess failed: ' . $process->getErrorOutput() . $process->getOutput());
        self::assertSame('', trim($process->getErrorOutput()));
        self::assertSame('OK', trim($process->getOutput()));
    }

    public function testDisableFunctionsMethodExistsSubprocess(): void
    {
        $autoload = \dirname(__DIR__, 4) . '/vendor/autoload.php';
        $script = <<<'PHP'
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

require $argv[1];

use Composer\DependencyResolver\DefaultPolicy;
use Composer\DependencyResolver\Pool;
use Composer\Package\Package;

$policy = new DefaultPolicy();
$pool1 = new Pool([new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')]);
$pool2 = new Pool([new Package('a/pkg', '2.0.0.0', '2.0.0'), new Package('a/pkg', '1.0.0.0', '1.0.0')]);

if ($policy->selectPreferredPackages($pool1, [1, 2]) !== [2]) {
    fwrite(STDERR, "pool1 failed\n");
    exit(1);
}
if ($policy->selectPreferredPackages($pool2, [1, 2]) !== [1]) {
    fwrite(STDERR, "pool2 failed\n");
    exit(2);
}
echo "OK\n";
PHP;

        $cmd = [PHP_BINARY, '-ddisable_functions=method_exists'];
        if (\ini_get('disable_classes') !== false) {
            $cmd[] = '-ddisable_classes=';
        }
        $cmd[] = '-r';
        $cmd[] = $script;
        $cmd[] = '--';
        $cmd[] = $autoload;

        $process = new Process($cmd);
        $process->run();

        self::assertSame(0, $process->getExitCode(), 'Subprocess failed: ' . $process->getErrorOutput() . $process->getOutput());
        self::assertSame('', trim($process->getErrorOutput()));
        self::assertSame('OK', trim($process->getOutput()));
    }
}
