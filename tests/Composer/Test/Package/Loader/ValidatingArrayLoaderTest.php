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

namespace Composer\Test\Package\Loader;

use Composer\Exception\SecurityException;
use Composer\Package\Loader\ValidatingArrayLoader;
use Composer\Package\Loader\InvalidPackageException;
use Composer\Package\PackageInterface;
use Composer\Platform\Runtime;
use Composer\Repository\PlatformRepository;
use Composer\Test\TestCase;

final class ValidatingArrayLoaderTest extends TestCase
{
    /**
     * @dataProvider successProvider
     *
     * @param array<string, mixed> $config
     */
    public function testLoadSuccess(array $config): void
    {
        $internalLoader = $this->getMockBuilder('Composer\Package\Loader\LoaderInterface')->getMock();
        $internalLoader
            ->expects($this->once())
            ->method('load')
            ->with($config);

        $loader = new ValidatingArrayLoader($internalLoader, true, null, ValidatingArrayLoader::CHECK_ALL);
        $loader->load($config);
    }

    public static function successProvider(): array
    {
        return [
            [ // minimal
                [
                    'name' => 'foo/bar',
                ],
            ],
            [ // complete
                [
                    'name' => 'foo/bar',
                    'description' => 'Foo bar',
                    'version' => '1.0.0',
                    'type' => 'library',
                    'keywords' => ['a', 'b_c', 'D E', 'éîüø', '微信'],
                    'homepage' => 'https://foo.com',
                    'time' => '2010-10-10T10:10:10+00:00',
                    'license' => ['MIT', 'WTFPL'],
                    'authors' => [
                        [
                            'name' => 'Alice',
                            'email' => 'alice@example.org',
                            'role' => 'Lead',
                            'homepage' => 'http://example.org',
                        ],
                        [
                            'name' => 'Bob',
                            'homepage' => '',
                        ],
                    ],
                    'support' => [
                        'email' => 'mail@example.org',
                        'issues' => 'http://example.org/',
                        'forum' => 'http://example.org/',
                        'wiki' => 'http://example.org/',
                        'source' => 'http://example.org/',
                        'irc' => 'irc://example.org/example',
                        'rss' => 'http://example.org/rss',
                        'chat' => 'http://example.org/chat',
                        'security' => 'https://example.org/security',
                    ],
                    'funding' => [
                        [
                            'type' => 'example',
                            'url' => 'https://example.org/fund',
                        ],
                        [
                            'url' => 'https://example.org/fund',
                        ],
                    ],
                    'require' => [
                        'a/b' => '1.*',
                        'b/c' => '~2',
                        'example/pkg' => '>2.0-dev,<2.4-dev',
                        'composer-runtime-api' => '*',
                    ],
                    'require-dev' => [
                        'a/b' => '1.*',
                        'b/c' => '*',
                        'example/pkg' => '>2.0-dev,<2.4-dev',
                    ],
                    'conflict' => [
                        'a/bx' => '1.*',
                        'b/cx' => '>2.7',
                        'example/pkgx' => '>2.0-dev,<2.4-dev',
                    ],
                    'replace' => [
                        'a/b' => '1.*',
                        'example/pkg' => '>2.0-dev,<2.4-dev',
                    ],
                    'provide' => [
                        'a/b' => '1.*',
                        'example/pkg' => '>2.0-dev,<2.4-dev',
                    ],
                    'suggest' => [
                        'foo/bar' => 'Foo bar is very useful',
                    ],
                    'autoload' => [
                        'psr-0' => [
                            'Foo\\Bar' => 'src/',
                            '' => 'fallback/libs/',
                        ],
                        'classmap' => [
                            'dir/',
                            'dir2/file.php',
                        ],
                        'files' => [
                            'functions.php',
                        ],
                    ],
                    'include-path' => [
                        'lib/',
                    ],
                    'target-dir' => 'Foo/Bar',
                    'minimum-stability' => 'dev',
                    'repositories' => [
                        [
                            'type' => 'composer',
                            'url' => 'https://repo.packagist.org/',
                        ],
                    ],
                    'config' => [
                        'bin-dir' => 'bin',
                        'vendor-dir' => 'vendor',
                        'process-timeout' => 10000,
                    ],
                    'archive' => [
                        'exclude' => ['/foo/bar', 'baz', '!/foo/bar/baz'],
                    ],
                    'scripts' => [
                        'post-update-cmd' => 'Foo\\Bar\\Baz::doSomething',
                        'post-install-cmd' => [
                            'Foo\\Bar\\Baz::doSomething',
                        ],
                    ],
                    'extra' => [
                        'random' => ['stuff' => ['deeply' => 'nested']],
                        'branch-alias' => [
                            'dev-master' => '2.0-dev',
                            'dev-old' => '1.0.x-dev',
                            '3.x-dev' => '3.1.x-dev',
                        ],
                    ],
                    'bin' => [
                        'bin/foo',
                        'bin/bar',
                    ],
                    'transport-options' => ['ssl' => ['local_cert' => '/opt/certs/test.pem']],
                ],
            ],
            [ // test bin as string
                [
                    'name' => 'foo/bar',
                    'bin' => 'bin1',
                ],
            ],
            [ // package name with dashes
                [
                    'name' => 'foo/bar-baz',
                ],
            ],
            [ // package name with dashes
                [
                    'name' => 'foo/bar--baz',
                ],
            ],
            [ // package name with dashes
                [
                    'name' => 'foo/b-ar--ba-z',
                ],
            ],
            [ // package name with dashes
                [
                    'name' => 'npm-asset/angular--core',
                ],
            ],
            [ // refs as int or string
                [
                    'name' => 'foo/bar',
                    'source' => ['url' => 'https://example.org', 'reference' => 1234, 'type' => 'baz'],
                    'dist' => ['url' => 'https://example.org', 'reference' => 'foobar', 'type' => 'baz'],
                ],
            ],
            [ // valid php-ext configuration
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'extension-name' => 'ext-xdebug',
                        'priority' => 80,
                        'support-zts' => true,
                        'support-nts' => false,
                        'build-path' => 'my-extension-source',
                        'download-url-method' => 'composer-default',
                        'os-families' => ['linux', 'darwin'],
                        'configure-options' => [
                            [
                                'name' => 'enable-xdebug',
                                'needs-value' => false,
                                'description' => 'Enable xdebug support',
                            ],
                            [
                                'name' => 'with-xdebug-path',
                                'needs-value' => true,
                            ],
                        ],
                    ],
                ],
            ],
            [ // valid php-ext with os-families-exclude
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext-zend',
                    'php-ext' => [
                        'os-families-exclude' => ['windows'],
                    ],
                ],
            ],
            [ // valid php-ext with null build-path
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'build-path' => null,
                    ],
                ],
            ],
            [ // valid php-ext with one download-url-method in a list
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => ['pre-packaged-binary'],
                    ],
                ],
            ],
            [ // valid php-ext with multiple download-url-methods
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => ['pre-packaged-binary', 'pre-packaged-source', 'composer-default'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @dataProvider errorProvider
     *
     * @param array<string, mixed> $config
     * @param string[]             $expectedErrors
     */
    public function testLoadFailureThrowsException(array $config, array $expectedErrors): void
    {
        $internalLoader = $this->getMockBuilder('Composer\Package\Loader\LoaderInterface')->getMock();
        $loader = new ValidatingArrayLoader($internalLoader, true, null, ValidatingArrayLoader::CHECK_ALL);
        try {
            $loader->load($config);
            $this->fail('Expected exception to be thrown');
        } catch (InvalidPackageException $e) {
            $errors = $e->getErrors();
            sort($expectedErrors);
            sort($errors);
            self::assertEquals($expectedErrors, $errors);
        }
    }

    /**
     * @dataProvider warningProvider
     *
     * @param array<string, mixed> $config
     * @param string[]             $expectedWarnings
     */
    public function testLoadWarnings(array $config, array $expectedWarnings): void
    {
        $internalLoader = $this->getMockBuilder('Composer\Package\Loader\LoaderInterface')->getMock();
        $loader = new ValidatingArrayLoader($internalLoader, true, null, ValidatingArrayLoader::CHECK_ALL);

        $loader->load($config);
        $warnings = $loader->getWarnings();
        sort($expectedWarnings);
        sort($warnings);
        self::assertEquals($expectedWarnings, $warnings);
    }

    /**
     * @dataProvider warningProvider
     *
     * @param array<string, mixed> $config
     * @param string[]             $expectedWarnings
     * @param array<string, mixed>|null $expectedArray
     */
    public function testLoadSkipsWarningDataWhenIgnoringErrors(array $config, array $expectedWarnings, bool $mustCheck = true, ?array $expectedArray = null): void
    {
        if (!$mustCheck) {
            self::assertTrue(true); // @phpstan-ignore staticMethod.alreadyNarrowedType

            return;
        }
        $internalLoader = $this->getMockBuilder('Composer\Package\Loader\LoaderInterface')->getMock();
        $internalLoader
            ->expects($this->once())
            ->method('load')
            ->with($expectedArray ?? ['name' => 'a/b']);

        $loader = new ValidatingArrayLoader($internalLoader, true, null, ValidatingArrayLoader::CHECK_ALL);
        $config['name'] = 'a/b';
        $loader->load($config);
    }

    public static function errorProvider(): array
    {
        $invalidNames = [
            'foo',
            'foo/-bar-',
            'foo/-bar',
        ];
        $invalidNaming = [];
        foreach ($invalidNames as $invalidName) {
            $invalidNaming[] = [
                [
                    'name' => $invalidName,
                ],
                [
                    "name : $invalidName is invalid, it should have a vendor name, a forward slash, and a package name. The vendor and package name can be words separated by -, . or _. The complete name should match \"^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]?|-{0,2})[a-z0-9]+)*$\".",
                ],
            ];
        }

        $invalidNames = [
            'fo--oo/bar',
            'fo-oo/bar__baz',
            'fo-oo/bar_.baz',
            'foo/bar---baz',
        ];
        foreach ($invalidNames as $invalidName) {
            $invalidNaming[] = [
                [
                    'name' => $invalidName,
                ],
                [
                    "name : $invalidName is invalid, it should have a vendor name, a forward slash, and a package name. The vendor and package name can be words separated by -, . or _. The complete name should match \"^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]?|-{0,2})[a-z0-9]+)*$\".",
                ],
                false,
            ];
        }

        return array_merge($invalidNaming, [
            [
                [
                    'name' => 'foo/bar',
                    'homepage' => 43,
                ],
                [
                    'homepage : should be a string, int given',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'support' => [
                        'source' => [],
                    ],
                ],
                [
                    'support.source : invalid value, must be a string',
                ],
            ],
            [
                [
                    'name' => 'foo/bar.json',
                ],
                [
                    'name : foo/bar.json is invalid, package names can not end in .json, consider renaming it or perhaps using a -json suffix instead.',
                ],
            ],
            [
                [
                    'name' => 'com1/foo',
                ],
                [
                    'name : com1/foo is reserved, package and vendor names can not match any of: nul, con, prn, aux, com1, com2, com3, com4, com5, com6, com7, com8, com9, lpt1, lpt2, lpt3, lpt4, lpt5, lpt6, lpt7, lpt8, lpt9.',
                ],
            ],
            [
                [
                    'name' => 'Foo/Bar',
                ],
                [
                    'name : Foo/Bar is invalid, it should not contain uppercase characters. We suggest using foo/bar instead.',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'autoload' => 'strings',
                ],
                [
                    'autoload : should be an array, string given',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'autoload' => [
                        'psr0' => [
                            'foo' => 'src',
                        ],
                    ],
                ],
                [
                    'autoload : invalid value (psr0), must be one of psr-0, psr-4, classmap, files, exclude-from-classmap',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'transport-options' => 'test',
                ],
                [
                    'transport-options : should be an array, string given',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'source' => ['url' => '--foo', 'reference' => ' --bar', 'type' => 'baz'],
                    'dist' => ['url' => ' --foox', 'reference' => '--barx', 'type' => 'baz'],
                ],
                [
                    'dist.reference : must not start with a "-", "--barx" given',
                    'dist.url : must not start with a "-", " --foox" given',
                    'source.reference : must not start with a "-", " --bar" given',
                    'source.url : must not start with a "-", "--foo" given',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'require' => ['foo/Bar' => '1.*'],
                ],
                [
                    'require.foo/Bar : a package cannot set a require on itself',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'bin' => ['bin/foo', '../../../../etc/evil', 'nested/../../escape'],
                ],
                [
                    'bin.1 : invalid value (../../../../etc/evil), must not contain a ".." path component',
                    'bin.2 : invalid value (nested/../../escape), must not contain a ".." path component',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'bin' => '../escape',
                ],
                [
                    'bin : invalid value (../escape), must not contain a ".." path component',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'bin' => ['bin/foo', 'bin/32 bit/foo.exe', 'src\foo', "bin/it's", "a*/ namespace Injected; /* x/bin", "bin/\x01foo"],
                ],
                [
                    'bin.4 : invalid value (a*/ namespace Injected; /* x/bin), must not contain any of the characters *$`"&^|<>()%!; nor control characters',
                    'bin.5 : invalid value (bin/'."\x01".'foo), must not contain any of the characters *$`"&^|<>()%!; nor control characters',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'source' => ['url' => 1],
                    'dist' => ['url' => null],
                ],
                [
                    'source.type : must be present',
                    'source.url : should be a string, int given',
                    'source.reference : must be present',
                    'dist.type : must be present',
                    'dist.url : must be present',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'replace' => ['acme/bar'],
                ],
                ['replace.0 : invalid version constraint (Could not parse version constraint acme/bar: Invalid version string "acme/bar")'],
            ],
            [
                [
                    'require' => ['acme/bar' => '^1.0'],
                ],
                ['name : must be present'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'library',
                    'php-ext' => ['extension-name' => 'ext-foobar'],
                ],
                ['php-ext can only be set by packages of type "php-ext" or "php-ext-zend" which must be C extensions'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'extension-name' => 123,
                    ],
                ],
                ['php-ext.extension-name : should be a string, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'priority' => 'invalid',
                    ],
                ],
                ['php-ext.priority : should be an integer, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'support-zts' => 'yes',
                    ],
                ],
                ['php-ext.support-zts : should be a boolean, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'support-nts' => 1,
                    ],
                ],
                ['php-ext.support-nts : should be a boolean, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'build-path' => 123,
                    ],
                ],
                ['php-ext.build-path : should be a string or null, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => 123,
                    ],
                ],
                ['php-ext.download-url-method : should be an array or a string, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => 'invalid-method',
                    ],
                ],
                ['php-ext.download-url-method.0 : invalid value (invalid-method), must be one of composer-default, pre-packaged-source, pre-packaged-binary'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => [],
                    ],
                ],
                ['php-ext.download-url-method : must contain at least one element'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => [1, true, []],
                    ],
                ],
                [
                    'php-ext.download-url-method.0 : should be a string, int given',
                    'php-ext.download-url-method.1 : should be a string, bool given',
                    'php-ext.download-url-method.2 : should be a string, array given',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => ['invalid-method', 'composer-default'],
                    ],
                ],
                ['php-ext.download-url-method.0 : invalid value (invalid-method), must be one of composer-default, pre-packaged-source, pre-packaged-binary'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'download-url-method' => ['invalid-method', 'another-invalid-method'],
                    ],
                ],
                [
                    'php-ext.download-url-method.0 : invalid value (invalid-method), must be one of composer-default, pre-packaged-source, pre-packaged-binary',
                    'php-ext.download-url-method.1 : invalid value (another-invalid-method), must be one of composer-default, pre-packaged-source, pre-packaged-binary',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families' => ['linux'],
                        'os-families-exclude' => ['windows'],
                    ],
                ],
                ['php-ext : os-families and os-families-exclude cannot both be specified'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families' => 'linux',
                    ],
                ],
                ['php-ext.os-families : should be an array, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families' => [],
                    ],
                ],
                ['php-ext.os-families : must contain at least one element'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families' => ['invalid-os', 'linux'],
                    ],
                ],
                ['php-ext.os-families.0 : invalid value (invalid-os), must be one of windows, bsd, darwin, solaris, linux, unknown'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families' => [123],
                    ],
                ],
                ['php-ext.os-families.0 : should be a string, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families-exclude' => 'windows',
                    ],
                ],
                ['php-ext.os-families-exclude : should be an array, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families-exclude' => [],
                    ],
                ],
                ['php-ext.os-families-exclude : must contain at least one element'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'os-families-exclude' => ['invalid'],
                    ],
                ],
                ['php-ext.os-families-exclude.0 : invalid value (invalid), must be one of windows, bsd, darwin, solaris, linux, unknown'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'configure-options' => 'invalid',
                    ],
                ],
                ['php-ext.configure-options : should be an array, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'configure-options' => ['invalid'],
                    ],
                ],
                ['php-ext.configure-options.0 : should be an array, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'configure-options' => [
                            ['description' => 'test'],
                        ],
                    ],
                ],
                ['php-ext.configure-options.0.name : must be present'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'configure-options' => [
                            ['name' => 123],
                        ],
                    ],
                ],
                ['php-ext.configure-options.0.name : should be a string, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'configure-options' => [
                            [
                                'name' => 'valid-name',
                                'needs-value' => 'yes',
                            ],
                        ],
                    ],
                ],
                ['php-ext.configure-options.0.needs-value : should be a boolean, string given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'type' => 'php-ext',
                    'php-ext' => [
                        'configure-options' => [
                            [
                                'name' => 'valid-name',
                                'description' => 123,
                            ],
                        ],
                    ],
                ],
                ['php-ext.configure-options.0.description : should be a string, int given'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'source' => [
                        'type' => 'perforce',
                        'url' => 'rsh:touch /tmp/pwned',
                        'reference' => '//depot/main',
                    ],
                ],
                ['source.url : invalid Perforce port ("rsh:touch /tmp/pwned"), it must be of the form [tcp|ssl:][host:]port'],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'conflict' => [
                        'acme/unrelated' => '<2.0',
                        'acme/replaced' => '<2.0',
                    ],
                    'replace' => [
                        'acme/replaced' => '1.0',
                    ],
                ],
                ['conflict.acme/replaced : you cannot conflict with a package that is also replaced, as replace already creates an implicit conflict rule'],
            ],
        ]);
    }

    public static function warningProvider(): array
    {
        return [
            [
                [
                    'name' => 'foo/bar',
                    'homepage' => 'foo:bar',
                ],
                [
                    'homepage : invalid value (foo:bar), must be an http/https URL',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'support' => [
                        'source' => 'foo:bar',
                        'forum' => 'foo:bar',
                        'issues' => 'foo:bar',
                        'wiki' => 'foo:bar',
                        'chat' => 'foo:bar',
                        'security' => 'foo:bar',
                    ],
                ],
                [
                    'support.source : invalid value (foo:bar), must be an http/https URL',
                    'support.forum : invalid value (foo:bar), must be an http/https URL',
                    'support.issues : invalid value (foo:bar), must be an http/https URL',
                    'support.wiki : invalid value (foo:bar), must be an http/https URL',
                    'support.chat : invalid value (foo:bar), must be an http/https URL',
                    'support.security : invalid value (foo:bar), must be an http/https URL',
                ],
            ],
            [
                [
                    'name' => 'foo/bar',
                    'require' => [
                        'foo/baz' => '*',
                        'bar/baz' => '>=1.0',
                        'bar/hacked' => '@stable',
                        'bar/woo' => '1.0.0',
                    ],
                ],
                [
                    'require.foo/baz : unbound version constraints (*) should be avoided',
                    'require.bar/baz : unbound version constraints (>=1.0) should be avoided',
                    'require.bar/hacked : unbound version constraints (@stable) should be avoided',
                    'require.bar/woo : exact version constraints (1.0.0) should be avoided if the package follows semantic versioning',
                ],
                false,
            ],
            [
                [
                    'name' => 'foo/bar',
                    'require' => [
                        'foo/baz' => '>1, <0.5',
                        'bar/baz' => 'dev-main, >0.5',
                    ],
                ],
                [
                    'require.foo/baz : this version constraint cannot possibly match anything (>1, <0.5)',
                    'require.bar/baz : this version constraint cannot possibly match anything (dev-main, >0.5)',
                ],
                false,
            ],
            [
                [
                    'name' => 'foo/bar',
                    'require' => [
                        'bar/unstable' => '0.3.0',
                    ],
                ],
                [
                    // using an exact version constraint for an unstable version should not trigger a warning
                ],
                false,
            ],
            [
                [
                    'name' => 'foo/bar',
                    'extra' => [
                        'branch-alias' => [
                            '5.x-dev' => '3.1.x-dev',
                        ],
                    ],
                ],
                [
                    'extra.branch-alias.5.x-dev : the target branch (3.1.x-dev) is not a valid numeric alias for this version',
                ],
                false,
            ],
            [
                [
                    'name' => 'foo/bar',
                    'extra' => [
                        'branch-alias' => [
                            '5.x-dev' => '3.1-dev',
                        ],
                    ],
                ],
                [
                    'extra.branch-alias.5.x-dev : the target branch (3.1-dev) is not a valid numeric alias for this version',
                ],
                false,
            ],
            [
                [
                    'name' => 'foo/bar',
                    'require' => [
                        'Foo/Baz' => '^1.0',
                    ],
                ],
                [
                    'require.Foo/Baz is invalid, it should not contain uppercase characters. Please use foo/baz instead.',
                ],
                false,
            ],
            [
                [
                    'name' => 'a/b',
                    'license' => 'XXXXX',
                ],
                [
                    'License "XXXXX" is not a valid SPDX license identifier, see https://spdx.org/licenses/ if you use an open license.'.PHP_EOL.
                    'If the software is closed-source, you may use "proprietary" as license.',
                ],
                true,
                [
                    'name' => 'a/b',
                    'license' => ['XXXXX'],
                ],
            ],
            [
                [
                    'name' => 'a/b',
                    'license' => [['author' => 'bar'], 'MIT'],
                ],
                [
                    'License {"author":"bar"} should be a string.',
                ],
                true,
                [
                    'name' => 'a/b',
                    'license' => ['MIT'],
                ],
            ],
        ];
    }

    public function testValidatePackageAllowsValidPackages(): void
    {
        $package = self::getPackage('vendor/package', '1.0.0');
        $package->setSourceType('git');
        $package->setSourceUrl('https://example.org/vendor/package.git');
        $package->setSourceReference('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $package->setDistType('zip');
        $package->setDistUrl('https://example.org/vendor/package.zip');
        $package->setDistReference('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $package->setBinaries(['bin/foo', 'console', 'some.bin']);
        ValidatingArrayLoader::validatePackage($package);

        $perforcePackage = self::getPackage('vendor/perforce', '1.0.0');
        $perforcePackage->setSourceType('perforce');
        $perforcePackage->setSourceUrl('ssl:p4.example.org:1666');
        $perforcePackage->setSourceReference('//depot/main');
        ValidatingArrayLoader::validatePackage($perforcePackage);

        // platform packages are accepted as-is, and the root package is skipped entirely
        ValidatingArrayLoader::validatePackage(self::getPackage('php', '8.2.0'));
        ValidatingArrayLoader::validatePackage(self::getRootPackage());

        $this->expectNotToPerformAssertions();
    }

    public function testValidatePackageSkipsPlatformRepositoryPackages(): void
    {
        $runtime = $this->getMockBuilder(Runtime::class)->getMock();
        $runtime->method('getExtensions')->willReturn(['Acme Corp - Some Extension']);
        $runtime->method('getExtensionVersion')->willReturn('1.0.0');
        $runtime->expects($this->exactly(3))->method('getConstant')->willReturnMap([
            ['PHP_VERSION', null, '8.2.0'],
            ['PHP_DEBUG', null, false],
        ]);

        $platformRepository = new PlatformRepository([], [], $runtime);
        $package = $platformRepository->findPackage('ext-acme-corp---some-extension', '*');
        self::assertNotNull($package);

        ValidatingArrayLoader::validatePackage($package);
    }

    /**
     * @dataProvider provideMaliciousPackages
     */
    public function testValidatePackageRejectsMaliciousMetadata(PackageInterface $package, string $expectedMessage): void
    {
        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage($expectedMessage);
        ValidatingArrayLoader::validatePackage($package);
    }

    /**
     * @return array<string, array{PackageInterface, string}>
     */
    public static function provideMaliciousPackages(): array
    {
        $badName = self::getPackage('--evil/pkg', '1.0.0');

        $badSourceUrl = self::getPackage('vendor/pkg', '1.0.0');
        $badSourceUrl->setSourceType('git');
        $badSourceUrl->setSourceUrl('--upload-pack=touch /tmp/pwned');
        $badSourceUrl->setSourceReference('main');

        $badSourceReference = self::getPackage('vendor/pkg', '1.0.0');
        $badSourceReference->setSourceType('git');
        $badSourceReference->setSourceUrl('https://example.org/vendor/pkg.git');
        $badSourceReference->setSourceReference('--upload-pack=touch /tmp/pwned');

        $badDistUrl = self::getPackage('vendor/pkg', '1.0.0');
        $badDistUrl->setDistType('zip');
        $badDistUrl->setDistUrl('-oProxyCommand=touch /tmp/pwned');

        $badDistReference = self::getPackage('vendor/pkg', '1.0.0');
        $badDistReference->setDistType('zip');
        $badDistReference->setDistUrl('https://example.org/vendor/pkg.zip');
        $badDistReference->setDistReference('--evil');

        $badBin = self::getPackage('vendor/pkg', '1.0.0');
        $badBin->setBinaries(['bin/ok', '../../../../escape-target.txt']);

        $badPerforceUrl = self::getPackage('vendor/pkg', '1.0.0');
        $badPerforceUrl->setSourceType('perforce');
        $badPerforceUrl->setSourceUrl('rsh:touch /tmp/pwned');
        $badPerforceUrl->setSourceReference('//depot/main');

        return [
            'invalid name' => [$badName, 'Invalid package found during dependency resolution'],
            'dash source.url' => [$badSourceUrl, 'vendor/pkg has an invalid source.url'],
            'dash source.reference' => [$badSourceReference, 'vendor/pkg has an invalid source.reference'],
            'dash dist.url' => [$badDistUrl, 'vendor/pkg has an invalid dist.url'],
            'dash dist.reference' => [$badDistReference, 'vendor/pkg has an invalid dist.reference'],
            'bin path traversal' => [$badBin, 'vendor/pkg has an invalid bin ../../../../escape-target.txt, it must not contain ".." path segments'],
            'perforce rsh source.url' => [$badPerforceUrl, 'vendor/pkg has an invalid source.url, it must be a Perforce port of the form [tcp|ssl:][host:]port: rsh:touch /tmp/pwned'],
        ];
    }
}
