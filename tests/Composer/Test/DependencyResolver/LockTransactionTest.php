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

use Composer\DependencyResolver\LockTransaction;
use Composer\Exception\SecurityException;
use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Repository\ComposerRepository;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;
use Composer\Util\HttpDownloader;

final class LockTransactionTest extends TestCase
{
    /**
     * @dataProvider provideLocalPathPackages
     * @param non-empty-string $repositoryUrl
     * @param callable(Package): void $configure
     */
    public function testValidateLocalPaths(string $repositoryUrl, callable $configure, bool $expectError): void
    {
        $repository = new ComposerRepository(
            ['url' => $repositoryUrl],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock()
        );

        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $configure($package);
        $package->setRepository($repository);

        if ($expectError) {
            self::expectException(SecurityException::class);
        } else {
            $this->expectNotToPerformAssertions();
        }
        LockTransaction::validateLocalPaths($package);
    }

    public static function provideLocalPathPackages(): array
    {
        $dist = static function (string $type, string $url): callable {
            return static function (Package $package) use ($type, $url): void {
                $package->setDistType($type);
                $package->setDistUrl($url);
            };
        };
        $source = static function (string $url): callable {
            return static function (Package $package) use ($url): void {
                $package->setSourceType('git');
                $package->setSourceUrl($url);
                $package->setSourceReference('abc');
            };
        };
        $mirror = static function (Package $package): void {
            $package->setDistType('zip');
            $package->setDistUrl('https://example.org/foo.zip');
            $package->setDistMirrors([['url' => 'file:///srv/%package%.zip', 'preferred' => true]]);
        };

        return [
            'path dist from http repo' => ['https://example.org/packages.json', $dist('path', '/srv/foo'), true],
            'uppercase path dist from http repo' => ['https://example.org/packages.json', $dist('PATH', '/srv/foo'), true],
            'file dist from http repo' => ['http://example.org/packages.json', $dist('zip', 'FILE:///srv/foo.zip'), true],
            'bare path dist from http repo' => ['https://example.org/packages.json', $dist('zip', '/srv/foo.zip'), true],
            'file source from http repo' => ['https://example.org/packages.json', $source('file:///srv/foo.git'), true],
            'relative source from http repo' => ['https://example.org/packages.json', $source('../foo'), true],
            'local mirror from http repo' => ['https://example.org/packages.json', $mirror, true],
            'remote urls from http repo' => ['https://example.org/packages.json', $source('git@example.org:foo/bar.git'), false],
            'path dist from local repo' => ['file:///srv/repo/packages.json', $dist('path', '/srv/foo'), false],
            'file dist from local repo' => ['file:///srv/repo/packages.json', $dist('zip', 'file:///srv/foo.zip'), false],
        ];
    }
}
