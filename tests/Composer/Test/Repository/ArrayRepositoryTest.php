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

namespace Composer\Test\Repository;

use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Repository\ArrayRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Semver\Constraint\Constraint;
use Composer\Test\TestCase;

class ArrayRepositoryTest extends TestCase
{
    public function testAddPackage(): void
    {
        $repo = new ArrayRepository;
        $repo->addPackage(self::getPackage('foo', '1'));

        self::assertCount(1, $repo);
    }

    public function testRemovePackage(): void
    {
        $package = self::getPackage('bar', '2');

        $repo = new ArrayRepository;
        $repo->addPackage(self::getPackage('foo', '1'));
        $repo->addPackage($package);

        self::assertCount(2, $repo);

        $repo->removePackage(self::getPackage('foo', '1'));

        self::assertCount(1, $repo);
        self::assertEquals([$package], $repo->getPackages());
    }

    public function testHasPackage(): void
    {
        $repo = new ArrayRepository;
        $repo->addPackage(self::getPackage('foo', '1'));
        $repo->addPackage(self::getPackage('bar', '2'));

        self::assertTrue($repo->hasPackage(self::getPackage('foo', '1')));
        self::assertFalse($repo->hasPackage(self::getPackage('bar', '1')));
    }

    public function testFindPackages(): void
    {
        $repo = new ArrayRepository();
        $repo->addPackage(self::getPackage('foo', '1'));
        $repo->addPackage(self::getPackage('bar', '2'));
        $repo->addPackage(self::getPackage('bar', '3'));

        $foo = $repo->findPackages('foo');
        self::assertCount(1, $foo);
        self::assertEquals('foo', $foo[0]->getName());

        $bar = $repo->findPackages('bar');
        self::assertCount(2, $bar);
        self::assertEquals('bar', $bar[0]->getName());
    }

    public function testAutomaticallyAddAliasedPackageButNotRemove(): void
    {
        $repo = new ArrayRepository();

        $package = self::getPackage('foo', '1');
        $alias = self::getAliasPackage($package, '2');

        $repo->addPackage($alias);

        self::assertCount(2, $repo);
        self::assertTrue($repo->hasPackage(self::getPackage('foo', '1')));
        self::assertTrue($repo->hasPackage(self::getPackage('foo', '2')));

        $repo->removePackage($alias);

        self::assertCount(1, $repo);
    }

    public function testSearch(): void
    {
        $repo = new ArrayRepository();

        $repo->addPackage(self::getPackage('foo', '1'));
        $repo->addPackage(self::getPackage('bar', '1'));

        self::assertSame(
            [['name' => 'foo', 'description' => null]],
            $repo->search('foo', RepositoryInterface::SEARCH_FULLTEXT)
        );

        self::assertSame(
            [['name' => 'bar', 'description' => null]],
            $repo->search('bar')
        );

        self::assertEmpty(
            $repo->search('foobar')
        );
    }

    public function testSearchWithPackageType(): void
    {
        $repo = new ArrayRepository();

        $repo->addPackage(self::getPackage('foo', '1', 'Composer\Package\CompletePackage'));
        $repo->addPackage(self::getPackage('bar', '1', 'Composer\Package\CompletePackage'));

        $package = self::getPackage('foobar', '1', 'Composer\Package\CompletePackage');
        $package->setType('composer-plugin');
        $repo->addPackage($package);

        self::assertSame(
            [['name' => 'foo', 'description' => null]],
            $repo->search('foo', RepositoryInterface::SEARCH_FULLTEXT, 'library')
        );

        self::assertEmpty($repo->search('bar', RepositoryInterface::SEARCH_FULLTEXT, 'package'));

        self::assertSame(
            [['name' => 'foobar', 'description' => null]],
            $repo->search('foo', 0, 'composer-plugin')
        );
    }

    public function testSearchWithAbandonedPackages(): void
    {
        $repo = new ArrayRepository();

        $package1 = self::getPackage('foo1', '1');
        $package1->setAbandoned(true);
        $repo->addPackage($package1);
        $package2 = self::getPackage('foo2', '1');
        $package2->setAbandoned('bar');
        $repo->addPackage($package2);

        self::assertSame(
            [
                ['name' => 'foo1', 'description' => null, 'abandoned' => true],
                ['name' => 'foo2', 'description' => null, 'abandoned' => 'bar'],
            ],
            $repo->search('foo')
        );
    }

    public function testLoadPackagesPreservesOrderAndIncludesAliases(): void
    {
        $repo = new ArrayRepository();
        $bar = self::getPackage('bar', '1.0.0');
        $barAlias = self::getAliasPackage($bar, '2.0.0');
        $foo = self::getPackage('foo', '1.0.0');
        $fooAlias = self::getAliasPackage($foo, '3.0.0');

        $repo->addPackage($bar);
        $repo->addPackage($barAlias);
        $repo->addPackage($foo);
        $repo->addPackage($fooAlias);

        // Request foo first. Both lists should still follow repository order.
        $res = $repo->loadPackages(
            [
                'foo' => new Constraint('==', '3.0.0.0'),
                'bar' => new Constraint('==', '1.0.0.0'),
                'missing' => null,
            ],
            ['stable' => BasePackage::STABILITY_STABLE],
            []
        );

        self::assertSame(['bar', 'foo'], $res['namesFound']);
        self::assertSame([$bar, $fooAlias, $foo, $barAlias], array_values($res['packages']));
    }

    public function testLoadPackagesIncludesAliasesOfAliasesInRepositoryOrder(): void
    {
        $package = self::getPackage('a/a', '1.0');
        $alias = self::getAliasPackage($package, '2.0');
        $otherAlias = new AliasPackage($alias, '3.0.0.0', '3.0');
        $repo = new ArrayRepository([$package, $alias, $otherAlias]);

        $loaded = $repo->loadPackages(['a/a' => new Constraint('==', '1.0.0.0')], BasePackage::STABILITIES, []);

        self::assertSame([$package, $alias, $otherAlias], array_values($loaded['packages']));
    }

    public function testLoadPackagesIncludesAliasesAfterSerialization(): void
    {
        $package = self::getPackage('a/a', '1.0');
        $repo = new ArrayRepository([$package, self::getAliasPackage($package, '2.0')]);
        $repo->findPackages('a/a');

        $restored = unserialize(serialize($repo));
        $loaded = $restored->loadPackages(['a/a' => new Constraint('==', '1.0.0.0')], BasePackage::STABILITIES, []);

        self::assertSame($restored->getPackages(), array_values($loaded['packages']));
    }

    public function testNamesFoundIncludesFilteredAndAlreadyLoadedPackages(): void
    {
        $dev = self::getPackage('a/a', 'dev-main');
        $stable = self::getPackage('b/b', '1.0');
        $repo = new ArrayRepository([$dev, $stable]);

        $loaded = $repo->loadPackages(
            ['b/b' => null, 'a/a' => null],
            ['stable' => BasePackage::STABILITY_STABLE],
            [],
            ['b/b' => [$stable->getVersion() => $stable]]
        );

        self::assertSame(['a/a', 'b/b'], $loaded['namesFound']);
        self::assertSame([], $loaded['packages']);
    }

    public function testLookupRespectsFilteredPackageLists(): void
    {
        $package = self::getPackage('a/a', '1.0');
        $repo = new class([$package]) extends ArrayRepository {
            /** @var bool */
            public $hidePackages = false;

            public function getPackages(): array
            {
                return $this->hidePackages ? [] : parent::getPackages();
            }
        };

        self::assertSame([$package], $repo->findPackages('a/a'));
        $repo->hidePackages = true;
        self::assertSame([], $repo->findPackages('a/a'));
        $repo->hidePackages = false;
        self::assertSame($package, $repo->findPackage('a/a', '*'));
    }

    public function testIndexStaysConsistentAcrossInterleavedAddAndRemove(): void
    {
        $repo = new ArrayRepository();
        $p1 = self::getPackage('foo', '1.0.0');
        $repo->addPackage($p1);

        // Warm the name index
        self::assertSame($p1, $repo->findPackage('foo', '1.0.0'));
        self::assertNull($repo->findPackage('bar', '1.0.0'));

        // Add after warming index (incremental update)
        $p2 = self::getPackage('bar', '1.0.0');
        $p2Alias = self::getAliasPackage($p2, '2.0.0');
        $repo->addPackage($p2Alias);

        self::assertSame($p2, $repo->findPackage('bar', '1.0.0'));
        self::assertSame($p2Alias, $repo->findPackage('bar', '2.0.0'));

        $loaded = $repo->loadPackages(['bar' => new Constraint('==', '1.0.0.0')], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame([$p2, $p2Alias], array_values($loaded['packages']));

        // Remove after warming index (array_splice invalidates index)
        $repo->removePackage($p1);
        self::assertNull($repo->findPackage('foo', '1.0.0'));
        self::assertSame([$p2Alias, $p2], $repo->findPackages('bar'));
    }

    public function testFindPackageStillValidatesInvalidConstraintOnMissingPackage(): void
    {
        $repo = new ArrayRepository();

        $this->expectException(\UnexpectedValueException::class);
        $repo->findPackage('nonexistent', 'not-a-valid-constraint');
    }

    public function testLazyInitializePopulatesNameIndex(): void
    {
        $pkg = self::getPackage('lazy/pkg', '1.0.0');
        $repo = new class($pkg) extends ArrayRepository {
            /** @var \Composer\Package\PackageInterface */
            private $initialPackage;

            public function __construct(\Composer\Package\PackageInterface $initialPackage)
            {
                parent::__construct();
                $this->initialPackage = $initialPackage;
            }

            protected function initialize(): void
            {
                parent::initialize();
                $this->addPackage($this->initialPackage);
            }
        };

        $res = $repo->loadPackages(['lazy/pkg' => new Constraint('==', '1.0.0.0')], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame([$pkg], array_values($res['packages']));
        self::assertSame($pkg, $repo->findPackage('lazy/pkg', '1.0.0'));
    }
}
