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

use Composer\IO\BufferIO;
use Composer\Pcre\Preg;
use Composer\Repository\PathRepository;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Git as GitUtil;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;
use Symfony\Component\Console\Output\OutputInterface;

final class PathRepositoryTest extends TestCase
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

        self::assertSame(3, $repository->count());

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
            self::assertEquals(null, $package->getDistReference());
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

    public function testGuessedVersionsDependOnGitRepositoryAndPackageConfig(): void
    {
        $this->skipIfNotExecutable('git');

        $dir = self::getUniqueTmpDirectory();
        try {
            $this->createGitRepo($dir, 'feature-a', ['1.x']);
            $this->createGitRepo($dir.'/packages/nested', '3.x');

            $alias = ['branch-alias' => ['dev-feature-a' => '5.x-dev']];
            $this->createPackage($dir, 'alias', ['extra' => $alias]);
            $this->createPackage($dir, 'alias-self-version', ['extra' => $alias, 'replace' => ['test/replaced' => 'self.version']]);
            $this->createPackage($dir, 'nested');
            $this->createPackage($dir, 'non-feature', ['non-feature-branches' => ['feature-.*']]);
            $this->createPackage($dir, 'plain-1');
            $this->createPackage($dir, 'plain-2');

            $versions = [];
            foreach ($this->createPathRepo(['url' => $dir.'/packages/*'])->getPackages() as $package) {
                $versions[$package->getName()][] = $package->getPrettyVersion();
            }

            ksort($versions);
            self::assertSame([
                'test/alias' => ['5.x-dev', 'dev-feature-a'],
                'test/alias-self-version' => ['5.x-dev', 'dev-feature-a', '1.x-dev'],
                'test/nested' => ['3.x-dev'],
                'test/non-feature' => ['dev-feature-a'],
                'test/plain-1' => ['dev-feature-a', '1.x-dev'],
                'test/plain-2' => ['dev-feature-a', '1.x-dev'],
            ], $versions);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testGitCommandsAreNotRepeatedForPackagesOfTheSameRepository(): void
    {
        $this->skipIfNotExecutable('git');

        $dir = self::getUniqueTmpDirectory();
        try {
            $this->createGitRepo($dir, 'feature-a', ['1.x', '2.x']);
            foreach (['a', 'b', 'c'] as $name) {
                $this->createPackage($dir, $name);
            }

            $io = new BufferIO('', OutputInterface::VERBOSITY_DEBUG);
            self::assertCount(6, $this->createPathRepo(['url' => $dir.'/packages/*'], new ProcessExecutor($io))->getPackages());

            Preg::matchAll('{^Executing.*? command \([^)]*\): (.*)$}m', $io->getOutput(), $matches);
            self::assertNotEmpty($matches[1]);
            self::assertSame(array_unique($matches[1]), $matches[1]);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    /**
     * @param list<string> $otherBranches
     */
    private function createGitRepo(string $dir, string $branch, array $otherBranches = []): void
    {
        $process = new ProcessExecutor();
        $commands = [
            ['git', 'init', '-q', $dir],
            ['git', 'checkout', '-q', '-b', $branch],
            ['git', '-c', 'user.name=ComposerTest', '-c', 'user.email=composertest@example.org', '-c', 'commit.gpgsign=false', 'commit', '-q', '--allow-empty', '-m', 'init'],
        ];
        foreach ($otherBranches as $otherBranch) {
            $commands[] = ['git', 'branch', $otherBranch];
        }

        (new Filesystem())->ensureDirectoryExists($dir);
        foreach ($commands as $command) {
            self::assertSame(0, $process->execute($command, $output, $dir), $process->getErrorOutput());
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createPackage(string $dir, string $name, array $config = []): void
    {
        (new Filesystem())->ensureDirectoryExists($dir.'/packages/'.$name);
        file_put_contents($dir.'/packages/'.$name.'/composer.json', json_encode(['name' => 'test/'.$name] + $config));
    }

    /**
     * @param array<mixed> $options
     */
    private function createPathRepo(array $options, ?ProcessExecutor $proc = null): PathRepository
    {
        $io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();

        $config = new \Composer\Config();
        $proc = $proc ?? new ProcessExecutor();
        $loop = new Loop(new HttpDownloader($io, $config), $proc);

        return new PathRepository($options, $io, $config, null, null, $proc);
    }
}
