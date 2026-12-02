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

namespace Composer\Test\Installer;

use Composer\Autoload\AutoloadGenerator;
use Composer\Composer;
use Composer\Config;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\Operation\MarkAliasInstalledOperation;
use Composer\DependencyResolver\Operation\MarkAliasUninstalledOperation;
use Composer\DependencyResolver\Operation\UninstallOperation;
use Composer\DependencyResolver\Operation\UpdateOperation;
use Composer\Downloader\DownloadManager;
use Composer\EventDispatcher\EventDispatcher;
use Composer\Installer\InstallationManager;
use Composer\Installer\InstallerInterface;
use Composer\Installer\LibraryInstaller;
use Composer\Installer\MetapackageInstaller;
use Composer\Installer\NoopInstaller;
use Composer\Installer\PackageEvent;
use Composer\Installer\PackageEvents;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\AliasPackage;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Package\RootPackage;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\Repository\RepositoryManager;
use Composer\Test\Mock\HttpDownloaderMock;
use Composer\Test\Mock\InstallationManagerMock;
use Composer\Test\TestCase;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

class InstallationManagerTest extends TestCase
{
    /** @var list<list<string>> */
    private $writes = [];

    /**
     * @var \Composer\Repository\InstalledRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $repository;

    /**
     * @var \Composer\Util\Loop&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $loop;

    /**
     * @var \Composer\IO\IOInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $io;

    public function setUp(): void
    {
        $this->loop = $this->getMockBuilder('Composer\Util\Loop')->disableOriginalConstructor()->getMock();
        $this->repository = $this->getMockBuilder('Composer\Repository\InstalledRepositoryInterface')->getMock();
        $this->io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
    }

    public function testAddGetInstaller(): void
    {
        $installer = $this->createInstallerMock();

        $installer
            ->expects($this->exactly(2))
            ->method('supports')
            ->will($this->returnCallback(static function ($arg): bool {
                return $arg === 'vendor';
            }));

        $manager = new InstallationManager($this->loop, $this->io);

        $manager->addInstaller($installer);
        self::assertSame($installer, $manager->getInstaller('vendor'));

        self::expectException('InvalidArgumentException');
        $manager->getInstaller('unregistered');
    }

    public function testAddRemoveInstaller(): void
    {
        $installer = $this->createInstallerMock();

        $installer
            ->expects($this->exactly(2))
            ->method('supports')
            ->will($this->returnCallback(static function ($arg): bool {
                return $arg === 'vendor';
            }));

        $installer2 = $this->createInstallerMock();

        $installer2
            ->expects($this->exactly(1))
            ->method('supports')
            ->will($this->returnCallback(static function ($arg): bool {
                return $arg === 'vendor';
            }));

        $manager = new InstallationManager($this->loop, $this->io);

        $manager->addInstaller($installer);
        self::assertSame($installer, $manager->getInstaller('vendor'));
        $manager->addInstaller($installer2);
        self::assertSame($installer2, $manager->getInstaller('vendor'));
        $manager->removeInstaller($installer2);
        self::assertSame($installer, $manager->getInstaller('vendor'));
    }

    public function testExecute(): void
    {
        $manager = $this->getMockBuilder('Composer\Installer\InstallationManager')
            ->setConstructorArgs([$this->loop, $this->io])
            ->onlyMethods(['install', 'update', 'uninstall'])
            ->getMock();

        $installOperation = new InstallOperation($package = $this->createPackageMock());
        $removeOperation = new UninstallOperation($package);
        $updateOperation = new UpdateOperation(
            $package,
            $package
        );

        $package->expects($this->any())
            ->method('getType')
            ->will($this->returnValue('library'));

        $manager
            ->expects($this->once())
            ->method('install')
            ->with($this->repository, $installOperation);
        $manager
            ->expects($this->once())
            ->method('uninstall')
            ->with($this->repository, $removeOperation);
        $manager
            ->expects($this->once())
            ->method('update')
            ->with($this->repository, $updateOperation);

        $manager->addInstaller(new NoopInstaller());
        $manager->execute($this->repository, [$installOperation, $removeOperation, $updateOperation]);
    }

    public function testInstall(): void
    {
        $installer = $this->createInstallerMock();
        $manager = new InstallationManager($this->loop, $this->io);
        $manager->addInstaller($installer);

        $package = $this->createPackageMock();
        $operation = new InstallOperation($package);

        $package
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('library'));

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->will($this->returnValue(true));

        $installer
            ->expects($this->once())
            ->method('install')
            ->with($this->repository, $package);

        $manager->install($this->repository, $operation);
    }

    public function testUpdateWithEqualTypes(): void
    {
        $installer = $this->createInstallerMock();
        $manager = new InstallationManager($this->loop, $this->io);
        $manager->addInstaller($installer);

        $initial = $this->createPackageMock();
        $target = $this->createPackageMock();
        $operation = new UpdateOperation($initial, $target);

        $initial
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('library'));
        $target
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('library'));

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->will($this->returnValue(true));

        $installer
            ->expects($this->once())
            ->method('update')
            ->with($this->repository, $initial, $target);

        $manager->update($this->repository, $operation);
    }

    public function testUpdateWithNotEqualTypes(): void
    {
        $libInstaller = $this->createInstallerMock();
        $bundleInstaller = $this->createInstallerMock();
        $manager = new InstallationManager($this->loop, $this->io);
        $manager->addInstaller($libInstaller);
        $manager->addInstaller($bundleInstaller);

        $initial = $this->createPackageMock();
        $initial
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('library'));

        $target = $this->createPackageMock();
        $target
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('bundles'));

        $bundleInstaller
            ->expects($this->exactly(2))
            ->method('supports')
            ->will($this->returnCallback(static function ($arg): bool {
                return $arg === 'bundles';
            }));

        $libInstaller
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->will($this->returnValue(true));

        $libInstaller
            ->expects($this->once())
            ->method('uninstall')
            ->with($this->repository, $initial);

        $bundleInstaller
            ->expects($this->once())
            ->method('install')
            ->with($this->repository, $target);

        $operation = new UpdateOperation($initial, $target);
        $manager->update($this->repository, $operation);
    }

    public function testUninstall(): void
    {
        $installer = $this->createInstallerMock();
        $manager = new InstallationManager($this->loop, $this->io);
        $manager->addInstaller($installer);

        $package = $this->createPackageMock();
        $operation = new UninstallOperation($package);

        $package
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('library'));

        $installer
            ->expects($this->once())
            ->method('uninstall')
            ->with($this->repository, $package);

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->will($this->returnValue(true));

        $manager->uninstall($this->repository, $operation);
    }

    public function testInstallBinary(): void
    {
        $installer = $this->getMockBuilder('Composer\Installer\LibraryInstaller')
            ->disableOriginalConstructor()
            ->getMock();
        $manager = new InstallationManager($this->loop, $this->io);
        $manager->addInstaller($installer);

        $package = $this->createPackageMock();

        $package
            ->expects($this->once())
            ->method('getType')
            ->will($this->returnValue('library'));

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->will($this->returnValue(true));

        $installer
            ->expects($this->once())
            ->method('ensureBinariesPresence')
            ->with($package);

        $manager->ensureBinariesPresence($package);
    }

    /** @dataProvider provideScriptModes */
    public function testExecuteBatchesRepositoryWritesForSingleBatch(bool $runScripts): void
    {
        $file = $this->initTempComposer().'/vendor/composer/installed.json';
        $repo = $this->createRepository($file, true);
        $manager = $this->createBatchManager($runScripts ? $this->createEventDispatcher() : null);
        $expected = [];
        $operations = [];
        for ($i = 1; $i <= 10; $i++) {
            $name = sprintf('vendor/pkg-%02d', $i);
            $expected[] = $name;
            $operations[] = self::installOperation($name);
        }

        $manager->execute($repo, $operations, true, $runScripts);

        self::assertSame([$expected], $this->writes);
        self::assertSame($expected, self::installedPackageNames($file));
        self::assertFileExists(dirname($file).'/installed.php');
        $installed = include dirname($file).'/installed.php';
        foreach ($expected as $name) {
            self::assertArrayHasKey($name, $installed['versions']);
        }
    }

    /** @return array<string, array{bool}> */
    public static function provideScriptModes(): array
    {
        return ['scripts disabled' => [false], 'scripts enabled without listeners' => [true]];
    }

    public function testSkippedPackageScriptsAreReportedOncePerEventAndWritesStayBatched(): void
    {
        $repo = $this->createRepository($this->initTempComposer().'/installed.json');
        $events = [PackageEvents::PRE_PACKAGE_INSTALL, PackageEvents::POST_PACKAGE_INSTALL];
        $root = self::getRootPackage();
        $root->setScripts(array_fill_keys($events, ['@php -r "exit(1);"']));
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $server = $_SERVER;
        try {
            $_SERVER['COMPOSER_SKIP_SCRIPTS'] = implode(',', $events);
            $manager = $this->createBatchManager($this->createEventDispatcher($root, $io));
            $manager->execute($repo, [self::installOperation('vendor/a'), self::installOperation('vendor/b')]);
        } finally {
            $_SERVER = $server;
        }

        foreach ($events as $event) {
            self::assertSame(2, substr_count($io->getOutput(), 'Skipped script listeners for '.$event.' because of COMPOSER_SKIP_SCRIPTS'), $event);
        }
        self::assertSame([['vendor/a', 'vendor/b']], $this->writes);
    }

    public function testExecuteFlushesAtPluginBatchBoundaries(): void
    {
        $repo = $this->createRepository($this->initTempComposer().'/installed.json');
        $this->createBatchManager()->execute($repo, [
            self::installOperation('vendor/pkg-a'),
            self::installOperation('vendor/pkg-b'),
            self::installOperation('vendor/plugin', 'composer-plugin'),
            self::installOperation('vendor/pkg-c'),
            self::installOperation('vendor/pkg-d'),
        ], true, false);

        self::assertSame([
            ['vendor/pkg-a', 'vendor/pkg-b'],
            ['vendor/pkg-a', 'vendor/pkg-b', 'vendor/plugin'],
            ['vendor/pkg-a', 'vendor/pkg-b', 'vendor/pkg-c', 'vendor/pkg-d', 'vendor/plugin'],
        ], $this->writes);
    }

    public function testExecuteNoopOperationsStillWritesOnceAndDownloadOnlySkipsWrite(): void
    {
        $file = $this->initTempComposer().'/vendor/composer/installed.json';
        $repo = $this->createRepository($file, true);
        $manager = $this->createBatchManager();

        $manager->execute($repo, [], true, false);
        self::assertSame([[]], $this->writes);
        self::assertFileExists(dirname($file).'/InstalledVersions.php');

        $manager->execute($repo, [self::installOperation('vendor/dl-only')], true, false, true);
        self::assertSame([[]], $this->writes);
    }

    public function testExecuteAliasOperationsPersistChangesWithoutAddingWritesForNoopAliases(): void
    {
        $file = $this->initTempComposer().'/vendor/composer/installed.json';
        $repo = $this->createRepository($file, true);
        $manager = $this->createBatchManager();
        $package = self::package('vendor/base');
        $repo->addPackage(clone $package);
        $alias = new AliasPackage($package, '1.9999999.9999999.9999999-dev', '1.x-dev');

        $manager->execute($repo, [
            self::installOperation('vendor/plugin-1', 'composer-plugin'),
            new MarkAliasInstalledOperation($alias),
        ], true, false);
        self::assertCount(2, $this->writes);
        $installed = include dirname($file).'/installed.php';
        self::assertSame(['1.x-dev'], $installed['versions']['vendor/base']['aliases']);

        $this->writes = [];
        $manager->execute($repo, [
            self::installOperation('vendor/plugin-2', 'composer-plugin'),
            new MarkAliasInstalledOperation($alias),
        ], true, false);
        self::assertCount(1, $this->writes, 'Reinstalling an existing alias should only write the plugin batch');

        $this->writes = [];
        $manager->execute($repo, [
            self::installOperation('vendor/plugin-3', 'composer-plugin'),
            new MarkAliasUninstalledOperation($alias),
        ], true, false);
        self::assertCount(2, $this->writes);
        $installed = include dirname($file).'/installed.php';
        self::assertSame([], $installed['versions']['vendor/base']['aliases']);

        $this->writes = [];
        $manager->execute($repo, [
            self::installOperation('vendor/peer'),
            new MarkAliasInstalledOperation($alias),
        ], true, false);
        self::assertCount(1, $this->writes);
        $installed = include dirname($file).'/installed.php';
        self::assertSame(['1.x-dev'], $installed['versions']['vendor/base']['aliases']);
        self::assertArrayHasKey('vendor/peer', $installed['versions']);
    }

    public function testExecutePrePackageListenerSeesEarlierSynchronousInstall(): void
    {
        $file = $this->initTempComposer().'/vendor/composer/installed.json';
        $repo = $this->createRepository($file, true);
        $dispatcher = $this->createEventDispatcher();
        $seen = [];
        $dispatcher->addListener(PackageEvents::PRE_PACKAGE_INSTALL, static function (PackageEvent $event) use ($file, &$seen): void {
            $op = $event->getOperation();
            if ($op instanceof InstallOperation && $op->getPackage()->getName() === 'vendor/meta-2') {
                $seen = self::installedPackageNames($file);
                $installed = include dirname($file).'/installed.php';
                self::assertArrayHasKey('vendor/meta-1', $installed['versions']);
            }
        });

        $this->createBatchManager($dispatcher)->execute($repo, [
            self::installOperation('vendor/meta-1'),
            self::installOperation('vendor/meta-2'),
        ]);

        self::assertSame(['vendor/meta-1'], $seen);
    }

    /**
     * @testWith [false]
     *           [true]
     */
    public function testExecutePostPackageListenerSeesFlushedBatchAndPersistsOnlyCompletedChanges(bool $fails): void
    {
        $file = $this->initTempComposer().'/installed.json';
        $repo = $this->createRepository($file);
        $dispatcher = $this->createEventDispatcher();
        $manager = $this->createBatchManager($dispatcher);
        $seen = [];
        $dispatcher->addListener(PackageEvents::POST_PACKAGE_INSTALL, static function (PackageEvent $event) use ($file, $manager, $repo, $fails, &$seen): void {
            $op = $event->getOperation();
            if ($op instanceof InstallOperation && $op->getPackage()->getName() === 'vendor/pkg-1') {
                $seen = self::installedPackageNames($file);
                $manager->execute($repo, [self::installOperation('vendor/nested-in-post')], false, false);
                $repo->addPackage(self::package('vendor/added-in-post'));
                if ($fails) {
                    throw new \RuntimeException('post listener failed');
                }
            }
        });

        $operations = [self::installOperation('vendor/pkg-1'), self::installOperation('vendor/pkg-2')];
        $expected = ['vendor/nested-in-post', 'vendor/pkg-1', 'vendor/pkg-2'];
        if ($fails) {
            self::assertBatchFails('post listener failed', $manager, $repo, $operations, true);
        } else {
            $manager->execute($repo, $operations);
            array_unshift($expected, 'vendor/added-in-post');
        }

        self::assertSame(['vendor/pkg-1', 'vendor/pkg-2'], $seen);
        $data = (new JsonFile($file))->read();
        self::assertSame($expected, array_column($data['packages'], 'name'));
        self::assertSame(!$fails, $data['dev']);
    }

    public function testNestedExecuteDuringRepositoryWritePersistsBothRepositories(): void
    {
        $dir = $this->initTempComposer();
        $manager = $this->createBatchManager();
        $inner = $this->createRepository($dir.'/inner.json');
        $outer = $this->createRepository($dir.'/outer.json', false, static function () use ($manager, $inner): void {
            $manager->execute($inner, [self::installOperation('vendor/inner')], false, false);
        });

        $manager->execute($outer, [self::installOperation('vendor/outer')], true, false);

        self::assertSame([['vendor/outer'], ['vendor/inner']], $this->writes);
        self::assertSame(['vendor/inner'], self::installedPackageNames($dir.'/inner.json'));
        self::assertSame(['vendor/outer'], self::installedPackageNames($dir.'/outer.json'));
    }

    public function testNestedExecuteDuringWriteToSameRepositoryPersistsNewPackages(): void
    {
        $file = $this->initTempComposer().'/installed.json';
        $manager = $this->createBatchManager();
        $nested = false;
        $repo = $this->createRepository($file, false, function () use ($manager, &$repo, &$nested): void {
            if (!$nested) {
                $nested = true;
                assert($repo instanceof InstalledFilesystemRepository);
                $manager->execute($repo, [], false, false);
                self::assertCount(1, $this->writes, 'An empty nested execute must not re-enter the active write');
                $manager->execute($repo, [self::installOperation('vendor/inner')], false, false);
            }
        });

        $manager->execute($repo, [self::installOperation('vendor/outer')], true, false);

        $data = (new JsonFile($file))->read();
        self::assertTrue($data['dev']);
        self::assertSame(['vendor/inner', 'vendor/outer'], array_column($data['packages'], 'name'));
    }

    public function testExecuteMidBatchFailureRunsCleanupAndFlushesCompletedPackages(): void
    {
        $file = $this->initTempComposer().'/installed.json';
        $timeline = [];
        $repo = $this->createRepository($file, false, static function () use (&$timeline): void {
            $timeline[] = 'write';
        });
        $installer = $this->createFailingInstaller('pkg-2 install boom');
        $installer->method('cleanup')->willReturnCallback(static function (string $type, PackageInterface $pkg) use (&$timeline): PromiseInterface {
            $timeline[] = 'cleanup:'.$pkg->getName();

            return \React\Promise\resolve(null);
        });
        $manager = $this->createBatchManager();
        $manager->addInstaller($installer);

        self::assertBatchFails('pkg-2 install boom', $manager, $repo, $this->distInstalls(), false);
        self::assertSame(['vendor/pkg-1'], self::installedPackageNames($file));
        $cleanup = array_search('cleanup:vendor/pkg-2', $timeline, true);
        $write = array_search('write', $timeline, true);
        self::assertIsInt($cleanup);
        self::assertIsInt($write);
        self::assertLessThan($write, $cleanup);
    }

    /**
     * @dataProvider provideCleanupFailures
     * @param list<string> $expected
     */
    public function testCleanupFailurePersistsLastCompletedOperation(bool $customInstaller, bool $failureFirst, array $expected, ?string $nested = null): void
    {
        $dir = $this->initTempComposer();
        $manager = $this->createBatchManager();
        $repo = $this->createRepository($dir.'/installed.json', true);
        $nestedManager = $nested === 'separate' ? $this->createBatchManager() : $manager;
        $downloads = $this->createMock(DownloadManager::class);
        $downloads->method('download')->willReturn(\React\Promise\resolve(null));
        $downloads->method('install')->willReturn(\React\Promise\resolve(null));
        $downloads->method('prepare')->willReturnCallback(static function (string $type, PackageInterface $package) use ($nested, $nestedManager, $repo): PromiseInterface {
            if ($nested !== null && $package->getName() === 'vendor/pkg-2') {
                $nestedManager->execute($repo, [self::installOperation('vendor/nested')], true, false);
            }

            return \React\Promise\resolve(null);
        });
        $downloads->method('cleanup')->willReturnCallback(static function (string $type, PackageInterface $package): PromiseInterface {
            if ($package->getName() === 'vendor/pkg-2') {
                throw new \RuntimeException('cleanup failed');
            }

            return \React\Promise\resolve(null);
        });
        $composer = new Composer();
        $composer->setConfig(new Config(false, $dir));
        $composer->setDownloadManager($downloads);
        $installer = $customInstaller
            ? new class($this->io, $composer) extends LibraryInstaller {}
            : new LibraryInstaller($this->io, $composer);
        $manager->addInstaller($installer);
        if ($nestedManager !== $manager) {
            $nestedManager->addInstaller($installer);
        }
        $operations = $this->distInstalls();

        self::assertBatchFails('cleanup failed', $manager, $repo, $failureFirst ? array_reverse($operations) : $operations, false);
        foreach ($operations as $operation) {
            self::assertTrue($repo->hasPackage($operation->getPackage()));
        }
        self::assertSame($expected, self::installedPackageNames($dir.'/installed.json'));
        $installed = require $dir.'/installed.php';
        unset($installed['versions']['__root__']);
        self::assertSame($expected, array_keys($installed['versions']));
    }

    /** @return array<string, array{0: bool, 1: bool, 2: list<string>, 3?: string}> */
    public static function provideCleanupFailures(): array
    {
        return [
            'library, failure last' => [false, false, ['vendor/pkg-1']],
            'library, failure first' => [false, true, ['vendor/pkg-1', 'vendor/pkg-2']],
            'custom, failure last' => [true, false, ['vendor/pkg-1']],
            'custom, failure first' => [true, true, ['vendor/pkg-1', 'vendor/pkg-2']],
            'nested install before failure' => [true, false, ['vendor/nested', 'vendor/pkg-1'], 'same'],
            'separate manager installs before failure' => [true, false, ['vendor/nested', 'vendor/pkg-1'], 'separate'],
        ];
    }

    public function testExecutePreListenerFailureAfterAsyncOpCompletesDuringCleanupAndFlushes(): void
    {
        $file = $this->initTempComposer().'/installed.json';
        /** @var Deferred<null> $pending */
        $pending = new Deferred();
        $events = [];
        $http = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $http->method('countActiveJobs')->willReturnCallback(static function () use ($pending): int {
            $pending->resolve(null);

            return 0;
        });

        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturn(true);
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('install')->willReturnCallback(static function ($repo, PackageInterface $pkg) use ($pending, &$events): PromiseInterface {
            return $pending->promise()->then(static function () use ($repo, $pkg, &$events): void {
                $repo->addPackage(clone $pkg);
                $events[] = 'installed';
            });
        });
        $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));

        $dispatcher = $this->createEventDispatcher();
        $dispatcher->addListener(PackageEvents::PRE_PACKAGE_INSTALL, static function (PackageEvent $event) use (&$events): void {
            $op = $event->getOperation();
            if ($op instanceof InstallOperation && $op->getPackage()->getName() === 'vendor/pkg-2') {
                $events[] = 'listener failed';
                throw new \RuntimeException('pre-listener boom');
            }
        });

        $manager = new InstallationManager(new Loop($http), $this->io, $dispatcher);
        $manager->addInstaller($installer);
        self::assertBatchFails('pre-listener boom', $manager, $this->createRepository($file), $this->distInstalls(), true);
        self::assertSame(['listener failed', 'installed'], $events);
        self::assertSame(['vendor/pkg-1'], self::installedPackageNames($file));
    }

    /** @dataProvider provideWriteFailures */
    public function testExecutePropagatesPrimaryExceptionWhenRepositoryWriteFails(bool $duringRecovery): void
    {
        $file = $this->initTempComposer().'/installed.json';
        $io = new BufferIO();
        $manager = new InstallationManager(new Loop(new HttpDownloaderMock()), $io);
        $manager->addInstaller(new MetapackageInstaller($io));
        $repo = $this->createRepository($file, false, static function (): void {
            throw new \RuntimeException('disk full');
        });
        $operations = [self::installOperation('vendor/pkg-1')];
        if ($duringRecovery) {
            $installer = $this->createFailingInstaller('primary install failure');
            $installer->method('cleanup')->willReturn(\React\Promise\reject(new \RuntimeException('cleanup rejected')));
            $manager->addInstaller($installer);
            $operations[] = self::installOperation('vendor/pkg-2');
            $operations[1]->getPackage()->setInstallationSource('dist');
        }

        self::assertBatchFails($duringRecovery ? 'primary install failure' : 'disk full', $manager, $repo, $operations, false);
        self::assertCount(1, $this->writes);
        if ($duringRecovery) {
            self::assertStringContainsString('Failed to clean up after error: cleanup rejected', $io->getOutput());
            self::assertStringContainsString('Failed to save installed repository state after error: disk full', $io->getOutput());
        } else {
            self::assertStringNotContainsString('Failed to save installed repository state after error', $io->getOutput());
        }
    }

    /** @return array<string, array{bool}> */
    public static function provideWriteFailures(): array
    {
        return ['normal flush' => [false], 'error recovery flush' => [true]];
    }

    public function testExecuteSignalMidBatchFlushesCompletedPackageBeforeExiting(): void
    {
        $dir = $this->initTempComposer();
        $process = $this->runSignalScenario('mid-batch', $dir);

        self::assertStringContainsString('unflushed-before-signal', $process->getOutput());
        self::assertSame(['vendor/pkg-1'], self::installedPackageNames($dir.'/installed.json'));
    }

    public function testExecuteSignalDuringNestedExecuteFlushesOuterDirtyRepository(): void
    {
        $dir = $this->initTempComposer();
        $this->runSignalScenario('nested', $dir);

        self::assertSame(['vendor/outer-1'], self::installedPackageNames($dir.'/installed.json'));
        self::assertSame(['vendor/inner-1'], self::installedPackageNames($dir.'/inner.json'));
    }

    public function testExecuteSignalDuringRepoWriteDefersExitUntilWriteCompletes(): void
    {
        $dir = $this->initTempComposer();
        $process = $this->runSignalScenario('during-write', $dir);

        self::assertFileExists($dir.'/write-finished');
        self::assertSame('write-completed', file_get_contents($dir.'/write-finished'));
        self::assertStringNotContainsString('unexpected-return', $process->getOutput());
        self::assertSame(['vendor/meta-1'], self::installedPackageNames($dir.'/installed.json'));
    }

    private function runSignalScenario(string $scenario, string $dir): Process
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('pcntl/posix extensions and proc_open are required');
        }

        $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/installer/installation-manager-signal.php', $scenario, $dir], null, null, null, 10.0);
        try {
            $process->run();
        } catch (ProcessSignaledException $e) {
            // Symfony may throw even when the child received the expected signal.
        }

        self::assertTrue(
            ($process->hasBeenSignaled() && $process->getTermSignal() === SIGTERM) || $process->getExitCode() === 128 + SIGTERM,
            'Expected SIGTERM, got exit code '.$process->getExitCode().': '.$process->getErrorOutput().$process->getOutput()
        );

        return $process;
    }

    /** @return list<string> */
    private static function installedPackageNames(string $file): array
    {
        self::assertFileExists($file);

        return array_column((new JsonFile($file))->read()['packages'], 'name');
    }

    private static function installOperation(string $name, string $type = 'metapackage'): InstallOperation
    {
        return new InstallOperation(self::package($name, $type));
    }

    private static function package(string $name, string $type = 'metapackage'): Package
    {
        $pkg = new Package($name, '1.0.0.0', '1.0.0');
        $pkg->setType($type);

        return $pkg;
    }

    /** @return list<InstallOperation> */
    private function distInstalls(): array
    {
        $operations = [self::installOperation('vendor/pkg-1', 'library'), self::installOperation('vendor/pkg-2', 'library')];
        foreach ($operations as $operation) {
            $operation->getPackage()->setInstallationSource('dist');
        }

        return $operations;
    }

    private function createBatchManager(?EventDispatcher $dispatcher = null): InstallationManager
    {
        $manager = new InstallationManager(new Loop(new HttpDownloaderMock()), $this->io, $dispatcher);
        $manager->addInstaller(new NoopInstaller());
        $manager->addInstaller(new MetapackageInstaller($this->io));

        return $manager;
    }

    /**
     * @return InstallerInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createFailingInstaller(string $message)
    {
        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturn(true);
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('install')->willReturnCallback(static function ($repo, PackageInterface $pkg) use ($message): PromiseInterface {
            if ($pkg->getName() === 'vendor/pkg-2') {
                return \React\Promise\reject(new \RuntimeException($message));
            }
            $repo->addPackage(clone $pkg);

            return \React\Promise\resolve(null);
        });

        return $installer;
    }

    /**
     * @param list<InstallOperation> $operations
     */
    private static function assertBatchFails(string $message, InstallationManager $manager, InstalledFilesystemRepository $repo, array $operations, bool $runScripts): void
    {
        try {
            $manager->execute($repo, $operations, true, $runScripts);
        } catch (\RuntimeException $e) {
            self::assertSame($message, $e->getMessage());

            return;
        }

        self::fail('Expected '.$message);
    }

    /** @param (callable(): void)|null $onWrite */
    private function createRepository(string $path, bool $dumpVersions = false, ?callable $onWrite = null): InstalledFilesystemRepository
    {
        $file = new class($path) extends JsonFile {
            /** @var callable(array<mixed>): void */
            public $record;

            /** @param mixed[] $hash */
            public function write(array $hash, int $options = JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE): void
            {
                ($this->record)($hash);
                parent::write($hash, $options);
            }
        };
        $file->record = function (array $hash) use ($onWrite): void {
            $this->writes[] = array_column($hash['packages'], 'name');
            if ($onWrite !== null) {
                $onWrite();
            }
        };

        return new InstalledFilesystemRepository($file, $dumpVersions, $dumpVersions ? new RootPackage('__root__', '1.0.0.0', '1.0.0') : null);
    }

    private function createEventDispatcher(?RootPackage $root = null, ?BufferIO $io = null): EventDispatcher
    {
        $composer = new Composer();
        $config = new Config(false);
        $composer->setConfig($config);
        $composer->setPackage($root ?? self::getRootPackage());
        $rm = new RepositoryManager(new NullIO(), $config, new HttpDownloaderMock());
        $rm->setLocalRepository(new InstalledArrayRepository([]));
        $composer->setRepositoryManager($rm);
        $dispatcher = new EventDispatcher($composer, $io ?? new NullIO());
        $composer->setAutoloadGenerator(new AutoloadGenerator($dispatcher));
        $composer->setInstallationManager(new InstallationManagerMock());

        return $dispatcher;
    }

    /**
     * @return \Composer\Installer\InstallerInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createInstallerMock()
    {
        return $this->getMockBuilder('Composer\Installer\InstallerInterface')
            ->getMock();
    }

    /**
     * @return \Composer\Package\PackageInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createPackageMock()
    {
        $mock = $this->getMockBuilder('Composer\Package\PackageInterface')
            ->getMock();

        return $mock;
    }
}
