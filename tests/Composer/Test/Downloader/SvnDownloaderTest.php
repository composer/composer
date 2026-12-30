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

namespace Composer\Test\Downloader;

use Composer\Downloader\SvnDownloader;
use Composer\Package\Package;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;

final class SvnDownloaderTest extends TestCase
{
    public function testInstallRejectsReferenceStartingWithDash(): void
    {
        $package = $this->createSvnPackage('1.0.0', '--config-dir=/tmp/foo');

        $process = $this->getProcessExecutorMock();
        $process->expects([], true);

        self::expectException('RuntimeException');
        self::expectExceptionMessage('Invalid source reference detected. Reference must not start with a -, given: --config-dir=/tmp/foo');

        $downloader = new SvnDownloader($this->getIOMock(), $this->getConfig(), $process, new Filesystem($process));
        $downloader->install($package, self::getUniqueTmpDirectory());
    }

    public function testUpdateRejectsReferenceStartingWithDash(): void
    {
        $initial = $this->createSvnPackage('1.0.0', '/tags/1.0.0/@1');
        $target = $this->createSvnPackage('1.0.1', '--config-dir=/tmp/foo');

        $path = self::getUniqueTmpDirectory();
        $fs = new Filesystem();
        $fs->ensureDirectoryExists($path.'/.svn');

        $process = $this->getProcessExecutorMock();
        $process->expects([], true);

        self::expectException('RuntimeException');
        self::expectExceptionMessage('Invalid source reference detected. Reference must not start with a -, given: --config-dir=/tmp/foo');

        $downloader = new SvnDownloader($this->getIOMock(), $this->getConfig(), $process, new Filesystem($process));
        $downloader->update($initial, $target, $path);
    }

    private function createSvnPackage(string $version, string $reference): Package
    {
        $package = new Package('vendor/package', $version.'.0', $version);
        $package->setSourceType('svn');
        $package->setSourceUrl('https://example.com/svn/package');
        $package->setSourceReference($reference);

        return $package;
    }
}
