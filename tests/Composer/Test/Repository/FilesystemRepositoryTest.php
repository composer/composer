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

namespace Composer\Test\Repository;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Composer\Installer\InstallationManager;
use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Package\RootPackageInterface;
use Composer\Repository\ComposerRepository;
use Composer\Repository\FilesystemRepository;
use Composer\Repository\RepositoryManager;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;
use Composer\Json\JsonFile;
use Composer\Util\Filesystem;
use Composer\Util\HttpDownloader;

final class FilesystemRepositoryTest extends TestCase
{
    public function testRepositoryRead(): void
    {
        $json = $this->createJsonFileMock();

        $repository = new FilesystemRepository($json);

        $json
            ->expects($this->once())
            ->method('read')
            ->willReturn([
                ['name' => 'package1', 'version' => '1.0.0-beta', 'type' => 'vendor'],
            ]);
        $json
            ->expects($this->once())
            ->method('exists')
            ->willReturn(true);

        $packages = $repository->getPackages();

        self::assertCount(1, $packages);
        self::assertSame('package1', $packages[0]->getName());
        self::assertSame('1.0.0.0-beta', $packages[0]->getVersion());
        self::assertSame('vendor', $packages[0]->getType());
    }

    public function testCorruptedRepositoryFile(): void
    {
        self::expectException('Composer\Repository\InvalidRepositoryException');
        $json = $this->createJsonFileMock();

        $repository = new FilesystemRepository($json);

        $json
            ->expects($this->once())
            ->method('read')
            ->willReturn('foo');
        $json
            ->expects($this->once())
            ->method('exists')
            ->willReturn(true);

        $repository->getPackages();
    }

    public function testUnexistentRepositoryFile(): void
    {
        $json = $this->createJsonFileMock();

        $repository = new FilesystemRepository($json);

        $json
            ->expects($this->once())
            ->method('exists')
            ->willReturn(false);

        self::assertEquals([], $repository->getPackages());
    }

    public function testRepositoryWrite(): void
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
            ->willReturn($repoDir.'/vendor/woop/woop');

        $json
            ->expects($this->once())
            ->method('read')
            ->willReturn([]);
        $json
            ->expects($this->once())
            ->method('getPath')
            ->willReturn($repoDir.'/vendor/composer/installed.json');
        $json
            ->expects($this->once())
            ->method('exists')
            ->willReturn(true);
        $json
            ->expects($this->once())
            ->method('write')
            ->with([
                'packages' => [
                    ['name' => 'mypkg', 'type' => 'library', 'version' => '0.1.10', 'version_normalized' => '0.1.10.0', 'install-path' => '../woop/woop'],
                    ['name' => 'mypkg2', 'type' => 'library', 'version' => '1.2.3', 'version_normalized' => '1.2.3.0', 'install-path' => '../woop/woop'],
                ],
                'dev' => true,
                'dev-package-names' => ['mypkg2'],
            ]);

        $repository->setDevPackageNames(['mypkg2']);
        $repository->addPackage(self::getPackage('mypkg2', '1.2.3'));
        $repository->addPackage(self::getPackage('mypkg', '0.1.10'));
        $repository->write(true, $im);
    }

    /**
     * @dataProvider provideDevPackageNames
     * @param list<mixed> $devNames
     */
    public function testRepositoryWriteSnapshotsDevPackageNamesOnFirstLoad(array $devNames, bool $dumpVersions): void
    {
        $dir = self::getUniqueTmpDirectory();
        $json = new JsonFile($dir.'/installed.json');
        $savedState = (new \ReflectionClass(InstalledVersions::class))->getStaticProperties();
        try {
            $json->write([
                'packages' => [
                    ['name' => '123', 'version' => '1.0.0'],
                    ['name' => 'dev/pkg', 'version' => '1.0.0'],
                    ['name' => 'prod/pkg', 'version' => '2.0.0'],
                ],
                'dev' => true,
                'dev-package-names' => $devNames,
            ]);
            $repo = new FilesystemRepository($json, $dumpVersions, self::getRootPackage());
            $im = $this->createMock(InstallationManager::class);
            $im->method('getInstallPath')->willReturnCallback(static function ($package) use ($dir, $repo, $dumpVersions): string {
                if ($dumpVersions) {
                    $repo->setDevPackageNames([]);
                }

                return $dir.'/'.$package->getName();
            });
            $repo->write(true, $im);

            $installed = $json->read();
            self::assertSame(['123', 'dev/pkg', 'prod/pkg'], array_column($installed['packages'], 'name'));
            self::assertSame(['dev/pkg'], $installed['dev-package-names']);
            if ($dumpVersions) {
                $php = require $dir.'/installed.php';
                self::assertFalse($php['versions']['123']['dev_requirement']);
                self::assertTrue($php['versions']['dev/pkg']['dev_requirement']);
                self::assertFalse($php['versions']['prod/pkg']['dev_requirement']);
            }
        } finally {
            foreach ($savedState as $name => $value) {
                $property = new \ReflectionProperty(InstalledVersions::class, $name);
                if (\PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                }
                $property->setValue(null, $value);
            }
            self::removeTestDirectory($dir);
        }
    }

    /** @return array<string, array{list<mixed>, bool}> */
    public static function provideDevPackageNames(): array
    {
        return [
            'fresh installed.json' => [['dev/pkg'], false],
            'JSON and PHP share the original string names' => [[null, 123, 'dev/pkg'], true],
        ];
    }

    /**
     * @testWith ["remove"]
     *           ["reload"]
     */
    public function testCheckpointPreservesPackagesAndDevNames(string $mutation): void
    {
        $json = new JsonFile($this->initTempComposer().'/installed.json');
        $repo = new FilesystemRepository($json);
        $package = new Package('dev/pkg', '1.0.0.0', '1.0');
        $repo->addPackage($package);
        $repo->setDevPackageNames(['dev/pkg']);
        $write = $repo->checkpointWriter();
        $repo->setDevPackageNames([]);
        if ($mutation === 'remove') {
            $repo->removePackage($package);
        } else {
            $repo->reload();
        }
        $repo->addPackage(new Package('other/pkg', '1.0.0.0', '1.0'));
        $write(true, $this->createMock(InstallationManager::class));

        $data = $json->read();
        self::assertSame(['dev/pkg'], array_column($data['packages'], 'name'));
        self::assertSame(['dev/pkg'], $data['dev-package-names']);
    }

    public function testRepositoryWriteRemovesRestorableHttpHeaders(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/vendor/composer/installed.json';

        $io = new NullIO;
        $config = FactoryMock::createConfig();
        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $rm = new RepositoryManager($io, $config, $httpDownloader);
        $options = ['http' => ['header' => ['API-TOKEN: secret']]];
        $rm->addRepository(new ComposerRepository(['url' => 'https://example.org', 'options' => $options], $io, $config, $httpDownloader));

        $im = $this->getMockBuilder('Composer\Installer\InstallationManager')->disableOriginalConstructor()->getMock();
        $im->method('getInstallPath')->willReturn($dir.'/vendor/a/a');

        $package = new Package('a/a', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('https://example.org/dists/a.zip');
        $package->setTransportOptions($options);

        $repository = new FilesystemRepository(new JsonFile($file));
        $repository->setRepositoryManager($rm);
        $repository->addPackage($package);
        $repository->write(true, $im);

        $data = (new JsonFile($file))->read();
        self::assertArrayNotHasKey('transport-options', $data['packages'][0]);

        // e.g. composer reinstall downloads from the installed packages again so they need their headers
        $repository = new FilesystemRepository(new JsonFile($file));
        $repository->setRepositoryManager($rm);
        self::assertSame($options, $repository->getPackages()[0]->getTransportOptions());

        (new Filesystem())->removeDirectory($dir);
    }

    public function testRepositoryWritesInstalledPhp(): void
    {
        $dir = self::getUniqueTmpDirectory();
        chdir($dir);

        $json = new JsonFile($dir.'/installed.json');

        $rootPackage = self::getRootPackage('__root__', 'dev-master');
        $rootPackage->setSourceReference('sourceref-by-default');
        $rootPackage->setDistReference('distref');
        self::configureLinks($rootPackage, ['provide' => ['foo/impl' => '2.0']]);
        $rootPackage = self::getAliasPackage($rootPackage, '1.10.x-dev');

        $repository = new FilesystemRepository($json, true, $rootPackage);
        $repository->setDevPackageNames(['c/c']);
        $pkg = self::getPackage('a/provider', '1.1');
        self::configureLinks($pkg, ['provide' => ['foo/impl' => '^1.1', 'foo/impl2' => '2.0']]);
        $pkg->setDistReference('distref-as-no-source');
        $repository->addPackage($pkg);

        $pkg = self::getPackage('a/provider2', '1.2');
        self::configureLinks($pkg, ['provide' => ['foo/impl' => 'self.version', 'foo/impl2' => '2.0']]);
        $pkg->setSourceReference('sourceref');
        $pkg->setDistReference('distref-as-installed-from-dist');
        $pkg->setInstallationSource('dist');
        $repository->addPackage($pkg);

        $repository->addPackage(self::getAliasPackage($pkg, '1.4'));

        $pkg = self::getPackage('b/replacer', '2.2');
        self::configureLinks($pkg, ['replace' => ['foo/impl2' => 'self.version', 'foo/replaced' => '^3.0']]);
        $repository->addPackage($pkg);

        $pkg = self::getPackage('c/c', '3.0');
        $pkg->setDistReference('{${passthru(\'bash -i\')}} Foo\\Bar' . "\n\ttab\vverticaltab\0");
        $repository->addPackage($pkg);

        $pkg = self::getPackage('meta/package', '3.0');
        $pkg->setType('metapackage');
        $repository->addPackage($pkg);

        $im = $this->getMockBuilder('Composer\Installer\InstallationManager')
            ->disableOriginalConstructor()
            ->getMock();
        $im->expects($this->any())
            ->method('getInstallPath')
            ->willReturnCallback(static function ($package) use ($dir): string {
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
            });

        $repository->write(true, $im);
        self::assertSame(file_get_contents(__DIR__.'/Fixtures/installed.php'), file_get_contents($dir.'/installed.php'));
    }

    public function testSafelyLoadInstalledVersionsRejectsCodeInjectedViaVendorDir(): void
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

    public function testSafelyLoadInstalledVersionsWithBackslashAndDollarInPath(): void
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
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider providePrimeInstalledVersionsCases
     */
    public function testPrimeInstalledVersionsForVendorDir(string $prefix, ?string $expectedVersion): void
    {
        $vendorDir = self::getUniqueTmpDirectory().'/vendor';
        mkdir($vendorDir.'/composer', 0777, true);
        file_put_contents($vendorDir.'/composer/installed.php', $prefix."return array('root' => array('name' => 'acme/root', 'pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__ . '/../../', 'aliases' => array(), 'dev' => true,), 'versions' => array('acme/foo' => array('pretty_version' => '1.2.3', 'version' => '1.2.3.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__ . '/../acme/foo', 'aliases' => array(), 'dev_requirement' => false,),),);\n");

        FilesystemRepository::primeInstalledVersionsForVendorDir($vendorDir);
        $loader = new ClassLoader($vendorDir);
        $loader->register();

        try {
            self::assertSame($expectedVersion !== null, \Composer\InstalledVersions::isInstalled('acme/foo'));
            if ($expectedVersion !== null) {
                self::assertSame($expectedVersion, \Composer\InstalledVersions::getPrettyVersion('acme/foo'));
            }
            self::assertArrayNotHasKey('installed_php_included', $GLOBALS);
        } finally {
            $loader->unregister();
        }
    }

    public function testSafelyLoadInstalledVersionsAcceptsVarExportFormat(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $data = ['root' => ['name' => 'acme/root', 'aliases' => [], 'reference' => null], 'versions' => ['acme/foo' => ['pretty_version' => '1.2.3', 'dev_requirement' => false]]];
        file_put_contents($dir.'/installed.php', '<?php return '.var_export($data, true).';'."\n");

        $result = FilesystemRepository::safelyLoadInstalledVersions($dir.'/installed.php');
        $rawData = \Composer\InstalledVersions::getAllRawData();
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        self::assertTrue($result);
        self::assertSame($data, $rawData[count($rawData) - 1]);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function providePrimeInstalledVersionsCases(): iterable
    {
        yield 'valid file is used' => ['<?php ', '1.2.3'];
        yield 'file with code is not included' => ["<?php \$GLOBALS['installed_php_included'] = true; ", null];
    }

    public function testSafelyLoadInstalledVersions(): void
    {
        $result = FilesystemRepository::safelyLoadInstalledVersions(__DIR__.'/Fixtures/installed_complex.php');
        self::assertTrue($result, 'The file should be considered valid');
        $rawData = \Composer\InstalledVersions::getAllRawData();
        $rawData = end($rawData);
        self::assertSame([
            'root' => [
                'install_path' => __DIR__ . '/Fixtures/./',
                'aliases' => [
                    0 => '1.10.x-dev',
                    1 => '2.10.x-dev',
                ],
                'name' => '__root__',
                'true' => true,
                'false' => false,
                'null' => null,
            ],
            'versions' => [
                'a/provider' => [
                    'foo' => "simple string/no backslash",
                    'install_path' => __DIR__ . '/Fixtures/vendor/{${passthru(\'bash -i\')}}',
                    'empty array' => [],
                ],
                'c/c' => [
                    'install_path' => '/foo/bar/ven/do{}r/c/c${}',
                    'aliases' => [],
                    'reference' => '{${passthru(\'bash -i\')}} Foo\\Bar
	tabverticaltab' . "\0",
                ],
            ],
        ], $rawData);
    }

    /**
     * @return \PHPUnit\Framework\MockObject\MockObject&JsonFile
     */
    private function createJsonFileMock()
    {
        return $this->getMockBuilder('Composer\Json\JsonFile')
            ->disableOriginalConstructor()
            ->getMock();
    }
}
