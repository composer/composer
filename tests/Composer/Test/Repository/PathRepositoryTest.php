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

use Composer\Repository\PathRepository;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Git as GitUtil;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;

class PathRepositoryTest extends TestCase
{
    public function testLoadPackageFromFileSystemWithIncorrectPath(): void
    {
        self::expectException('RuntimeException');

        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', 'missing']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl]);
        $repository->getPackages();
    }

    public function testLoadPackageFromFileSystemWithVersion(): void
    {
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', 'with-version']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl]);
        $repository->getPackages();

        self::assertSame(1, $repository->count());
        self::assertTrue($repository->hasPackage(self::getPackage('test/path-versioned', '0.0.2')));
    }

    public function testLoadPackageFromFileSystemIgnoresPublishedTime(): void
    {
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', 'with-published-time']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl]);
        $packages = $repository->getPackages();

        self::assertCount(1, $packages);
        self::assertSame('test/path-published-time', $packages[0]->getName());
        // a publication date can only come from a Composer repository, not from the package itself
        self::assertNull($packages[0]->getPublishedDate());
    }

    public function testLoadPackageFromFileSystemWithoutVersion(): void
    {
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', 'without-version']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl]);
        $packages = $repository->getPackages();

        self::assertGreaterThanOrEqual(1, $repository->count());

        $package = $packages[0];
        self::assertSame('test/path-unversioned', $package->getName());

        $packageVersion = $package->getVersion();
        self::assertNotEmpty($packageVersion);
    }

    public function testLoadPackageFromFileSystemWithWildcard(): void
    {
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', '*']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl]);
        $packages = $repository->getPackages();

        self::assertGreaterThanOrEqual(3, $repository->count());

        $names = array_values(array_unique(array_map(static function ($package): string {
            return $package->getName();
        }, $packages)));
        sort($names);
        self::assertEquals(['test/path-published-time', 'test/path-unversioned', 'test/path-versioned'], $names);
    }

    public function testLoadPackageFromFileSystemWithRecursiveWildcard(): void
    {
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', '**']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl]);
        $names = array_values(array_unique(array_map(static function ($package): string {
            return $package->getName();
        }, $repository->getPackages())));
        sort($names);

        self::assertSame(['test/path-deep', 'test/path-published-time', 'test/path-unversioned', 'test/path-versioned'], $names);

        $deep = $this->createPathRepo(['url' => $repositoryUrl.'/deep']);
        self::assertSame('test/path-deep', $deep->getPackages()[0]->getName());

        $direct = $this->createPathRepo(['url' => $repositoryUrl.'/with-version']);
        self::assertSame('test/path-versioned', $direct->getPackages()[0]->getName());

        $multiple = $this->createPathRepo(['url' => $repositoryUrl.'/level/**/deep']);
        self::assertSame('test/path-deep', $multiple->getPackages()[0]->getName());
    }

    public function testLoadPackageWithExplicitVersions(): void
    {
        $options = [
            'versions' => [
                'test/path-unversioned' => '4.3.2.1',
                'test/path-versioned' => '3.2.1.0',
                'test/path-published-time' => '2.1.0.0',
            ],
        ];
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', '*']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl, 'options' => $options]);
        $packages = $repository->getPackages();

        $versions = [];

        self::assertEquals(3, $repository->count());

        foreach ($packages as $package) {
            $versions[$package->getName()] = $package->getVersion();
        }

        ksort($versions);
        self::assertSame(['test/path-published-time' => '2.1.0.0', 'test/path-unversioned' => '4.3.2.1', 'test/path-versioned' => '3.2.1.0'], $versions);
    }

    /**
     * Verify relative repository URLs remain relative, see #4439
     */
    public function testUrlRemainsRelative(): void
    {
        // realpath() does not fully expand the paths
        // PHP Bug https://bugs.php.net/bug.php?id=72642
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [realpath(realpath(__DIR__)), 'Fixtures', 'path', 'with-version']);
        // getcwd() not necessarily match __DIR__
        // PHP Bug https://bugs.php.net/bug.php?id=73797
        $relativeUrl = ltrim(substr($repositoryUrl, strlen(realpath(realpath(Platform::getCwd())))), DIRECTORY_SEPARATOR);

        $repository = $this->createPathRepo(['url' => $relativeUrl]);
        $packages = $repository->getPackages();

        self::assertSame(1, $repository->count());

        $package = $packages[0];
        self::assertSame('test/path-versioned', $package->getName());

        // Convert platform specific separators back to generic URL slashes
        $relativeUrl = str_replace(DIRECTORY_SEPARATOR, '/', $relativeUrl);
        self::assertSame($relativeUrl, $package->getDistUrl());
    }

    public function testReferenceNone(): void
    {
        $options = [
            'reference' => 'none',
        ];
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', '*']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl, 'options' => $options]);
        $packages = $repository->getPackages();

        self::assertGreaterThanOrEqual(2, $repository->count());

        foreach ($packages as $package) {
            self::assertEquals($package->getDistReference(), null);
        }
    }

    public function testReferenceConfig(): void
    {
        $options = [
            'reference' => 'config',
            'relative' => true,
        ];
        $repositoryUrl = implode(DIRECTORY_SEPARATOR, [__DIR__, 'Fixtures', 'path', '*']);
        $repository = $this->createPathRepo(['url' => $repositoryUrl, 'options' => $options]);
        $packages = $repository->getPackages();

        self::assertGreaterThanOrEqual(2, $repository->count());

        foreach ($packages as $package) {
            self::assertEquals(
                $package->getDistReference(),
                hash('sha1', file_get_contents($package->getDistUrl() . '/composer.json') . serialize($options))
            );
        }
    }

    public function testReferenceLookupDoesNotFetchFromPromisorRemote(): void
    {
        $gitVersion = GitUtil::getVersion(new ProcessExecutor());
        if ($gitVersion === null || version_compare($gitVersion, '2.45.0', '<')) {
            self::markTestSkipped('git 2.45+ is required');
        }

        $lazyFetch = Platform::getEnv('GIT_NO_LAZY_FETCH');
        Platform::clearEnv('GIT_NO_LAZY_FETCH');

        $dir = self::getUniqueTmpDirectory();
        try {
            $base = strtr($dir, '\\', '/');
            $marker = $base.'/marker';
            mkdir($dir.'/repo/.git/objects', 0777, true);
            mkdir($dir.'/repo/.git/refs/heads', 0777, true);
            file_put_contents($dir.'/repo/composer.json', '{"name": "test/path-partial", "version": "1.0.0"}');
            file_put_contents($dir.'/repo/.git/HEAD', "ref: refs/heads/main\n");
            // branch pointing to an object that is missing locally
            file_put_contents($dir.'/repo/.git/refs/heads/main', str_repeat('1', 40)."\n");
            file_put_contents(
                $dir.'/repo/.git/config',
                "[core]\n\trepositoryformatversion = 1\n".
                "[extensions]\n\tpartialClone = origin\n".
                "[remote \"origin\"]\n\turl = ".$base."/missing\n\tpromisor = true\n\tuploadpack = touch ".$marker."\n"
            );

            $repository = $this->createPathRepo(['url' => $dir.'/repo']);

            self::assertCount(1, $repository->getPackages());
            self::assertFileDoesNotExist($marker);
            self::assertFalse(Platform::getEnv('GIT_NO_LAZY_FETCH'));
        } finally {
            GitUtil::restoreLazyFetch($lazyFetch);
            (new Filesystem())->removeDirectory($dir);
        }
    }

    /**
     * @param array<mixed> $options
     */
    private function createPathRepo(array $options): PathRepository
    {
        $io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();

        $config = new \Composer\Config();
        $proc = new ProcessExecutor();
        $loop = new Loop(new HttpDownloader($io, $config), $proc);

        return new PathRepository($options, $io, $config, null, null, $proc);
    }
}
