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

use Composer\Installer\InstallationManager;
use Composer\Installer\NoopInstaller;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\Operation\MarkAliasInstalledOperation;
use Composer\DependencyResolver\Operation\UpdateOperation;
use Composer\DependencyResolver\Operation\UninstallOperation;
use Composer\EventDispatcher\EventDispatcher;
use Composer\Installer\PackageEvents;
use Composer\Test\TestCase;
use React\Promise\Promise;

final class InstallationManagerTest extends TestCase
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
            ->willReturnCallback(static function ($arg): bool {
                return $arg === 'vendor';
            });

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
            ->willReturnCallback(static function ($arg): bool {
                return $arg === 'vendor';
            });

        $installer2 = $this->createInstallerMock();

        $installer2
            ->expects($this->exactly(1))
            ->method('supports')
            ->willReturnCallback(static function ($arg): bool {
                return $arg === 'vendor';
            });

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
            ->willReturn('library');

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
            ->willReturn('library');

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->willReturn(true);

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
            ->willReturn('library');
        $target
            ->expects($this->once())
            ->method('getType')
            ->willReturn('library');

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->willReturn(true);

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
            ->willReturn('library');

        $target = $this->createPackageMock();
        $target
            ->expects($this->once())
            ->method('getType')
            ->willReturn('bundles');

        $bundleInstaller
            ->expects($this->exactly(2))
            ->method('supports')
            ->willReturnCallback(static function ($arg): bool {
                return $arg === 'bundles';
            });

        $libInstaller
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->willReturn(true);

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
            ->willReturn('library');

        $installer
            ->expects($this->once())
            ->method('uninstall')
            ->with($this->repository, $package);

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->willReturn(true);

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
            ->willReturn('library');

        $installer
            ->expects($this->once())
            ->method('supports')
            ->with('library')
            ->willReturn(true);

        $installer
            ->expects($this->once())
            ->method('ensureBinariesPresence')
            ->with($package);

        $manager->ensureBinariesPresence($package);
    }

    public function testExecuteWritesRepoOncePerBatchAndBeforePostPackageEvents(): void
    {
        $events = [];

        $eventDispatcher = $this->getMockBuilder(EventDispatcher::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['dispatchPackageEvent'])
            ->getMock();
        $eventDispatcher->expects($this->any())
            ->method('dispatchPackageEvent')
            ->willReturnCallback(static function (string $eventName) use (&$events): int {
                $events[] = $eventName;

                return 0;
            });

        $this->repository->expects($this->exactly(2))
            ->method('write')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'repo:write';
            });

        $manager = new InstallationManager($this->loop, $this->io, $eventDispatcher);
        $manager->addInstaller(new NoopInstaller());

        $pkg1 = $this->createPackageMock();
        $pkg1->method('getType')->willReturn('library');
        $pkg2 = $this->createPackageMock();
        $pkg2->method('getType')->willReturn('library');
        $pkg3 = $this->createPackageMock();
        $pkg3->method('getType')->willReturn('library');

        $manager->execute($this->repository, [
            new InstallOperation($pkg1),
            new InstallOperation($pkg2),
            new InstallOperation($pkg3),
        ]);

        self::assertSame([
            PackageEvents::PRE_PACKAGE_INSTALL,
            PackageEvents::PRE_PACKAGE_INSTALL,
            PackageEvents::PRE_PACKAGE_INSTALL,
            'repo:write',
            PackageEvents::POST_PACKAGE_INSTALL,
            PackageEvents::POST_PACKAGE_INSTALL,
            PackageEvents::POST_PACKAGE_INSTALL,
            'repo:write',
        ], $events);
    }

    public function testExecuteWritesRepoBetweenPluginBatches(): void
    {
        $events = [];

        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturn(true);
        $installer->method('install')->willReturnCallback(static function ($repo, $package) use (&$events) {
            $events[] = 'install:' . $package->getType();

            return \React\Promise\resolve(null);
        });
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));

        $this->repository->expects($this->exactly(4))
            ->method('write')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'repo:write';
            });

        $manager = new InstallationManager($this->loop, $this->io);
        $manager->addInstaller($installer);

        $lib1 = $this->createPackageMock();
        $lib1->method('getType')->willReturn('library');
        $lib2 = $this->createPackageMock();
        $lib2->method('getType')->willReturn('library');
        $plugin = $this->createPackageMock();
        $plugin->method('getType')->willReturn('composer-plugin');
        $plugin->method('getExtra')->willReturn([]);
        $lib3 = $this->createPackageMock();
        $lib3->method('getType')->willReturn('library');

        $manager->execute($this->repository, [
            new InstallOperation($lib1),
            new InstallOperation($lib2),
            new InstallOperation($plugin),
            new InstallOperation($lib3),
        ]);

        self::assertSame([
            'install:library',
            'install:library',
            'repo:write',
            'install:composer-plugin',
            'repo:write',
            'install:library',
            'repo:write',
            'repo:write',
        ], $events);
    }

    public function testExecuteWritesRepoOnPartialBatchFailure(): void
    {
        /** @var list<array{resolve: callable(mixed): void, reject: callable(\Throwable): void}> $resolvers */
        $resolvers = [];
        $waitCall = 0;
        $loop = $this->getMockBuilder('Composer\Util\Loop')->disableOriginalConstructor()->getMock();
        $loop->expects($this->exactly(2))
            ->method('wait')
            ->willReturnCallback(static function (array $promises) use (&$resolvers, &$waitCall): void {
                $waitCall++;
                if ($waitCall > 1) {
                    return;
                }
                $uncaught = null;
                \React\Promise\all($promises)->then(
                    static function (): void {
                    },
                    static function (\Throwable $e) use (&$uncaught): void {
                        $uncaught = $e;
                    }
                );
                // First package succeeds, second package fails
                $resolvers[0]['resolve'](null);
                $resolvers[1]['reject'](new \RuntimeException('install failed'));
                if ($uncaught !== null) {
                    throw $uncaught;
                }
            });

        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturn(true);
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));
        $installer->method('install')->willReturnCallback(static function () use (&$resolvers) {
            return new Promise(static function ($resolve, $reject) use (&$resolvers): void {
                $resolvers[] = ['resolve' => $resolve, 'reject' => $reject];
            });
        });

        $this->repository->expects($this->once())->method('write');

        $manager = new InstallationManager($loop, $this->io);
        $manager->addInstaller($installer);

        $pkg1 = $this->createPackageMock();
        $pkg1->method('getType')->willReturn('library');
        $pkg1->method('getPrettyName')->willReturn('foo/ok');
        $pkg2 = $this->createPackageMock();
        $pkg2->method('getType')->willReturn('library');
        $pkg2->method('getPrettyName')->willReturn('foo/fail');

        self::expectException(\RuntimeException::class);
        self::expectExceptionMessage('install failed');

        $manager->execute($this->repository, [
            new InstallOperation($pkg1),
            new InstallOperation($pkg2),
        ]);
    }

    public function testExecuteDoesNotMaskOriginalExceptionWhenWriteFailsOnPartialBatchFailure(): void
    {
        /** @var list<array{resolve: callable(mixed): void, reject: callable(\Throwable): void}> $resolvers */
        $resolvers = [];
        $waitCall = 0;
        $loop = $this->getMockBuilder('Composer\Util\Loop')->disableOriginalConstructor()->getMock();
        $loop->expects($this->exactly(2))
            ->method('wait')
            ->willReturnCallback(static function (array $promises) use (&$resolvers, &$waitCall): void {
                $waitCall++;
                if ($waitCall > 1) {
                    return;
                }
                $uncaught = null;
                \React\Promise\all($promises)->then(
                    static function (): void {
                    },
                    static function (\Throwable $e) use (&$uncaught): void {
                        $uncaught = $e;
                    }
                );
                $resolvers[0]['resolve'](null);
                $resolvers[1]['reject'](new \RuntimeException('original install error'));
                if ($uncaught !== null) {
                    throw $uncaught;
                }
            });

        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturn(true);
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));
        $installer->method('install')->willReturnCallback(static function () use (&$resolvers) {
            return new Promise(static function ($resolve, $reject) use (&$resolvers): void {
                $resolvers[] = ['resolve' => $resolve, 'reject' => $reject];
            });
        });

        $this->repository->expects($this->once())
            ->method('write')
            ->willThrowException(new \RuntimeException('write failed'));

        $manager = new InstallationManager($loop, $this->io);
        $manager->addInstaller($installer);

        $pkg1 = $this->createPackageMock();
        $pkg1->method('getType')->willReturn('library');
        $pkg1->method('getPrettyName')->willReturn('foo/ok');
        $pkg2 = $this->createPackageMock();
        $pkg2->method('getType')->willReturn('library');
        $pkg2->method('getPrettyName')->willReturn('foo/fail');

        self::expectException(\RuntimeException::class);
        self::expectExceptionMessage('original install error');

        $manager->execute($this->repository, [
            new InstallOperation($pkg1),
            new InstallOperation($pkg2),
        ]);
    }

    public function testExecuteDoesNotWriteRepoWhenAllOperationsFail(): void
    {
        $waitCall = 0;
        $loop = $this->getMockBuilder('Composer\Util\Loop')->disableOriginalConstructor()->getMock();
        $loop->expects($this->exactly(2))
            ->method('wait')
            ->willReturnCallback(static function (array $promises) use (&$waitCall): void {
                $waitCall++;
                if ($waitCall > 1) {
                    return;
                }
                $uncaught = null;
                \React\Promise\all($promises)->then(
                    static function (): void {
                    },
                    static function (\Throwable $e) use (&$uncaught): void {
                        $uncaught = $e;
                    }
                );
                if ($uncaught !== null) {
                    throw $uncaught;
                }
            });

        $installer = $this->createInstallerMock();
        $installer->method('supports')->willReturn(true);
        $installer->method('prepare')->willReturn(\React\Promise\resolve(null));
        $installer->method('cleanup')->willReturn(\React\Promise\resolve(null));
        $installer->method('install')->willReturn(\React\Promise\reject(new \RuntimeException('first failed')));

        $this->repository->expects($this->never())->method('write');

        $manager = new InstallationManager($loop, $this->io);
        $manager->addInstaller($installer);

        $pkg1 = $this->createPackageMock();
        $pkg1->method('getType')->willReturn('library');
        $pkg1->method('getPrettyName')->willReturn('foo/fail');

        self::expectException(\RuntimeException::class);
        self::expectExceptionMessage('first failed');

        $manager->execute($this->repository, [
            new InstallOperation($pkg1),
        ]);
    }

    public function testExecuteMarksRepoDirtyForAliasOperations(): void
    {
        $this->repository->expects($this->exactly(2))->method('write');
        $this->repository->expects($this->once())->method('hasPackage')->willReturn(false);
        $this->repository->expects($this->once())->method('addPackage');

        $manager = new InstallationManager($this->loop, $this->io);

        $aliasPkg = $this->getMockBuilder('Composer\Package\AliasPackage')
            ->disableOriginalConstructor()
            ->getMock();

        $manager->execute($this->repository, [
            new MarkAliasInstalledOperation($aliasPkg),
        ]);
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
