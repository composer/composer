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

    public function testGetDependentsOnlyFollowsProvidedPackagesTheNeedleIsNeededFor(): void
    {
        $root = self::getRootPackage();
        self::configureLinks($root, ['require-dev' => ['virtual' => '^1'], 'provide' => ['root-virtual' => '1.0']]);
        $provider = self::getPackage('provider', '2.0');
        self::configureLinks($provider, [
            'require' => ['virtual' => '^1'],
            'provide' => ['virtual' => '1.0', 'installed' => '1.0'],
        ]);
        $both = self::getPackage('both', '1.0');
        self::configureLinks($both, ['require' => ['virtual' => '^1', 'provider' => '^2']]);
        $otherVersion = self::getPackage('other-version', '1.0');
        self::configureLinks($otherVersion, ['require' => ['virtual' => '^2']]);
        $replacer = self::getPackage('replacer', '1.0');
        self::configureLinks($replacer, ['replace' => ['virtual' => '1.0']]);
        $installed = self::getPackage('installed', '1.0');
        $requiresInstalled = self::getPackage('requires-installed', '1.0');
        self::configureLinks($requiresInstalled, ['require' => ['installed' => '^1', 'root-virtual' => '^1']]);

        $repo = new InstalledRepository([
            new InstalledArrayRepository([$root, $provider, $both, $otherVersion, $replacer, $installed, $requiresInstalled]),
        ]);
        $getLinks = static function (array $dependents): array {
            return array_map(static function (array $dependent): string {
                return (string) $dependent[1];
            }, $dependents);
        };

        self::assertSame([
            (string) $root->getDevRequires()['virtual'],
            (string) $both->getRequires()['provider'],
            (string) $both->getRequires()['virtual'],
        ], $getLinks($repo->getDependents('provider', null, false, false)));
        self::assertSame([
            (string) $both->getRequires()['provider'],
        ], $getLinks($repo->getDependents('provider', self::getVersionConstraint('>=', '2.1'), false, false)));
        self::assertSame([], $repo->getDependents('__root__'));
        self::assertSame([], $repo->getDependents('provider', self::getVersionConstraint('>=', '2.0'), true, false));
    }

    public function testAddRepository(): void
    {
        $arrayRepoOne = new ArrayRepository;

        self::expectException('LogicException');

        new InstalledRepository([$arrayRepoOne]);
    }
}
