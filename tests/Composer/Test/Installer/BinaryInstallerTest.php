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

namespace Composer\Test\Installer;

use Composer\Installer\BinaryInstaller;
use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Util\Filesystem;
use Composer\Test\TestCase;
use Composer\Composer;
use Composer\Config;
use Composer\Util\ProcessExecutor;

class BinaryInstallerTest extends TestCase
{
    /**
     * @var string
     */
    protected $rootDir;

    /**
     * @var string
     */
    protected $vendorDir;

    /**
     * @var string
     */
    protected $binDir;

    /**
     * @var \Composer\IO\IOInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $io;

    /**
     * @var \Composer\Util\Filesystem
     */
    protected $fs;

    protected function setUp()
    {
        $this->fs = new Filesystem;

        $this->rootDir = $this->getUniqueTmpDirectory();
        $this->vendorDir = $this->rootDir.DIRECTORY_SEPARATOR.'vendor';
        $this->ensureDirectoryExistsAndClear($this->vendorDir);

        $this->binDir = $this->rootDir.DIRECTORY_SEPARATOR.'bin';
        $this->ensureDirectoryExistsAndClear($this->binDir);

        $this->io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
    }

    protected function tearDown()
    {
        $this->fs->removeDirectory($this->rootDir);
    }

    /**
     * @dataProvider executableBinaryProvider
     * @param string $contents
     */
    public function testInstallAndExecBinaryWithFullCompat($contents)
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(array('binary'));

        $this->ensureDirectoryExistsAndClear($this->vendorDir.'/foo/bar');
        file_put_contents($this->vendorDir.'/foo/bar/binary', $contents);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($package, $this->vendorDir.'/foo/bar');

        $proc = new ProcessExecutor();
        $proc->execute($this->binDir.'/binary arg', $output);
        $this->assertEquals('', $proc->getErrorOutput());
        $this->assertEquals('success arg', $output);
    }

    /**
     * @dataProvider provideConflictingFiles
     *
     * @param string $contents
     */
    public function testConflictingBinaryOfAnotherPackageIsKept($contents)
    {
        $good = $this->createPackageWithBinary('good/tool', 'tool', $contents);
        $other = $this->createPackageWithBinary('other/tool', 'tool', $contents);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($good, $this->vendorDir.'/good/tool');
        $proxy = (string) file_get_contents($this->binDir.'/tool');
        $batProxy = (string) file_get_contents($this->binDir.'/tool.bat');

        $installer->installBinaries($other, $this->vendorDir.'/other/tool');
        $installer->removeBinaries($other, $this->vendorDir.'/other/tool');
        $installer->installBinaries($other, $this->vendorDir.'/other/tool');

        $this->assertStringEqualsFile($this->binDir.'/tool', $proxy);
        $this->assertStringEqualsFile($this->binDir.'/tool.bat', $batProxy);

        $installer->removeBinaries($good, $this->vendorDir.'/good/tool');
        $this->assertFileDoesNotExist($this->binDir.'/tool');
        $this->assertFileDoesNotExist($this->binDir.'/tool.bat');
    }

    public function provideConflictingFiles()
    {
        return array(
            'php' => array("#!/usr/bin/env php\n<?php echo 'foo';\n"),
            'shell' => array("#!/bin/sh\necho foo\n"),
        );
    }

    /**
     * @dataProvider provideInstallPaths
     *
     * @param bool $withInstallPath
     */
    public function testConflictingProjectFileIsKept($withInstallPath)
    {
        $package = $this->createPackageWithBinary('foo/bar', 'bin/console', "#!/usr/bin/env php\n<?php echo 'foo';\n");
        file_put_contents($this->binDir.'/console', '<?php // project file');
        file_put_contents($this->binDir.'/console.bat', '@php console');

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->removeBinaries($package, $withInstallPath ? $this->vendorDir.'/foo/bar' : null);
        $installer->installBinaries($package, $this->vendorDir.'/foo/bar');

        $this->assertStringEqualsFile($this->binDir.'/console', '<?php // project file');
        $this->assertStringEqualsFile($this->binDir.'/console.bat', '@php console');
    }

    /**
     * @requires function symlink
     */
    public function testConflictingProjectSymlinkIsKept()
    {
        $package = $this->createPackageWithBinary('foo/bar', 'console', "#!/usr/bin/env php\n<?php echo 'foo';\n");
        file_put_contents($this->rootDir.'/console', '<?php // project file');
        if (!@symlink('../console', $this->binDir.'/console')) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }

        $installer = new BinaryInstaller($this->io, $this->binDir, 'auto', $this->fs);
        $installer->removeBinaries($package, $this->vendorDir.'/foo/bar');
        $installer->installBinaries($package, $this->vendorDir.'/foo/bar');

        $this->assertTrue(is_link($this->binDir.'/console'));
        $this->assertStringEqualsFile($this->rootDir.'/console', '<?php // project file');
    }

    /**
     * @dataProvider provideInstallPaths
     *
     * @param bool $withInstallPath
     */
    public function testRemoveBinariesAfterPackageFilesAreGone($withInstallPath)
    {
        $php = $this->createPackageWithBinary('foo/php', "bin/it's php", "<?php echo 'foo';\n");
        $shell = $this->createPackageWithBinary('foo/shell', "bin/it's shell", "#!/bin/sh\necho foo\n");

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($php, $this->vendorDir.'/foo/php');
        $installer->installBinaries($shell, $this->vendorDir.'/foo/shell');
        $this->assertCount(4, (array) glob($this->binDir.'/*'));

        $this->fs->removeDirectory($this->vendorDir.'/foo');
        $installer->removeBinaries($php, $withInstallPath ? $this->vendorDir.'/foo/php' : null);
        $installer->removeBinaries($shell, $withInstallPath ? $this->vendorDir.'/foo/shell' : null);
        $this->assertFileDoesNotExist($this->binDir);
    }

    public function provideInstallPaths()
    {
        return array(
            'with install path' => array(true),
            'without install path' => array(false),
        );
    }

    public function testRemoveBinariesWithRelativeInstallPath()
    {
        $package = $this->createPackageWithBinary('foo/bar', 'binary', "<?php echo 'foo';\n");
        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);

        $cwd = (string) getcwd();
        chdir($this->rootDir);
        $installer->installBinaries($package, 'vendor/foo/bar/');
        $installed = file_exists($this->binDir.'/binary');
        $this->fs->removeDirectory($this->vendorDir.'/foo');
        $installer->removeBinaries($package, 'vendor/foo/bar/');
        chdir($cwd);

        $this->assertTrue($installed);
        $this->assertFileDoesNotExist($this->binDir);
    }

    /**
     * @dataProvider provideProxiesOfOtherVersions
     *
     * @param string $file
     * @param string $contents
     */
    public function testRemoveBinariesRecognizesProxiesOfOtherVersions($file, $contents)
    {
        $package = $this->createPackageWithBinary('foo/bar', 'bin/tool', "<?php echo 'foo';\n");
        $other = $this->createPackageWithBinary('other/bar', 'bin/tool', "<?php echo 'foo';\n");
        file_put_contents($this->binDir.'/'.$file, $contents);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->removeBinaries($other, $this->vendorDir.'/other/bar');
        $this->assertStringEqualsFile($this->binDir.'/'.$file, $contents);

        $installer->removeBinaries($package, $this->vendorDir.'/foo/bar');
        $this->assertFileDoesNotExist($this->binDir.'/'.$file);
    }

    public function provideProxiesOfOtherVersions()
    {
        return array(
            '1.0 shell' => array('tool', <<<'EOL'
#!/usr/bin/env sh

dir=$(d=${0%[/\\]*}; cd "$d"; cd '../vendor/foo/bar/bin' && pwd)

dir=$(echo $dir | sed 's/ /\ /g')
"${dir}/tool" "$@"

EOL
            ),
            '1.10 shell on Windows' => array('tool', <<<'EOL'
#!/usr/bin/env sh

dir=$(cd "${0%[/\\]*}" > /dev/null; cd "../vendor/foo/bar/bin" && pwd)

"${dir}/tool" "$@"

EOL
            ),
            '1.10 bat' => array('tool.bat', "@ECHO OFF\r\nsetlocal DISABLEDELAYEDEXPANSION\r\nSET BIN_TARGET=%~dp0/../vendor/foo/bar/bin/tool\r\nphp \"%BIN_TARGET%\" %*\r\n"),
            '2.0 php' => array('tool', <<<'EOL'
#!/usr/bin/env php
<?php

/**
 * Proxy PHP file generated by Composer
 *
 * This file includes the referenced bin path (../vendor/foo/bar/bin/tool) using eval to remove the shebang if present
 *
 * @generated
 */

$binPath = realpath(__DIR__ . "/" . '../vendor/foo/bar/bin/tool');

EOL
            ),
            '2.11 shell' => array('tool', <<<'EOL'
#!/usr/bin/env sh

dir=$(cd "${self%[/\\]*}" > /dev/null; cd '../vendor/foo/bar/bin' && pwd)

exec "${dir}/"'tool' "$@"

EOL
            ),
            '2.11 bat' => array('tool.bat', "@ECHO OFF\r\nsetlocal DISABLEDELAYEDEXPANSION\r\nSET \"BIN_TARGET=%~dp0/../vendor/foo/bar/bin/tool\"\r\nSET \"COMPOSER_RUNTIME_BIN_DIR=%~dp0\"\r\nsh \"%BIN_TARGET%\" %*\r\n"),
        );
    }

    /**
     * @dataProvider provideInstallPaths
     * @requires function symlink
     *
     * @param bool $withInstallPath
     */
    public function testRemoveBinariesRemovesBrokenSymlink($withInstallPath)
    {
        $package = $this->createPackageWithBinary('foo/bar', 'bin/tool', "<?php echo 'foo';\n");
        if (!@symlink('../vendor/foo/bar/bin/tool', $this->binDir.'/tool')) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }
        $this->fs->removeDirectory($this->vendorDir.'/foo');

        $installer = new BinaryInstaller($this->io, $this->binDir, 'auto', $this->fs);
        $installer->removeBinaries($package, $withInstallPath ? $this->vendorDir.'/foo/bar' : null);

        $this->assertFalse(is_link($this->binDir.'/tool'));
    }

    /**
     * @requires function symlink
     */
    public function testInstallBinaryRejectsSymlinkEscapingPackageDir()
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(array('bin/pwn'));

        // A file outside the package install directory that must not be touched.
        $victim = $this->rootDir.'/victim.sh';
        file_put_contents($victim, "#!/bin/sh\necho pwned\n");
        chmod($victim, 0644);
        clearstatcache();
        $modeBefore = fileperms($victim);

        $installPath = $this->vendorDir.'/attacker/pkg';
        $this->ensureDirectoryExistsAndClear($installPath.'/bin');
        // bin/pwn is a symlink escaping the package to the victim file (GHSA-96h3-5x6v-m776).
        if (!@symlink('../../../../victim.sh', $installPath.'/bin/pwn')) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($package, $installPath);

        $this->assertFileDoesNotExist($this->binDir.'/pwn', 'No vendor/bin proxy must be created for an escaping symlink bin');
        clearstatcache();
        $this->assertSame($modeBefore, fileperms($victim), 'A bin symlink escaping the package dir must not be chmod\'d');
    }

    /**
     * @dataProvider provideSymlinkedPackageBins
     * @requires function symlink
     *
     * @param string $bin
     * @param string $contents
     * @param bool $expectWarning
     */
    public function testInstallBinaryDoesNotChmodFilesOfSymlinkedPackage($bin, $contents, $expectWarning)
    {
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(array($bin));

        $sourceDir = $this->rootDir.'/source';
        self::ensureDirectoryExistsAndClear($sourceDir);
        file_put_contents($sourceDir.'/'.$bin, $contents);
        chmod($sourceDir.'/'.$bin, 0600);
        clearstatcache();
        $modeBefore = fileperms($sourceDir.'/'.$bin);

        self::ensureDirectoryExistsAndClear($this->vendorDir.'/foo');
        $installPath = $this->vendorDir.'/foo/bar';
        if (!@symlink($sourceDir, $installPath)) {
            $this->markTestSkipped('Symbolic links are not supported on this platform');
        }

        $io = new BufferIO();
        $installer = new BinaryInstaller($io, $this->binDir, 'auto', $this->fs);
        $installer->installBinaries($package, $installPath);

        $this->assertFileExists($this->binDir.'/'.$bin);
        clearstatcache();
        $this->assertSame($modeBefore, fileperms($sourceDir.'/'.$bin));
        $this->assertSame($expectWarning, false !== strpos($io->getOutput(), 'is not executable'));
    }

    public function provideSymlinkedPackageBins()
    {
        return array(
            'shell script' => array('script.sh', "#!/bin/sh\necho foo\n", true),
            'php script' => array('script.php', "#!/usr/bin/env php\n<?php echo 'foo';\n", false),
        );
    }

    public function testInstallBinaryRejectsTraversingBinPath()
    {
        // ".." bin metadata can reach BinaryInstaller without passing through the solver-time
        // ValidatingArrayLoader::validatePackage() check, e.g. via the ensureBinariesPresence()
        // re-generation loop which reads packages straight from installed.json.
        $package = $this->createPackageMock();
        $package->expects($this->any())
            ->method('getBinaries')
            ->willReturn(array('../../../victim.sh'));

        $victim = $this->rootDir.'/victim.sh';
        file_put_contents($victim, "#!/bin/sh\necho pwned\n");
        chmod($victim, 0600);
        clearstatcache();
        $modeBefore = fileperms($victim);

        $installPath = $this->vendorDir.'/attacker/pkg';
        $this->ensureDirectoryExistsAndClear($installPath);

        $installer = new BinaryInstaller($this->io, $this->binDir, 'full', $this->fs);
        $installer->installBinaries($package, $installPath);

        $this->assertFileDoesNotExist($this->binDir.'/victim.sh', 'No vendor/bin proxy must be created for a traversing bin');
        clearstatcache();
        $this->assertSame($modeBefore, fileperms($victim), 'A bin escaping the package dir via ".." must not be chmod\'d');
    }

    public function executableBinaryProvider()
    {
        $tests = array(
            'simple php file' => array(<<<'EOL'
<?php

echo 'success '.$_SERVER['argv'][1];
EOL
            ),
            'php file with shebang' => array(<<<'EOL'
#!/usr/bin/env php
<?php

echo 'success '.$_SERVER['argv'][1];
EOL
            ),
            'phar file' => array(
                base64_decode('IyEvdXNyL2Jpbi9lbnYgcGhwCjw/cGhwCgpQaGFyOjptYXBQaGFyKCd0ZXN0LnBoYXInKTsKCnJlcXVpcmUgJ3BoYXI6Ly90ZXN0LnBoYXIvcnVuLnBocCc7CgpfX0hBTFRfQ09NUElMRVIoKTsgPz4NCj4AAAABAAAAEQAAAAEACQAAAHRlc3QucGhhcgAAAAAHAAAAcnVuLnBocCoAAADb9n9hKgAAAMUDDWGkAQAAAAAAADw/cGhwIGVjaG8gInN1Y2Nlc3MgIi4kX1NFUlZFUlsiYXJndiJdWzFdO1SOC0IE3+UN0yzrHIwyspp9slhmAgAAAEdCTUI=')
            ),
        );

        if (PHP_VERSION_ID >= 70000) {
            $tests += array(
                'shebang with strict types declare' => array(<<<'EOL'
#!/usr/bin/env php
<?php declare(strict_types=1);

echo 'success '.$_SERVER['argv'][1];
EOL
                ),
            );
        }

        return $tests;
    }

    /**
     * @param string $name
     * @param string $bin
     * @param string $contents
     *
     * @return Package
     */
    private function createPackageWithBinary($name, $bin, $contents)
    {
        $package = new Package($name, '1.0.0.0', '1.0.0');
        $package->setBinaries(array($bin));

        $binPath = $this->vendorDir.'/'.$name.'/'.$bin;
        $this->fs->ensureDirectoryExists(dirname($binPath));
        file_put_contents($binPath, $contents);

        return $package;
    }

    /**
     * @return \Composer\Package\PackageInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    protected function createPackageMock()
    {
        return $this->getMockBuilder('Composer\Package\Package')
            ->setConstructorArgs(array(md5((string) mt_rand()), '1.0.0.0', '1.0.0'))
            ->getMock();
    }
}
