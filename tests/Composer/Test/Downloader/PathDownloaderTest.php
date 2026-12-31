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

use Composer\Downloader\PathDownloader;
use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use Composer\Util\ProcessExecutor;
use React\Promise\PromiseInterface;

class PathDownloaderTest extends TestCase
{
    /** @var string */
    private $workingDir;

    /** @var BufferIO */
    private $io;

    /** @var Loop */
    private $loop;

    /** @var PathDownloader */
    private $downloader;

    protected function setUp(): void
    {
        $this->workingDir = self::getUniqueTmpDirectory();
        mkdir($this->workingDir.'/packages/foo', 0777, true);
        file_put_contents($this->workingDir.'/packages/foo/Foo.php', '<?php');

        $config = $this->getConfig();
        $this->io = new BufferIO();
        $process = new ProcessExecutor($this->io);
        $httpDownloader = new HttpDownloader($this->io, $config);
        $this->loop = new Loop($httpDownloader, $process);
        $this->downloader = new PathDownloader($this->io, $config, $httpDownloader, null, null, new Filesystem($process), $process);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->removeDirectory($this->workingDir);
    }

    public function testInstallKeepsSourceWhenInstallPathOnlyDiffersInCasing(): void
    {
        $this->skipIfFilesystemIsCaseSensitive();

        $this->wait($this->downloader->install($this->getPathPackage($this->workingDir.'/Packages/foo'), $this->workingDir.'/packages/foo'));

        $this->assertSourceIsIntact();
        self::assertStringContainsString('Source already present', $this->io->getOutput());
    }

    public function testRemoveKeepsSourceWhenInstallPathOnlyDiffersInCasing(): void
    {
        $this->skipIfFilesystemIsCaseSensitive();

        $this->wait($this->downloader->remove($this->getPathPackage($this->workingDir.'/Packages/foo'), $this->workingDir.'/packages/foo'));

        $this->assertSourceIsIntact();
        self::assertStringContainsString('source is still present', $this->io->getOutput());
    }

    public function testUpdateKeepsSourceWhenInstallPathOnlyDiffersInCasing(): void
    {
        $this->skipIfFilesystemIsCaseSensitive();

        $package = $this->getPathPackage($this->workingDir.'/Packages/foo');
        $this->wait($this->downloader->update($package, $package, $this->workingDir.'/packages/foo'));

        $this->assertSourceIsIntact();
        self::assertStringContainsString('Source already present', $this->io->getOutput());
    }

    public function testRemoveKeepsSourceWhenDistUrlGoesThroughSymlinkedParent(): void
    {
        $this->symlinkOrSkip($this->workingDir.'/packages', $this->workingDir.'/linked');

        $this->wait($this->downloader->remove($this->getPathPackage($this->workingDir.'/linked/foo'), $this->workingDir.'/packages/foo'));

        $this->assertSourceIsIntact();
        self::assertStringContainsString('source is still present', $this->io->getOutput());
    }

    public function testRemoveDeletesSymlinkToSource(): void
    {
        mkdir($this->workingDir.'/vendor');
        $this->symlinkOrSkip($this->workingDir.'/packages/foo', $this->workingDir.'/vendor/foo');

        $this->wait($this->downloader->remove($this->getPathPackage($this->workingDir.'/packages/foo'), $this->workingDir.'/vendor/foo'));

        self::assertFalse(is_link($this->workingDir.'/vendor/foo'));
        $this->assertSourceIsIntact();
    }

    public function testRemoveDeletesMirroredCopy(): void
    {
        $package = $this->getPathPackage($this->workingDir.'/packages/foo');
        $package->setTransportOptions(['symlink' => false]);
        $this->wait($this->downloader->install($package, $this->workingDir.'/vendor/foo'));
        self::assertFileExists($this->workingDir.'/vendor/foo/Foo.php');

        $this->wait($this->downloader->remove($package, $this->workingDir.'/vendor/foo'));

        self::assertDirectoryDoesNotExist($this->workingDir.'/vendor/foo');
        $this->assertSourceIsIntact();
    }

    private function getPathPackage(string $url): Package
    {
        $package = new Package('acme/foo', '1.0.0.0', '1.0.0');
        $package->setDistType('path');
        $package->setDistUrl($url);

        return $package;
    }

    /**
     * @param PromiseInterface<mixed> $promise
     */
    private function wait(PromiseInterface $promise): void
    {
        $this->loop->wait([$promise]);
    }

    private function assertSourceIsIntact(): void
    {
        clearstatcache();
        self::assertFalse(is_link($this->workingDir.'/packages/foo'), 'The source directory was replaced by a symlink');
        self::assertFileExists($this->workingDir.'/packages/foo/Foo.php', 'The source directory was deleted');
    }

    private function skipIfFilesystemIsCaseSensitive(): void
    {
        if (!is_dir($this->workingDir.'/PACKAGES')) {
            $this->markTestSkipped('Requires a case-insensitive filesystem');
        }
    }

    private function symlinkOrSkip(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            $this->markTestSkipped('Symbolic links for directories not supported on this platform');
        }
    }
}
