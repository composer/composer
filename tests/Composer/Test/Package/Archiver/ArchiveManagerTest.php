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

namespace Composer\Test\Package\Archiver;

use Composer\IO\NullIO;
use Composer\Downloader\DownloadManager;
use Composer\Factory;
use Composer\Package\Archiver\ArchiveManager;
use Composer\Package\Archiver\ArchiverInterface;
use Composer\Package\CompletePackage;
use Composer\Util\Loop;
use Composer\Test\Mock\FactoryMock;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;

class ArchiveManagerTest extends ArchiverTestCase
{
    /**
     * @var ArchiveManager
     */
    protected $manager;

    /**
     * @var string
     */
    protected $targetDir;

    public function setUp(): void
    {
        parent::setUp();

        $factory = new Factory();
        $dm = $factory->createDownloadManager(
            $io = new NullIO,
            $config = FactoryMock::createConfig(),
            $httpDownloader = $factory->createHttpDownloader($io, $config),
            new ProcessExecutor($io)
        );
        $loop = new Loop($httpDownloader);
        $this->manager = $factory->createArchiveManager($factory->createConfig(), $dm, $loop);
        $this->targetDir = $this->testDir.'/composer_archiver_tests';
    }

    public function testUnknownFormat(): void
    {
        self::expectException('RuntimeException');

        $package = $this->setupPackage();

        $this->manager->archive($package, '__unknown_format__', $this->targetDir);
    }

    public function testArchiveTar(): void
    {
        $this->skipIfNotExecutable('git');

        $this->setupGitRepo();

        $package = $this->setupPackage();

        $this->manager->archive($package, 'tar', $this->targetDir);

        $target = $this->getTargetName($package, 'tar');
        self::assertFileExists($target);

        $tmppath = sys_get_temp_dir().'/composer_archiver/'.$this->manager->getPackageFilename($package);
        self::assertFileDoesNotExist($tmppath);

        unlink($target);
    }

    public function testArchiveCustomFileName(): void
    {
        $this->skipIfNotExecutable('git');

        $this->setupGitRepo();

        $package = $this->setupPackage();

        $fileName = 'testArchiveName';

        $this->manager->archive($package, 'tar', $this->targetDir, $fileName);

        $target = $this->targetDir . '/' . $fileName . '.tar';

        self::assertFileExists($target);

        $tmppath = sys_get_temp_dir().'/composer_archiver/'.$this->manager->getPackageFilename($package);
        self::assertFileDoesNotExist($tmppath);

        unlink($target);
    }

    public function testArchiveWithoutOverwriteCleansUpDownloadedSources(): void
    {
        $sourcePaths = [];
        $manager = $this->createManagerWithFakeDownloads($sourcePaths);
        $manager->setOverwriteFiles(false);

        $package = $this->setupPackage();
        $target = $this->getTargetName($package, 'tar');
        $this->filesystem->ensureDirectoryExists($this->targetDir);
        file_put_contents($target, 'existing archive');
        touch($target, $mtime = time() - 3600);

        $result = $manager->archive($package, 'tar', $this->targetDir);

        self::assertSame(realpath($target), realpath($result));
        self::assertStringEqualsFile($target, 'existing archive');
        clearstatcache(true, $target);
        self::assertSame($mtime, filemtime($target));
        self::assertCount(1, $sourcePaths);
        self::assertDirectoryDoesNotExist($sourcePaths[0]);
    }

    public function testArchiveWithoutOverwriteSkipsDownloadForExistingCustomFileName(): void
    {
        $dm = $this->getMockBuilder(DownloadManager::class)->disableOriginalConstructor()->getMock();
        $dm->expects($this->never())->method('download');
        $dm->expects($this->never())->method('install');
        $manager = (new Factory())->createArchiveManager(Factory::createConfig(), $dm, new Loop(Factory::createHttpDownloader(new NullIO, FactoryMock::createConfig())));
        $manager->setOverwriteFiles(false);

        $target = $this->targetDir.'/custom-name.tar';
        $this->filesystem->ensureDirectoryExists($this->targetDir);
        file_put_contents($target, 'existing archive');

        $result = $manager->archive($this->setupPackage(), 'tar', $this->targetDir, 'custom-name');

        self::assertSame(realpath($target), realpath($result));
        self::assertStringEqualsFile($target, 'existing archive');
    }

    public function testArchiveFailureCleansUpDownloadedSourcesAndTempArchive(): void
    {
        $tempTargets = [];
        $archiver = $this->getMockBuilder(ArchiverInterface::class)->getMock();
        $archiver->method('supports')->willReturn(true);
        $archiver->method('archive')->willReturnCallback(static function (string $sources, string $target) use (&$tempTargets): string {
            $tempTargets[] = $target;
            file_put_contents($target, 'partial');

            throw new \RuntimeException('Archiving failed');
        });

        $sourcePaths = [];
        $manager = $this->createManagerWithFakeDownloads($sourcePaths, $archiver);
        $package = $this->setupPackage();

        try {
            $manager->archive($package, 'tar', $this->targetDir);
            self::fail('Expected the archiver exception to propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('Archiving failed', $e->getMessage());
        }

        self::assertCount(1, $sourcePaths);
        self::assertDirectoryDoesNotExist($sourcePaths[0]);
        self::assertCount(1, $tempTargets);
        self::assertFileDoesNotExist($tempTargets[0]);
        self::assertFileDoesNotExist($this->getTargetName($package, 'tar'));
    }

    public function testGetPackageFilenameParts(): void
    {
        $expected = [
            'base' => 'archivertest-archivertest',
            'version' => 'master',
            'source_reference' => '4f26ae',
        ];
        $package = $this->setupPackage();

        self::assertSame(
            $expected,
            $this->manager->getPackageFilenameParts($package)
        );
    }

    /**
     * @dataProvider provideDistReferences
     */
    public function testGetPackageFilenamePartsUsesDistReferenceOnlyForCommitHashes(string $distReference, bool $isCommitHash): void
    {
        $package = new CompletePackage('acme/foo', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistReference($distReference);

        $expected = $isCommitHash
            ? ['base' => 'acme-foo', 'dist_reference' => $distReference, 'dist_type' => 'zip']
            : ['base' => 'acme-foo', 'version' => '1.0.0', 'dist_reference' => $distReference];

        self::assertSame($expected, $this->manager->getPackageFilenameParts($package));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideDistReferences(): array
    {
        return [
            'sha1' => [str_repeat('a', 40), true],
            'sha256' => [str_repeat('a', 64), true],
            'other length hex' => [str_repeat('a', 50), false],
            'tag name' => ['v1.0.0', false],
        ];
    }

    public function testGetPackageFilename(): void
    {
        $package = $this->setupPackage();
        self::assertSame(
            'archivertest-archivertest-master-4f26ae',
            $this->manager->getPackageFilename($package)
        );
    }

    /**
     * @param list<string> $sourcePaths receives the paths the sources were downloaded to
     */
    protected function createManagerWithFakeDownloads(array &$sourcePaths, ?ArchiverInterface $archiver = null): ArchiveManager
    {
        $dm = $this->getMockBuilder(DownloadManager::class)->disableOriginalConstructor()->getMock();
        $dm->method('download')->willReturnCallback(static function ($package, string $path) use (&$sourcePaths) {
            $sourcePaths[] = $path;
            file_put_contents($path.'/file.txt', 'content');

            return \React\Promise\resolve(null);
        });
        $dm->method('install')->willReturn(\React\Promise\resolve(null));

        $loop = new Loop(Factory::createHttpDownloader(new NullIO, FactoryMock::createConfig()));

        if (null !== $archiver) {
            $manager = new ArchiveManager($dm, $loop);
            $manager->addArchiver($archiver);

            return $manager;
        }

        return (new Factory())->createArchiveManager(Factory::createConfig(), $dm, $loop);
    }

    protected function getTargetName(CompletePackage $package, string $format, ?string $fileName = null): string
    {
        if (null === $fileName) {
            $packageName = $this->manager->getPackageFilename($package);
        } else {
            $packageName = $fileName;
        }

        return $this->targetDir.'/'.$packageName.'.'.$format;
    }

    /**
     * Create local git repository to run tests against!
     */
    protected function setupGitRepo(): void
    {
        $currentWorkDir = Platform::getCwd();
        chdir($this->testDir);

        $output = null;
        $result = $this->process->execute('git init -q', $output, $this->testDir);
        if ($result > 0) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not init: '.$this->process->getErrorOutput());
        }

        $result = $this->process->execute('git checkout -b master', $output, $this->testDir);
        if ($result > 0) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not checkout master branch: '.$this->process->getErrorOutput());
        }

        $result = $this->process->execute('git config user.email "you@example.com"', $output, $this->testDir);
        if ($result > 0) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not config: '.$this->process->getErrorOutput());
        }

        $result = $this->process->execute('git config commit.gpgsign false', $output, $this->testDir);
        if ($result > 0) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not config: '.$this->process->getErrorOutput());
        }

        $result = $this->process->execute('git config user.name "Your Name"', $output, $this->testDir);
        if ($result > 0) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not config: '.$this->process->getErrorOutput());
        }

        $result = file_put_contents('composer.json', '{"name":"faker/faker", "description": "description", "license": "MIT"}');
        if (false === $result) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not save file.');
        }

        $result = $this->process->execute('git add composer.json && git commit -m "commit composer.json" -q', $output, $this->testDir);
        if ($result > 0) {
            chdir($currentWorkDir);
            throw new \RuntimeException('Could not commit: '.$this->process->getErrorOutput());
        }

        chdir($currentWorkDir);
    }
}
