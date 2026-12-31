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

use Composer\Repository\InstalledRepository;
use Composer\Repository\ArrayRepository;
use Composer\Repository\InstalledArrayRepository;
use Composer\Package\Link;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\TestCase;

final class InstalledRepositoryTest extends TestCase
{
    public function testFindPackagesWithReplacersAndProviders(): void
    {
        $arrayRepoOne = new InstalledArrayRepository;
        $arrayRepoOne->addPackage($foo = self::getPackage('foo', '1'));
        $arrayRepoOne->addPackage($foo2 = self::getPackage('foo', '2'));

        $arrayRepoTwo = new InstalledArrayRepository;
        $arrayRepoTwo->addPackage($bar = self::getPackage('bar', '1'));
        $arrayRepoTwo->addPackage($bar2 = self::getPackage('bar', '2'));

        $foo->setReplaces(['provided' => new Link('foo', 'provided', new MatchAllConstraint())]);
        $bar2->setProvides(['provided' => new Link('bar', 'provided', new MatchAllConstraint())]);

        $repo = new InstalledRepository([$arrayRepoOne, $arrayRepoTwo]);

        self::assertEquals([$foo2], $repo->findPackagesWithReplacersAndProviders('foo', '2'));
        self::assertEquals([$bar], $repo->findPackagesWithReplacersAndProviders('bar', '1'));
        self::assertEquals([$foo, $bar2], $repo->findPackagesWithReplacersAndProviders('provided'));
    }

    public function testGetLazyDependentsReturnsSameTreeAsGetDependents(): void
    {
        $root = self::getRootPackage();
        self::configureLinks($root, ['require' => ['vendor/a' => '*', 'vendor/b' => '*'], 'require-dev' => ['vendor/target' => '*']]);
        $a = self::getPackage('vendor/a');
        self::configureLinks($a, ['require' => ['vendor/target' => '*', 'vendor/b' => '*']]);
        $b = self::getPackage('vendor/b');
        self::configureLinks($b, ['require' => ['vendor/a' => '*', 'vendor/replaced' => '*']]);
        $target = self::getPackage('vendor/target');
        self::configureLinks($target, ['require' => ['php' => '*'], 'replace' => ['vendor/replaced' => '*']]);

        $repo = new InstalledRepository([new InstalledArrayRepository([$root, $a, $b, $target])]);

        $expand = static function (array $results) use (&$expand): array {
            foreach ($results as $i => $result) {
                if ($result[2] instanceof \Generator) {
                    $results[$i][2] = $expand(iterator_to_array($result[2], false));
                }
            }

            return $results;
        };

        self::assertNotSame([], $repo->getDependents('vendor/target'));
        self::assertSame($repo->getDependents('vendor/target'), $expand($repo->getLazyDependents(['vendor/target'])));
        self::assertNotSame([], $repo->getDependents('php', null, true));
        self::assertSame($repo->getDependents('php', null, true), $expand($repo->getLazyDependents(['php'], null, true)));
    }

    public function testAddRepository(): void
    {
        $arrayRepoOne = new ArrayRepository;

        self::expectException('LogicException');

        new InstalledRepository([$arrayRepoOne]);
    }
}
