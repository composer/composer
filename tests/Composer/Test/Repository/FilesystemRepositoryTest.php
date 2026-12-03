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

namespace Composer\Test\Repository;

use Composer\Autoload\ClassLoader;
use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Package\RootPackageInterface;
use Composer\Package\RootAliasPackage;
use Composer\Repository\ComposerRepository;
use Composer\Repository\FilesystemRepository;
use Composer\Repository\RepositoryManager;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;
use Composer\Json\JsonFile;
use Composer\Util\Filesystem;

class FilesystemRepositoryTest extends TestCase
{
    public function testRepositoryRead()
    {
        $json = $this->createJsonFileMock();

        $repository = new FilesystemRepository($json);

        $json
            ->expects($this->once())
            ->method('read')
            ->will($this->returnValue(array(
                array('name' => 'package1', 'version' => '1.0.0-beta', 'type' => 'vendor'),
            )));
        $json
            ->expects($this->once())
            ->method('exists')
            ->will($this->returnValue(true));

        $packages = $repository->getPackages();

        $this->assertCount(1, $packages);
        $this->assertSame('package1', $packages[0]->getName());
        $this->assertSame('1.0.0.0-beta', $packages[0]->getVersion());
        $this->assertSame('vendor', $packages[0]->getType());
    }

    public function testCorruptedRepositoryFile()
    {
        $this->setExpectedException('Composer\Repository\InvalidRepositoryException');
        $json = $this->createJsonFileMock();

        $repository = new FilesystemRepository($json);

        $json
            ->expects($this->once())
            ->method('read')
            ->will($this->returnValue('foo'));
        $json
            ->expects($this->once())
            ->method('exists')
            ->will($this->returnValue(true));

        $repository->getPackages();
    }

    public function testUnexistentRepositoryFile()
    {
        $json = $this->createJsonFileMock();

        $repository = new FilesystemRepository($json);

        $json
            ->expects($this->once())
            ->method('exists')
            ->will($this->returnValue(false));

        $this->assertEquals(array(), $repository->getPackages());
    }

    public function testRepositoryWrite()
    {
        $json = $this->createJsonFileMock();

        $repoDir = realpath(sys_get_temp_dir()).'/repo_write_test/';
        $fs = new Filesystem();
        $fs->removeDirectory($repoDir);

        $repository = new FilesystemRepository($json);
        $im = $this->getMockBuilder('Composer\Installer\InstallationManager')
            ->disableOriginalConstructor()
            ->getMock();
        $im->expects($this->exactly(2))
            ->method('getInstallPath')
            ->will($this->returnValue($repoDir.'/vendor/woop/woop'));

        $json
            ->expects($this->once())
            ->method('read')
            ->will($this->returnValue(array()));
        $json
            ->expects($this->once())
            ->method('getPath')
            ->will($this->returnValue($repoDir.'/vendor/composer/installed.json'));
        $json
            ->expects($this->once())
            ->method('exists')
            ->will($this->returnValue(true));
        $json
            ->expects($this->once())
            ->method('write')
            ->with(array(
                'packages' => array(
                    array('name' => 'mypkg', 'type' => 'library', 'version' => '0.1.10', 'version_normalized' => '0.1.10.0', 'install-path' => '../woop/woop'),
                    array('name' => 'mypkg2', 'type' => 'library', 'version' => '1.2.3', 'version_normalized' => '1.2.3.0', 'install-path' => '../woop/woop'),
                ),
                'dev' => true,
                'dev-package-names' => array('mypkg2'),
            ));

        $repository->setDevPackageNames(array('mypkg2'));
        $repository->addPackage($this->getPackage('mypkg2', '1.2.3'));
        $repository->addPackage($this->getPackage('mypkg', '0.1.10'));
        $repository->write(true, $im);
    }

    public function testRepositoryWriteRemovesRestorableHttpHeaders()
    {
        $dir = $this->getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        $io = new NullIO;
        $config = FactoryMock::createConfig();
        $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
        $rm = new RepositoryManager($io, $config, $httpDownloader);
        $options = array('http' => array('header' => array('API-TOKEN: secret')));
        $rm->addRepository(new ComposerRepository(array('url' => 'https://example.org', 'options' => $options), $io, $config, $httpDownloader));

        $im = $this->getMockBuilder('Composer\Installer\InstallationManager')->disableOriginalConstructor()->getMock();
        $im->expects($this->any())->method('getInstallPath')->will($this->returnValue($dir.'/vendor/a/a'));

        $package = new Package('a/a', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('https://example.org/dists/a.zip');
        $package->setTransportOptions($options);

        $repository = new FilesystemRepository(new JsonFile($file));
        $repository->setRepositoryManager($rm);
        $repository->addPackage($package);
        $repository->write(true, $im);

        $json = new JsonFile($file);
        $data = $json->read();
        $this->assertArrayNotHasKey('transport-options', $data['packages'][0]);

        // e.g. composer reinstall downloads from the installed packages again so they need their headers
        $repository = new FilesystemRepository(new JsonFile($file));
        $repository->setRepositoryManager($rm);
        $packages = $repository->getPackages();
        $this->assertSame($options, $packages[0]->getTransportOptions());

        $fs = new Filesystem();
        $fs->removeDirectory($dir);
    }

    public function testRepositoryWritesInstalledPhp()
    {
        $dir = $this->getUniqueTmpDirectory();
        chdir($dir);

        $json = new JsonFile($dir.'/installed.json');

        $rootPackage = $this->getPackage('__root__', 'dev-master', 'Composer\Package\RootPackage');
        $rootPackage->setSourceReference('sourceref-by-default');
        $rootPackage->setDistReference('distref');
        $this->configureLinks($rootPackage, array('provide' => array('foo/impl' => '2.0')));
        /** @var RootAliasPackage $rootPackage */
        $rootPackage = $this->getAliasPackage($rootPackage, '1.10.x-dev');

        $repository = new FilesystemRepository($json, true, $rootPackage);
        $repository->setDevPackageNames(array('c/c'));
        $pkg = $this->getPackage('a/provider', '1.1');
        $this->configureLinks($pkg, array('provide' => array('foo/impl' => '^1.1', 'foo/impl2' => '2.0')));
        $pkg->setDistReference('distref-as-no-source');
        $repository->addPackage($pkg);

        $pkg = $this->getPackage('a/provider2', '1.2');
        $this->configureLinks($pkg, array('provide' => array('foo/impl' => 'self.version', 'foo/impl2' => '2.0')));
        $pkg->setSourceReference('sourceref');
        $pkg->setDistReference('distref-as-installed-from-dist');
        $pkg->setInstallationSource('dist');
        $repository->addPackage($pkg);

        $repository->addPackage($this->getAliasPackage($pkg, '1.4'));

        $pkg = $this->getPackage('b/replacer', '2.2');
        $this->configureLinks($pkg, array('replace' => array('foo/impl2' => 'self.version', 'foo/replaced' => '^3.0')));
        $repository->addPackage($pkg);

        $pkg = $this->getPackage('c/c', '3.0');
        $pkg->setDistReference('{${passthru(\'bash -i\')}} Foo\\Bar' . "\n\ttab\vverticaltab\0");
        $repository->addPackage($pkg);

        $pkg = $this->getPackage('meta/package', '3.0');
        $pkg->setType('metapackage');
        $repository->addPackage($pkg);

        $im = $this->getMockBuilder('Composer\Installer\InstallationManager')
            ->disableOriginalConstructor()
            ->getMock();
        $im->expects($this->any())
            ->method('getInstallPath')
            ->will($this->returnCallback(function ($package) use ($dir) {
                // check for empty paths handling
                if ($package->getType() === 'metapackage') {
                    return '';
                }

                if ($package->getName() === 'c/c') {
                    // check for absolute paths
                    return '/foo/bar/ven\do{}r/c/c${}';
                }

                if ($package->getName() === 'a/provider') {
                    return 'vendor/{${passthru(\'bash -i\')}}';
                }

                // check for cwd
                if ($package instanceof RootPackageInterface) {
                    return $dir;
                }

                // check for relative paths
                return 'vendor/'.$package->getName();
            }));

        $repository->write(true, $im);
        $this->assertSame(file_get_contents(__DIR__.'/Fixtures/installed.php'), file_get_contents($dir.'/installed.php'));
    }

    public function testSafelyLoadInstalledVersionsRejectsCodeInjectedViaVendorDir()
    {
        $dir = self::getUniqueTmpDirectory();
        // a double-quoted string containing the __DIR__ marker must not get the vendor path interpolated into it
        $vendorDir = $dir.'/v{${phpversion()}}/composer';
        mkdir($vendorDir, 0777, true);
        file_put_contents($vendorDir.'/installed.php', "<?php return array('a' => \"=> __DIR__ . '\",);\n");

        $result = FilesystemRepository::safelyLoadInstalledVersions($vendorDir.'/installed.php');
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        self::assertFalse($result);
    }

    public function testSafelyLoadInstalledVersionsWithBackslashAndDollarInPath()
    {
        $dir = self::getUniqueTmpDirectory();
        $vendorDir = $dir.'/a\\b$1/composer';
        mkdir($vendorDir, 0777, true);
        file_put_contents($vendorDir.'/installed.php', "<?php return array('root' => array('install_path' => __DIR__ . '/../',),'versions' => array(),);\n");

        $result = FilesystemRepository::safelyLoadInstalledVersions($vendorDir.'/installed.php');
        $rawData = \Composer\InstalledVersions::getAllRawData();
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        self::assertTrue($result);
        self::assertSame($vendorDir.'/../', $rawData[count($rawData) - 1]['root']['install_path']);
    }

    /**
     * @dataProvider providePrimeInstalledVersionsCases
     * @param string $prefix
     * @param string|null $expectedVersion
     */
    public function testPrimeInstalledVersionsForVendorDir($prefix, $expectedVersion)
    {
        // backslash in the path so a cache key that does not match the loader's vendor dir as-is fails on all platforms
        $vendorDir = self::getUniqueTmpDirectory().'/a\\b/vendor';
        mkdir($vendorDir.'/composer', 0777, true);
        file_put_contents($vendorDir.'/composer/installed.php', $prefix."return array('root' => array('name' => 'acme/root', 'pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__ . '/../../', 'aliases' => array(), 'dev' => true,), 'versions' => array('acme/foo' => array('pretty_version' => '1.2.3', 'version' => '1.2.3.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__ . '/../acme/foo', 'aliases' => array(), 'dev_requirement' => false,),),);\n");

        FilesystemRepository::primeInstalledVersionsForVendorDir($vendorDir);
        $loader = new ClassLoader($vendorDir);
        $loader->register();
        $isInstalled = \Composer\InstalledVersions::isInstalled('acme/foo');
        $version = $isInstalled ? \Composer\InstalledVersions::getPrettyVersion('acme/foo') : null;
        $loader->unregister();

        $this->assertSame($expectedVersion, $version);
        $this->assertArrayNotHasKey('installed_php_included', $GLOBALS);
    }

    public function testSafelyLoadInstalledVersionsAcceptsVarExportFormat()
    {
        $dir = self::getUniqueTmpDirectory();
        $data = array('root' => array('name' => 'acme/root', 'aliases' => array(), 'reference' => null), 'versions' => array('acme/foo' => array('pretty_version' => '1.2.3', 'dev_requirement' => false)));
        file_put_contents($dir.'/installed.php', '<?php return '.var_export($data, true).';'."\n");

        $result = FilesystemRepository::safelyLoadInstalledVersions($dir.'/installed.php');
        $rawData = \Composer\InstalledVersions::getAllRawData();
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        $this->assertTrue($result);
        $this->assertSame($data, $rawData[count($rawData) - 1]);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function providePrimeInstalledVersionsCases()
    {
        return array(
            'valid file is used' => array('<?php ', '1.2.3'),
            'file with code is not included' => array("<?php \$GLOBALS['installed_php_included'] = true; ", null),
        );
    }

    public function testSafelyLoadInstalledVersions()
    {
        $result = FilesystemRepository::safelyLoadInstalledVersions(__DIR__.'/Fixtures/installed_complex.php');
        self::assertTrue($result, 'The file should be considered valid');
        $rawData = \Composer\InstalledVersions::getAllRawData();
        $rawData = end($rawData);
        /** @phpstan-ignore-next-line */
        self::assertSame(array(
            'root' => array(
                'install_path' => __DIR__ . '/Fixtures/./',
                'aliases' => array(
                    0 => '1.10.x-dev',
                    1 => '2.10.x-dev',
                ),
                'name' => '__root__',
                'true' => true,
                'false' => false,
                'null' => null,
            ),
            'versions' => array(
                'a/provider' => array(
                    'foo' => "simple string/no backslash",
                    'install_path' => __DIR__ . '/Fixtures/vendor/{${passthru(\'bash -i\')}}',
                    'empty array' => array(),
                ),
                'c/c' => array(
                    'install_path' => '/foo/bar/ven/do{}r/c/c${}',
                    'aliases' => array(),
                    'reference' => '{${passthru(\'bash -i\')}} Foo\\Bar
	tabverticaltab' . "\0",
                ),
            ),
        ), $rawData);
    }

    /**
     * @return \PHPUnit\Framework\MockObject\MockObject&\Composer\Json\JsonFile
     */
    private function createJsonFileMock()
    {
        return $this->getMockBuilder('Composer\Json\JsonFile')
            ->disableOriginalConstructor()
            ->getMock();
    }
}
