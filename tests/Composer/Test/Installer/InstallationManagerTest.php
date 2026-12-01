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
use Composer\EventDispatcher\EventDispatcher;
use Composer\Installer\InstallationManager;
use Composer\Installer\InstallerInterface;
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
use Composer\Util\Filesystem;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

class InstallationManagerTest extends TestCase
{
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

    public function testExecuteBatchesRepositoryWritesForSingleBatch(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            $writeCalls = 0;
            $repo = new InstalledFilesystemRepository(
                $this->createSpyJsonFile($file, static function () use (&$writeCalls): void {
                    $writeCalls++;
                }),
                true,
                new RootPackage('__root__', '1.0.0.0', '1.0.0')
            );
            $manager = new InstallationManager($this->createRealLoop(), $this->io);
            $manager->addInstaller(new MetapackageInstaller($this->io));

            $operations = [];
            $expected = [];
            for ($i = 1; $i <= 10; $i++) {
                $name = sprintf('vendor/pkg-%02d', $i);
                $expected[] = $name;
                $pkg = new Package($name, '1.0.0.0', '1.0.0');
                $pkg->setType('metapackage');
                $operations[] = new InstallOperation($pkg);
            }

            $manager->execute($repo, $operations, true, false);

            self::assertSame(1, $writeCalls);
            self::assertFileExists($file);
            self::assertFileExists(dirname($file).'/installed.php');
            $data = (new JsonFile($file))->read();
            self::assertSame($expected, array_column($data['packages'], 'name'));
            $installedPhp = include dirname($file).'/installed.php';
            foreach ($expected as $name) {
                self::assertArrayHasKey($name, $installedPhp['versions']);
            }
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteFlushesAtPluginBatchBoundaries(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            $snapshots = [];
            $repo = new InstalledFilesystemRepository($this->createSpyJsonFile($file, static function (array $hash) use (&$snapshots): void {
                $snapshots[] = array_column($hash['packages'], 'name');
            }));

            $pluginInstaller = $this->createSimpleInstaller('composer-plugin');
            $manager = new InstallationManager($this->createRealLoop(), $this->io);
            $manager->addInstaller(new MetapackageInstaller($this->io));
            $manager->addInstaller($pluginInstaller);

            $pkgA = $this->createMetaPackage('vendor/pkg-a');
            $pkgB = $this->createMetaPackage('vendor/pkg-b');
            $plugin = new Package('vendor/plugin', '1.0.0.0', '1.0.0');
            $plugin->setType('composer-plugin');
            $pkgC = $this->createMetaPackage('vendor/pkg-c');
            $pkgD = $this->createMetaPackage('vendor/pkg-d');

            $manager->execute($repo, [
                new InstallOperation($pkgA),
                new InstallOperation($pkgB),
                new InstallOperation($plugin),
                new InstallOperation($pkgC),
                new InstallOperation($pkgD),
            ], true, false);

            self::assertSame([
                ['vendor/pkg-a', 'vendor/pkg-b'],
                ['vendor/pkg-a', 'vendor/pkg-b', 'vendor/plugin'],
                ['vendor/pkg-a', 'vendor/pkg-b', 'vendor/pkg-c', 'vendor/pkg-d', 'vendor/plugin'],
            ], $snapshots);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteNoopOperationsStillWritesOnceAndDownloadOnlySkipsWrite(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            /** @var list<int> $writes */
            $writes = [];
            $repo = new InstalledFilesystemRepository(
                $this->createSpyJsonFile($file, static function () use (&$writes): void {
                    $writes[] = 1;
                }),
                true,
                new RootPackage('__root__', '1.0.0.0', '1.0.0')
            );
            $manager = new InstallationManager($this->createRealLoop(), $this->io);
            $manager->addInstaller(new MetapackageInstaller($this->io));

            $manager->execute($repo, [], true, false);
            self::assertCount(1, $writes);
            self::assertFileExists(dirname($file).'/InstalledVersions.php');

            $manager->execute($repo, [new InstallOperation($this->createMetaPackage('vendor/dl-only'))], true, false, true);
            self::assertCount(1, $writes);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteAliasOperationsPersistChangesWithoutAddingWritesForNoopAliases(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            /** @var list<int> $writes */
            $writes = [];
            $repo = new InstalledFilesystemRepository(
                $this->createSpyJsonFile($file, static function () use (&$writes): void {
                    $writes[] = 1;
                }),
                true,
                new RootPackage('__root__', '1.0.0.0', '1.0.0')
            );

            $manager = new InstallationManager($this->createRealLoop(), $this->io);
            $manager->addInstaller(new MetapackageInstaller($this->io));
            $manager->addInstaller($this->createSimpleInstaller('composer-plugin'));

            $pkg = $this->createMetaPackage('vendor/base');
            $alias = new AliasPackage($pkg, '1.9999999.9999999.9999999-dev', '1.x-dev');
            $plugin1 = new Package('vendor/plugin-1', '1.0.0.0', '1.0.0');
            $plugin1->setType('composer-plugin');
            $plugin2 = new Package('vendor/plugin-2', '1.0.0.0', '1.0.0');
            $plugin2->setType('composer-plugin');
            $plugin3 = new Package('vendor/plugin-3', '1.0.0.0', '1.0.0');
            $plugin3->setType('composer-plugin');

            // Batch 1: [plugin1], Batch 2: [real MarkAliasInstalled] -> 2 writes, alias persisted in installed.php
            $repo->addPackage(clone $pkg);
            $manager->execute($repo, [
                new InstallOperation($plugin1),
                new MarkAliasInstalledOperation($alias),
            ], true, false);
            self::assertCount(2, $writes);
            $installedPhp = include dirname($file).'/installed.php';
            self::assertSame(['1.x-dev'], $installedPhp['versions']['vendor/base']['aliases']);

            // Batch 1: [plugin2], Batch 2: [no-op MarkAliasInstalled (already present)] -> 1 write (no trailing write)
            $writes = [];
            $manager->execute($repo, [
                new InstallOperation($plugin2),
                new MarkAliasInstalledOperation($alias),
            ], true, false);
            self::assertCount(1, $writes);

            // Batch 1: [plugin3], Batch 2: [real MarkAliasUninstalled] -> 2 writes, alias removed
            $writes = [];
            $manager->execute($repo, [
                new InstallOperation($plugin3),
                new MarkAliasUninstalledOperation($alias),
            ], true, false);
            self::assertCount(2, $writes);
            $installedPhpAfterRemove = include dirname($file).'/installed.php';
            self::assertSame([], $installedPhpAfterRemove['versions']['vendor/base']['aliases']);

            // Same batch: [peer meta, real MarkAliasInstalled] -> 1 single write persists both
            $writes = [];
            $manager->execute($repo, [
                new InstallOperation($this->createMetaPackage('vendor/peer')),
                new MarkAliasInstalledOperation($alias),
            ], true, false);
            self::assertCount(1, $writes);
            $installedPhpSameBatch = include dirname($file).'/installed.php';
            self::assertSame(['1.x-dev'], $installedPhpSameBatch['versions']['vendor/base']['aliases']);
            self::assertArrayHasKey('vendor/peer', $installedPhpSameBatch['versions']);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecutePrePackageListenerFlushesEarlierSyncOpWhileNoListenerKeepsSingleWrite(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $fileNoListener = $dir.'/no-listener/vendor/composer/installed.json';
        $fileWithListener = $dir.'/with-listener/vendor/composer/installed.json';

        try {
            $loop = $this->createRealLoop();

            // Without PRE/POST listeners registered, 10 synchronous metapackages still batch into 1 write
            $noListenerWrites = 0;
            $repoNoListener = new InstalledFilesystemRepository($this->createSpyJsonFile($fileNoListener, static function () use (&$noListenerWrites): void {
                $noListenerWrites++;
            }));
            $managerNoListener = new InstallationManager($loop, $this->io, $this->createEventDispatcher());
            $managerNoListener->addInstaller(new MetapackageInstaller($this->io));

            $ops = [];
            for ($i = 1; $i <= 10; $i++) {
                $ops[] = new InstallOperation($this->createMetaPackage('vendor/meta-'.$i));
            }
            $managerNoListener->execute($repoNoListener, $ops, true, true);
            self::assertSame(1, $noListenerWrites);

            // With a PRE_PACKAGE_INSTALL listener registered, meta-1 flushes before meta-2's PRE listener runs
            $seenInSecondPre = null;
            $seenInstalledPhp = null;
            $dispatcher = $this->createEventDispatcher();
            $dispatcher->addListener(PackageEvents::PRE_PACKAGE_INSTALL, static function (PackageEvent $event) use ($fileWithListener, &$seenInSecondPre, &$seenInstalledPhp): void {
                $op = $event->getOperation();
                if ($op instanceof InstallOperation && $op->getPackage()->getName() === 'vendor/meta-2') {
                    $data = is_file($fileWithListener) ? (new JsonFile($fileWithListener))->read() : ['packages' => []];
                    $seenInSecondPre = array_column($data['packages'], 'name');
                    $installedPhpPath = dirname($fileWithListener).'/installed.php';
                    $seenInstalledPhp = is_file($installedPhpPath) ? array_keys((include $installedPhpPath)['versions']) : [];
                }
            });

            $repoWithListener = new InstalledFilesystemRepository(
                new JsonFile($fileWithListener),
                true,
                new RootPackage('__root__', '1.0.0.0', '1.0.0')
            );
            $managerWithListener = new InstallationManager($loop, $this->io, $dispatcher);
            $managerWithListener->addInstaller(new MetapackageInstaller($this->io));

            $managerWithListener->execute($repoWithListener, [
                new InstallOperation($this->createMetaPackage('vendor/meta-1')),
                new InstallOperation($this->createMetaPackage('vendor/meta-2')),
            ], true, true);

            self::assertSame(['vendor/meta-1'], $seenInSecondPre);
            self::assertContains('vendor/meta-1', (array) $seenInstalledPhp);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecutePostPackageListenerSeesFlushedBatchAndTrailingWritePersistsMutationsAndDevMode(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            $loop = $this->createRealLoop();
            $repo = new InstalledFilesystemRepository(new JsonFile($file));
            $dispatcher = $this->createEventDispatcher();
            $manager = new InstallationManager($loop, $this->io, $dispatcher);
            $manager->addInstaller(new MetapackageInstaller($this->io));

            $seenInPost = null;
            $extraPkg = $this->createMetaPackage('vendor/added-in-post');
            $nestedPkg = $this->createMetaPackage('vendor/nested-in-post');
            $nestedRan = false;

            $dispatcher->addListener(PackageEvents::POST_PACKAGE_INSTALL, static function (PackageEvent $event) use ($file, $repo, $manager, $extraPkg, $nestedPkg, &$seenInPost, &$nestedRan): void {
                $op = $event->getOperation();
                if ($op instanceof InstallOperation && $op->getPackage()->getName() === 'vendor/pkg-1') {
                    $data = (new JsonFile($file))->read();
                    $seenInPost = array_column($data['packages'], 'name');
                }
                if (!$nestedRan) {
                    $nestedRan = true;
                    // Nested execute() writes with devMode=false; adding $extraPkg afterward proves
                    // the outer trailing write both persists $extraPkg and restores devMode=true
                    $manager->execute($repo, [new InstallOperation($nestedPkg)], false, false);
                    $repo->addPackage($extraPkg);
                }
            });

            $manager->execute($repo, [
                new InstallOperation($this->createMetaPackage('vendor/pkg-1')),
                new InstallOperation($this->createMetaPackage('vendor/pkg-2')),
            ], true, true);

            self::assertSame(['vendor/pkg-1', 'vendor/pkg-2'], $seenInPost);
            $finalData = (new JsonFile($file))->read();
            self::assertTrue($finalData['dev']);
            self::assertSame(
                ['vendor/added-in-post', 'vendor/nested-in-post', 'vendor/pkg-1', 'vendor/pkg-2'],
                array_column($finalData['packages'], 'name')
            );
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteMidBatchFailureRunsCleanupAndFlushesCompletedPackages(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            $timeline = [];
            $repo = new InstalledFilesystemRepository($this->createSpyJsonFile($file, static function () use (&$timeline): void {
                $timeline[] = 'write';
            }));

            $installer = $this->createInstallerMock();
            $installer->method('supports')->willReturn(true);
            $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
            $installer->method('install')->willReturnCallback(static function ($targetRepo, PackageInterface $pkg) use (&$timeline): PromiseInterface {
                if ($pkg->getName() === 'vendor/pkg-2') {
                    return \React\Promise\reject(new \RuntimeException('pkg-2 install boom'));
                }
                $targetRepo->addPackage(clone $pkg);
                $timeline[] = 'installed:'.$pkg->getName();

                return \React\Promise\resolve(null);
            });
            $installer->method('cleanup')->willReturnCallback(static function (string $type, PackageInterface $pkg) use (&$timeline): PromiseInterface {
                $timeline[] = 'cleanup:'.$pkg->getName();

                return \React\Promise\resolve(null);
            });

            $manager = new InstallationManager($this->createRealLoop(), $this->io);
            $manager->addInstaller($installer);

            $pkg1 = new Package('vendor/pkg-1', '1.0.0.0', '1.0.0');
            $pkg1->setInstallationSource('dist');
            $pkg2 = new Package('vendor/pkg-2', '1.0.0.0', '1.0.0');
            $pkg2->setInstallationSource('dist');

            try {
                $manager->execute($repo, [
                    new InstallOperation($pkg1),
                    new InstallOperation($pkg2),
                ], true, false);
                self::fail('Expected RuntimeException was not thrown');
            } catch (\RuntimeException $e) {
                self::assertSame('pkg-2 install boom', $e->getMessage());
            }

            self::assertFileExists($file);
            self::assertSame(['vendor/pkg-1'], array_column((new JsonFile($file))->read()['packages'], 'name'));
            $cleanupIndex = array_search('cleanup:vendor/pkg-2', $timeline, true);
            $writeIndex = array_search('write', $timeline, true);
            self::assertIsInt($cleanupIndex);
            self::assertIsInt($writeIndex);
            self::assertLessThan($writeIndex, $cleanupIndex);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecutePreListenerFailureAfterAsyncOpCompletesDuringCleanupAndFlushes(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        try {
            /** @var Deferred<null> $pkg1Deferred */
            $pkg1Deferred = new Deferred();
            $resolvedInLoop = false;
            $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
            $httpDownloader->method('countActiveJobs')->willReturnCallback(static function () use ($pkg1Deferred, &$resolvedInLoop): int {
                if (!$resolvedInLoop) {
                    $resolvedInLoop = true;
                    $pkg1Deferred->resolve(null);
                }

                return 0;
            });
            $loop = new Loop($httpDownloader);

            $installer = $this->createInstallerMock();
            $installer->method('supports')->willReturn(true);
            $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
            $installer->method('install')->willReturnCallback(static function ($targetRepo, PackageInterface $pkg) use ($pkg1Deferred): PromiseInterface {
                return $pkg1Deferred->promise()->then(static function () use ($targetRepo, $pkg): void {
                    $targetRepo->addPackage(clone $pkg);
                });
            });
            $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));

            $dispatcher = $this->createEventDispatcher();
            $dispatcher->addListener(PackageEvents::PRE_PACKAGE_INSTALL, static function (PackageEvent $event): void {
                $op = $event->getOperation();
                if ($op instanceof InstallOperation && $op->getPackage()->getName() === 'vendor/pkg-2') {
                    throw new \RuntimeException('pre-listener boom');
                }
            });

            $repo = new InstalledFilesystemRepository(new JsonFile($file));
            $manager = new InstallationManager($loop, $this->io, $dispatcher);
            $manager->addInstaller($installer);

            $pkg1 = new Package('vendor/pkg-1', '1.0.0.0', '1.0.0');
            $pkg1->setInstallationSource('dist');
            $pkg2 = new Package('vendor/pkg-2', '1.0.0.0', '1.0.0');
            $pkg2->setInstallationSource('dist');

            try {
                $manager->execute($repo, [
                    new InstallOperation($pkg1),
                    new InstallOperation($pkg2),
                ], true, true);
                self::fail('Expected RuntimeException was not thrown');
            } catch (\RuntimeException $e) {
                self::assertSame('pre-listener boom', $e->getMessage());
            }

            self::assertTrue($resolvedInLoop);
            self::assertFileExists($file);
            self::assertSame(['vendor/pkg-1'], array_column((new JsonFile($file))->read()['packages'], 'name'));
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecutePreservesPrimaryExceptionWhenErrorRecoveryFlushThrowsAndPropagatesWriteErrorOnNormalCompletion(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $fileRecovery = $dir.'/recovery/installed.json';
        $fileNormal = $dir.'/normal/installed.json';

        try {
            $loop = $this->createRealLoop();

            // Case 1: recovery flush throws -> primary exception still propagates and warning is logged
            $bufferIo = new BufferIO();
            $recoveryWrites = 0;
            $repoRecovery = new InstalledFilesystemRepository($this->createSpyJsonFile($fileRecovery, static function () use (&$recoveryWrites): void {
                $recoveryWrites++;
                throw new \RuntimeException('disk full on recovery');
            }));

            $failingInstaller = $this->createInstallerMock();
            $failingInstaller->method('supports')->willReturn(true);
            $failingInstaller->method('prepare')->willReturn(\React\Promise\resolve(null));
            $failingInstaller->method('install')->willReturnCallback(static function ($targetRepo, PackageInterface $pkg): PromiseInterface {
                if ($pkg->getName() === 'vendor/pkg-2') {
                    return \React\Promise\reject(new \RuntimeException('primary install failure'));
                }
                $targetRepo->addPackage(clone $pkg);

                return \React\Promise\resolve(null);
            });
            $failingInstaller->method('cleanup')->willReturn(\React\Promise\resolve(null));

            $managerRecovery = new InstallationManager($loop, $bufferIo);
            $managerRecovery->addInstaller($failingInstaller);

            try {
                $managerRecovery->execute($repoRecovery, [
                    new InstallOperation(new Package('vendor/pkg-1', '1.0.0.0', '1.0.0')),
                    new InstallOperation(new Package('vendor/pkg-2', '1.0.0.0', '1.0.0')),
                ], true, false);
                self::fail('Expected RuntimeException was not thrown');
            } catch (\RuntimeException $e) {
                self::assertSame('primary install failure', $e->getMessage());
            }

            self::assertSame(1, $recoveryWrites);
            self::assertStringContainsString('Failed to save installed repository state after error: disk full on recovery', $bufferIo->getOutput());

            // Case 2: normal completion flush throws -> write exception propagates directly without extra recovery retry
            $normalIo = new BufferIO();
            $normalWrites = 0;
            $repoNormal = new InstalledFilesystemRepository($this->createSpyJsonFile($fileNormal, static function () use (&$normalWrites): void {
                $normalWrites++;
                throw new \RuntimeException('disk full on batch flush');
            }));

            $managerNormal = new InstallationManager($loop, $normalIo);
            $managerNormal->addInstaller(new MetapackageInstaller($normalIo));

            try {
                $managerNormal->execute($repoNormal, [
                    new InstallOperation($this->createMetaPackage('vendor/meta-1')),
                ], true, false);
                self::fail('Expected RuntimeException was not thrown');
            } catch (\RuntimeException $e) {
                self::assertSame('disk full on batch flush', $e->getMessage());
            }

            self::assertSame(1, $normalWrites);
            self::assertStringNotContainsString('Failed to save installed repository state after error', $normalIo->getOutput());
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteSignalMidBatchFlushesCompletedPackageBeforeExiting(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('pcntl/posix extensions and proc_open are required');
        }

        $dir = self::getUniqueTmpDirectory();
        $autoload = realpath(__DIR__.'/../../../../vendor/autoload.php');
        $file = $dir.'/vendor/composer/installed.json';
        $script = $dir.'/signal_mid_batch.php';

        $code = <<<'PHP'
<?php declare(strict_types=1);

require %s;

use Composer\Config;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\Installer\InstallationManager;
use Composer\Installer\InstallerInterface;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use React\Promise\PromiseInterface;

$file = %s;
$io = new NullIO();
$http = new class($io, new Config(false)) extends HttpDownloader {
    public function countActiveJobs(?int $index = null): int
    {
        return 0;
    }
};
$installer = new class($file) implements InstallerInterface {
    private $file;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    public function supports(string $packageType): bool
    {
        return true;
    }

    public function isInstalled(InstalledRepositoryInterface $repo, PackageInterface $package): bool
    {
        return $repo->hasPackage($package);
    }

    public function download(PackageInterface $package, ?PackageInterface $prevPackage = null): ?PromiseInterface
    {
        return null;
    }

    public function prepare(string $type, PackageInterface $package, ?PackageInterface $prevPackage = null): ?PromiseInterface
    {
        return null;
    }

    public function install(InstalledRepositoryInterface $repo, PackageInterface $package): ?PromiseInterface
    {
        if ($package->getName() === 'vendor/pkg-2') {
            echo is_file($this->file) ? "written-before-signal\n" : "unflushed-before-signal\n";
            posix_kill(getmypid(), SIGTERM);
        }
        $repo->addPackage(clone $package);

        return null;
    }

    public function update(InstalledRepositoryInterface $repo, PackageInterface $initial, PackageInterface $target): ?PromiseInterface
    {
        return null;
    }

    public function uninstall(InstalledRepositoryInterface $repo, PackageInterface $package): ?PromiseInterface
    {
        return null;
    }

    public function cleanup(string $type, PackageInterface $package, ?PackageInterface $prevPackage = null): ?PromiseInterface
    {
        return null;
    }

    public function getInstallPath(PackageInterface $package): ?string
    {
        return null;
    }
};

$repo = new InstalledFilesystemRepository(new JsonFile($file));
$manager = new InstallationManager(new Loop($http), $io);
$manager->addInstaller($installer);
$manager->execute($repo, [
    new InstallOperation(new Package('vendor/pkg-1', '1.0.0.0', '1.0.0')),
    new InstallOperation(new Package('vendor/pkg-2', '1.0.0.0', '1.0.0')),
], true, false);
PHP;

        file_put_contents($script, sprintf($code, var_export($autoload, true), var_export($file, true)));

        try {
            $process = $this->runSignaledPhpScript($script);
            $this->assertTerminatedBySignal($process, SIGTERM);
            self::assertStringContainsString('unflushed-before-signal', $process->getOutput());
            self::assertFileExists($file);
            self::assertSame(['vendor/pkg-1'], array_column((new JsonFile($file))->read()['packages'], 'name'));
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteSignalDuringNestedExecuteFlushesOuterDirtyRepository(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('pcntl/posix extensions and proc_open are required');
        }

        $dir = self::getUniqueTmpDirectory();
        $autoload = realpath(__DIR__.'/../../../../vendor/autoload.php');
        $outerFile = $dir.'/outer/installed.json';
        $innerFile = $dir.'/inner/installed.json';
        $script = $dir.'/signal_nested_execute.php';

        $code = <<<'PHP'
<?php declare(strict_types=1);

require %s;

use Composer\Config;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\Installer\InstallationManager;
use Composer\Installer\InstallerInterface;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use React\Promise\PromiseInterface;

$outerFile = %s;
$innerFile = %s;
$io = new NullIO();
$http = new class($io, new Config(false)) extends HttpDownloader {
    public function countActiveJobs(?int $index = null): int
    {
        return 0;
    }
};
$outerRepo = new InstalledFilesystemRepository(new JsonFile($outerFile));
$innerRepo = new InstalledFilesystemRepository(new JsonFile($innerFile));
$manager = new InstallationManager(new Loop($http), $io);

$installer = new class($manager, $innerRepo) implements InstallerInterface {
    private $manager;
    private $innerRepo;

    public function __construct(InstallationManager $manager, InstalledFilesystemRepository $innerRepo)
    {
        $this->manager = $manager;
        $this->innerRepo = $innerRepo;
    }

    public function supports(string $packageType): bool
    {
        return true;
    }

    public function isInstalled(InstalledRepositoryInterface $repo, PackageInterface $package): bool
    {
        return $repo->hasPackage($package);
    }

    public function download(PackageInterface $package, ?PackageInterface $prevPackage = null): ?PromiseInterface
    {
        return null;
    }

    public function prepare(string $type, PackageInterface $package, ?PackageInterface $prevPackage = null): ?PromiseInterface
    {
        return null;
    }

    public function install(InstalledRepositoryInterface $repo, PackageInterface $package): ?PromiseInterface
    {
        if ($package->getName() === 'vendor/outer-2') {
            $this->manager->execute($this->innerRepo, [
                new InstallOperation(new Package('vendor/inner-1', '1.0.0.0', '1.0.0')),
                new InstallOperation(new Package('vendor/inner-2', '1.0.0.0', '1.0.0')),
            ], true, false);
        } elseif ($package->getName() === 'vendor/inner-2') {
            posix_kill(getmypid(), SIGTERM);
        }
        $repo->addPackage(clone $package);

        return null;
    }

    public function update(InstalledRepositoryInterface $repo, PackageInterface $initial, PackageInterface $target): ?PromiseInterface
    {
        return null;
    }

    public function uninstall(InstalledRepositoryInterface $repo, PackageInterface $package): ?PromiseInterface
    {
        return null;
    }

    public function cleanup(string $type, PackageInterface $package, ?PackageInterface $prevPackage = null): ?PromiseInterface
    {
        return null;
    }

    public function getInstallPath(PackageInterface $package): ?string
    {
        return null;
    }
};

$manager->addInstaller($installer);
$manager->execute($outerRepo, [
    new InstallOperation(new Package('vendor/outer-1', '1.0.0.0', '1.0.0')),
    new InstallOperation(new Package('vendor/outer-2', '1.0.0.0', '1.0.0')),
], true, false);
PHP;

        file_put_contents($script, sprintf($code, var_export($autoload, true), var_export($outerFile, true), var_export($innerFile, true)));

        try {
            $process = $this->runSignaledPhpScript($script);
            $this->assertTerminatedBySignal($process, SIGTERM);
            self::assertFileExists($outerFile);
            self::assertSame(['vendor/outer-1'], array_column((new JsonFile($outerFile))->read()['packages'], 'name'));
            self::assertFileExists($innerFile);
            self::assertSame(['vendor/inner-1'], array_column((new JsonFile($innerFile))->read()['packages'], 'name'));
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    public function testExecuteSignalDuringRepoWriteDefersExitUntilWriteCompletes(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('pcntl/posix extensions and proc_open are required');
        }

        $dir = self::getUniqueTmpDirectory();
        $autoload = realpath(__DIR__.'/../../../../vendor/autoload.php');
        $file = $dir.'/vendor/composer/installed.json';
        $markerFile = $dir.'/write_finished.marker';
        $script = $dir.'/signal_during_write.php';

        $code = <<<'PHP'
<?php declare(strict_types=1);

require %s;

use Composer\Config;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\Installer\InstallationManager;
use Composer\Installer\MetapackageInstaller;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\Package;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;

$file = %s;
$markerFile = %s;
$io = new NullIO();
$http = new class($io, new Config(false)) extends HttpDownloader {
    public function countActiveJobs(?int $index = null): int
    {
        return 0;
    }
};

$jsonFile = new class($file, $markerFile) extends JsonFile {
    private $markerFile;

    public function __construct(string $path, string $markerFile)
    {
        parent::__construct($path);
        $this->markerFile = $markerFile;
    }

    public function write(array $hash, int $options = JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE): void
    {
        posix_kill(getmypid(), SIGTERM);
        parent::write($hash, $options);
        file_put_contents($this->markerFile, 'write-completed');
    }
};

$repo = new InstalledFilesystemRepository($jsonFile);
$manager = new InstallationManager(new Loop($http), $io);
$manager->addInstaller(new MetapackageInstaller($io));

$pkg = new Package('vendor/meta-1', '1.0.0.0', '1.0.0');
$pkg->setType('metapackage');
$manager->execute($repo, [new InstallOperation($pkg)], true, false);
echo "unexpected-return\n";
PHP;

        file_put_contents($script, sprintf($code, var_export($autoload, true), var_export($file, true), var_export($markerFile, true)));

        try {
            $process = $this->runSignaledPhpScript($script);
            $this->assertTerminatedBySignal($process, SIGTERM);
            self::assertFileExists($markerFile);
            self::assertSame('write-completed', file_get_contents($markerFile));
            self::assertStringNotContainsString('unexpected-return', $process->getOutput());
            self::assertFileExists($file);
            self::assertSame(['vendor/meta-1'], array_column((new JsonFile($file))->read()['packages'], 'name'));
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }

    private function createRealLoop(): Loop
    {
        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $httpDownloader->method('countActiveJobs')->willReturn(0);

        return new Loop($httpDownloader);
    }

    private function createMetaPackage(string $name): Package
    {
        $pkg = new Package($name, '1.0.0.0', '1.0.0');
        $pkg->setType('metapackage');

        return $pkg;
    }

    /**
     * @return InstallerInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createSimpleInstaller(string $supportedType)
    {
        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturnCallback(static function (string $type) use ($supportedType): bool {
            return $type === $supportedType;
        });
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('install')->willReturnCallback(static function ($repo, PackageInterface $pkg): PromiseInterface {
            $repo->addPackage(clone $pkg);

            return \React\Promise\resolve(null);
        });
        $installer->method('uninstall')->willReturnCallback(static function ($repo, PackageInterface $pkg): PromiseInterface {
            $repo->removePackage($pkg);

            return \React\Promise\resolve(null);
        });
        $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));

        return $installer;
    }

    /**
     * @param (callable(array<mixed>): void)|null $onWrite
     */
    private function createSpyJsonFile(string $path, ?callable $onWrite = null): JsonFile
    {
        return new class($path, $onWrite) extends JsonFile {
            /** @var (callable(array<mixed>): void)|null */
            private $onWrite;

            /**
             * @param (callable(array<mixed>): void)|null $onWrite
             */
            public function __construct(string $path, ?callable $onWrite)
            {
                parent::__construct($path);
                $this->onWrite = $onWrite;
            }

            /**
             * @param mixed[] $hash
             */
            public function write(array $hash, int $options = JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE): void
            {
                if ($this->onWrite !== null) {
                    $callback = $this->onWrite;
                    $callback($hash);
                }
                parent::write($hash, $options);
            }
        };
    }

    private function createEventDispatcher(): EventDispatcher
    {
        $composer = new Composer();
        $config = new Config(false);
        $composer->setConfig($config);
        $composer->setPackage(new RootPackage('__root__', '1.0.0.0', '1.0.0'));
        $rm = new RepositoryManager(new NullIO(), $config, new HttpDownloaderMock());
        $rm->setLocalRepository(new InstalledArrayRepository([]));
        $composer->setRepositoryManager($rm);
        $dispatcher = new EventDispatcher($composer, new NullIO());
        $composer->setAutoloadGenerator(new AutoloadGenerator($dispatcher));
        $composer->setInstallationManager(new InstallationManagerMock());

        return $dispatcher;
    }

    private function runSignaledPhpScript(string $script): Process
    {
        $process = new Process([PHP_BINARY, $script], null, null, null, 10.0);
        try {
            $process->run();
        } catch (ProcessSignaledException $e) {
            // expected when terminated by signal
        }

        return $process;
    }

    private function assertTerminatedBySignal(Process $process, int $expectedSignal): void
    {
        $signaled = $process->hasBeenSignaled();
        $termsig = $signaled ? $process->getTermSignal() : 0;
        $exitCode = (int) $process->getExitCode();

        self::assertTrue(
            ($signaled && $termsig === $expectedSignal) || $exitCode === 128 + $expectedSignal,
            'Expected signal '.$expectedSignal.' termination, got signaled='.var_export($signaled, true).' termsig='.$termsig.' exitCode='.$exitCode.' stdout='.$process->getOutput().' stderr='.$process->getErrorOutput()
        );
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
