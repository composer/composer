<?php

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

use Composer\Config;
use Composer\Downloader\SvnDownloader;
use Composer\Package\Package;
use Composer\Test\Mock\ProcessExecutorMock;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;

class SvnDownloaderTest extends TestCase
{
    /** @var string */
    private $workingDir;

    protected function setUp()
    {
        $this->workingDir = self::getUniqueTmpDirectory();
    }

    protected function tearDown()
    {
        if (is_dir($this->workingDir)) {
            $fs = new Filesystem;
            $fs->removeDirectory($this->workingDir);
        }
    }

    public function testInstallRejectsReferenceStartingWithDash()
    {
        $package = $this->createSvnPackage('1.0.0', '--config-dir=/tmp/foo');

        $process = new ProcessExecutorMock;
        $process->expects(array(), true);

        $this->setExpectedException('RuntimeException', 'Invalid source reference detected. Reference must not start with a -, given: --config-dir=/tmp/foo');

        $downloader = new SvnDownloader($this->getMockBuilder('Composer\IO\IOInterface')->getMock(), new Config(), $process, new Filesystem($process));
        $downloader->install($package, $this->workingDir.'/install');
    }

    public function testUpdateRejectsReferenceStartingWithDash()
    {
        $initial = $this->createSvnPackage('1.0.0', '/tags/1.0.0/@1');
        $target = $this->createSvnPackage('1.0.1', '--config-dir=/tmp/foo');

        $fs = new Filesystem();
        $fs->ensureDirectoryExists($this->workingDir.'/.svn');

        $process = new ProcessExecutorMock;
        $process->expects(array(), true);

        $this->setExpectedException('RuntimeException', 'Invalid source reference detected. Reference must not start with a -, given: --config-dir=/tmp/foo');

        $downloader = new SvnDownloader($this->getMockBuilder('Composer\IO\IOInterface')->getMock(), new Config(), $process, new Filesystem($process));
        $downloader->update($initial, $target, $this->workingDir);
    }

    /**
     * @param string $version
     * @param string $reference
     * @return Package
     */
    private function createSvnPackage($version, $reference)
    {
        $package = new Package('vendor/package', $version.'.0', $version);
        $package->setSourceType('svn');
        $package->setSourceUrl('https://example.com/svn/package');
        $package->setSourceReference($reference);

        return $package;
    }
}
