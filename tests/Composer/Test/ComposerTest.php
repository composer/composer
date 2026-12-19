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

namespace Composer\Test;

use Composer\Composer;

class ComposerTest extends TestCase
{
    public function testSetGetPackage(): void
    {
        $composer = new Composer();
        $package = $this->createMock('Composer\Package\RootPackageInterface');
        $composer->setPackage($package);

        self::assertSame($package, $composer->getPackage());
    }

    public function testSetGetLocker(): void
    {
        $composer = new Composer();
        $locker = $this->createMock('Composer\Package\Locker');
        $composer->setLocker($locker);

        self::assertSame($locker, $composer->getLocker());
    }

    public function testSetGetRepositoryManager(): void
    {
        $composer = new Composer();
        $manager = $this->createMock('Composer\Repository\RepositoryManager');
        $composer->setRepositoryManager($manager);

        self::assertSame($manager, $composer->getRepositoryManager());
    }

    public function testSetGetDownloadManager(): void
    {
        $composer = new Composer();
        $io = $this->createMock('Composer\IO\IOInterface');
        $manager = $this->getMockBuilder('Composer\Downloader\DownloadManager')->setConstructorArgs([$io])->getMock();
        $composer->setDownloadManager($manager);

        self::assertSame($manager, $composer->getDownloadManager());
    }

    public function testSetGetInstallationManager(): void
    {
        $composer = new Composer();
        $manager = $this->createMock('Composer\Installer\InstallationManager');
        $composer->setInstallationManager($manager);

        self::assertSame($manager, $composer->getInstallationManager());
    }
}
