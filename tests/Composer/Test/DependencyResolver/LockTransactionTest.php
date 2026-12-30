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

use Composer\DependencyResolver\Decisions;
use Composer\DependencyResolver\GenericRule;
use Composer\DependencyResolver\LockTransaction;
use Composer\DependencyResolver\Pool;
use Composer\DependencyResolver\Rule;
use Composer\Exception\SecurityException;
use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Repository\ComposerRepository;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;

final class LockTransactionTest extends TestCase
{
    public function testRefusesLocalPathsFromRemoteRepository(): void
    {
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('file:///srv/foo.zip');
        $package->setRepository(new ComposerRepository(
            ['url' => 'https://example.org/packages.json'],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        ));
        $pool = new Pool([$package]);
        $decisions = new Decisions($pool);
        $decisions->decide($package->id, 1, new GenericRule([$package->id], Rule::RULE_ROOT_REQUIRE, ['packageName' => 'foo/bar', 'constraint' => new MatchAllConstraint()]));

        self::expectException(SecurityException::class);
        new LockTransaction($pool, [], [], $decisions);
    }
}
