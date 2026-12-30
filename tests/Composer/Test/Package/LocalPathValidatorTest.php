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

namespace Composer\Test\Package;

use Composer\Exception\SecurityException;
use Composer\IO\NullIO;
use Composer\Package\AliasPackage;
use Composer\Package\LocalPathValidator;
use Composer\Package\Package;
use Composer\Repository\ComposerRepository;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;
use Composer\Util\HttpDownloader;

class LocalPathValidatorTest extends TestCase
{
    /**
     * @dataProvider provideLocalPathPackages
     * @param non-empty-string $repositoryUrl
     * @param callable(Package): void $configure
     */
    public function testValidate(string $repositoryUrl, callable $configure, bool $expectError): void
    {
        $repository = new ComposerRepository(
            ['url' => $repositoryUrl],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock()
        );

        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $configure($package);
        $package->setRepository($repository);

        if ($expectError) {
            self::expectException(SecurityException::class);
        } else {
            $this->expectNotToPerformAssertions();
        }
        LocalPathValidator::validate($package);
    }

    public function testValidateHidesCredentials(): void
    {
        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json'],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock()
        );
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('s3://key:secret@bucket/foo.zip');
        $package->setRepository($repository);

        self::expectException(SecurityException::class);
        self::expectExceptionMessage('s3://key:***@bucket/foo.zip');
        LocalPathValidator::validate($package);
    }

    public function testValidateChecksAliasedPackage(): void
    {
        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json'],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock()
        );
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('file:///srv/foo.zip');
        $package->setRepository($repository);

        self::expectException(SecurityException::class);
        self::expectExceptionMessage('file:///srv/foo.zip');
        LocalPathValidator::validate(new AliasPackage($package, '1.0.9999999.9999999-dev', '1.0.x-dev'));
    }

    public static function provideLocalPathPackages(): array
    {
        $dist = static function (string $type, string $url): callable {
            return static function (Package $package) use ($type, $url): void {
                $package->setDistType($type);
                $package->setDistUrl($url);
            };
        };
        $source = static function (string $url, string $type = 'git'): callable {
            return static function (Package $package) use ($url, $type): void {
                $package->setSourceType($type);
                $package->setSourceUrl($url);
                $package->setSourceReference('abc');
            };
        };
        $distMirrors = static function (string ...$urls): callable {
            return static function (Package $package) use ($urls): void {
                $mirrors = [];
                foreach ($urls as $url) {
                    assert($url !== '');
                    $mirrors[] = ['url' => $url, 'preferred' => true];
                }
                $package->setDistType('zip');
                $package->setDistUrl('https://example.org/foo.zip');
                $package->setDistMirrors($mirrors);
            };
        };
        $sourceMirrors = static function (string ...$urls): callable {
            return static function (Package $package) use ($urls): void {
                $mirrors = [];
                foreach ($urls as $url) {
                    assert($url !== '');
                    $mirrors[] = ['url' => $url, 'preferred' => true];
                }
                $package->setSourceType('git');
                $package->setSourceUrl('https://example.org/foo.git');
                $package->setSourceReference('abc');
                $package->setSourceMirrors($mirrors);
            };
        };

        return [
            'path dist from http repo' => ['https://example.org/packages.json', $dist('path', '/srv/foo'), true],
            'uppercase path dist from http repo' => ['https://example.org/packages.json', $dist('PATH', '/srv/foo'), true],
            'file dist from http repo' => ['http://example.org/packages.json', $dist('zip', 'FILE:///srv/foo.zip'), true],
            'bare path dist from http repo' => ['https://example.org/packages.json', $dist('zip', '/srv/foo.zip'), true],
            'file source from http repo' => ['https://example.org/packages.json', $source('file:///srv/foo.git'), true],
            'relative source from http repo' => ['https://example.org/packages.json', $source('../foo'), true],
            'local dist mirror only from http repo' => ['https://example.org/packages.json', $distMirrors('file:///srv/%package%.zip'), true],
            'local dist mirror first from http repo' => ['https://example.org/packages.json', $distMirrors('file:///srv/%package%.zip', 'https://a.example.org/%package%.zip', 'https://b.example.org/%package%.zip'), true],
            'local dist mirror in the middle from http repo' => ['https://example.org/packages.json', $distMirrors('https://a.example.org/%package%.zip', 'file:///srv/%package%.zip', 'https://b.example.org/%package%.zip'), true],
            'local dist mirror last from http repo' => ['https://example.org/packages.json', $distMirrors('https://a.example.org/%package%.zip', 'https://b.example.org/%package%.zip', 'file:///srv/%package%.zip'), true],
            'remote dist mirrors from http repo' => ['https://example.org/packages.json', $distMirrors('https://a.example.org/%package%.zip', 'https://b.example.org/%package%.zip'), false],
            'local dist mirrors from local repo' => ['file:///srv/repo/packages.json', $distMirrors('file:///srv/%package%.zip', 'https://a.example.org/%package%.zip'), false],
            'local source mirror only from http repo' => ['https://example.org/packages.json', $sourceMirrors('file:///srv/%normalizedUrl%.git'), true],
            'local source mirror first from http repo' => ['https://example.org/packages.json', $sourceMirrors('file:///srv/%normalizedUrl%.git', 'https://a.example.org/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git'), true],
            'local source mirror in the middle from http repo' => ['https://example.org/packages.json', $sourceMirrors('https://a.example.org/%normalizedUrl%.git', 'file:///srv/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git'), true],
            'local source mirror last from http repo' => ['https://example.org/packages.json', $sourceMirrors('https://a.example.org/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git', 'file:///srv/%normalizedUrl%.git'), true],
            'local dist mirror through empty reference from http repo' => ['https://example.org/packages.json', $distMirrors('%reference%/srv/foo.zip'), true],
            'local dist url through empty reference from http repo' => ['https://example.org/packages.json', $dist('zip', '%reference%/srv/foo.zip'), true],
            'local source mirror through type from http repo' => ['https://example.org/packages.json', $sourceMirrors('%type%/foo.git'), true],
            'remote source mirrors from http repo' => ['https://example.org/packages.json', $sourceMirrors('https://a.example.org/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git'), false],
            'local source mirrors from local repo' => ['file:///srv/repo/packages.json', $sourceMirrors('file:///srv/%normalizedUrl%.git', 'https://a.example.org/%normalizedUrl%.git'), false],
            'local dist url through version from http repo' => ['https://example.org/packages.json', static function (Package $package): void {
                $package->replaceVersion('https:', '1.0.0');
                $package->setDistType('zip');
                $package->setDistUrl('%version%/../../srv/foo.zip');
            }, true],
            'local dist mirror hidden by reference from http repo' => ['https://example.org/packages.json', static function (Package $package): void {
                $package->setDistType('zip');
                $package->setDistUrl('https://example.org/foo.zip');
                $package->setDistReference('abc');
                $package->setDistMirrors([['url' => '%reference%file:///srv/foo.zip', 'preferred' => true]]);
            }, true],
            'stream wrapper dist from http repo' => ['https://example.org/packages.json', $dist('zip', 'compress.zlib:///srv/foo.zip'), true],
            'unknown scheme dist from http repo' => ['https://example.org/packages.json', $dist('zip', 'foo://bar/../../srv/foo.zip'), true],
            'incomplete scheme dist from http repo' => ['https://example.org/packages.json', $dist('zip', 'https:/../srv/foo.zip'), true],
            'dist with leading space from http repo' => ['https://example.org/packages.json', $dist('zip', ' https://example.org/../../srv/foo.zip'), true],
            'stream wrapper dist mirror from http repo' => ['https://example.org/packages.json', $distMirrors('phar:///srv/foo.phar/foo.zip'), true],
            'bare filename dist from http repo' => ['https://example.org/packages.json', $dist('zip', 'auth.json'), true],
            'parent dir source from http repo' => ['https://example.org/packages.json', $source('..'), true],
            'bare dirname source from http repo' => ['https://example.org/packages.json', $source('foo'), true],
            'special char relative source from http repo' => ['https://example.org/packages.json', $source('@a/b:c'), true],
            'drive letter source from http repo' => ['https://example.org/packages.json', $source('C:foo'), true],
            'hg bundle source from http repo' => ['https://example.org/packages.json', $source('bundle:foo.hg', 'hg'), true],
            'unknown scheme fossil source from http repo' => ['https://example.org/packages.json', $source('foo:/../srv/foo.fossil', 'fossil'), true],
            'hg source from http repo' => ['https://example.org/packages.json', $source('https://example.org/foo', 'hg'), false],
            'local source mirror through placeholder prefix from http repo' => ['https://example.org/packages.json', $sourceMirrors('%type%:foo'), true],
            'remote dist with placeholders from http repo' => ['https://example.org/packages.json', $dist('zip', 'https://example.org/%package%/%version%-%reference%.%type%'), false],
            'ftp dist from http repo' => ['https://example.org/packages.json', $dist('zip', 'ftp://example.org/foo.zip'), false],
            'ssh source from http repo' => ['https://example.org/packages.json', $source('ssh://git@example.org:22/foo/bar.git'), false],
            'svn+ssh source from http repo' => ['https://example.org/packages.json', $source('svn+ssh://example.org/foo', 'svn'), false],
            'scp-like source without user from http repo' => ['https://example.org/packages.json', $source('example.org:foo/bar.git'), false],
            'ipv6 scp-like source from http repo' => ['https://example.org/packages.json', $source('[::1]:foo/bar.git'), false],
            'perforce source from http repo' => ['https://example.org/packages.json', $source('perforce.example.org:1666', 'perforce'), false],
            'ftps dist from http repo' => ['https://example.org/packages.json', $dist('zip', 'ftps://example.org/foo.zip'), true],
            'perforce port only source from http repo' => ['https://example.org/packages.json', $source('1666', 'perforce'), false],
            'perforce ssl source from http repo' => ['https://example.org/packages.json', $source('ssl:perforce.example.org:1666', 'perforce'), false],
            'perforce command source from http repo' => ['https://example.org/packages.json', $source('rsh:foo', 'perforce'), true],
            'perforce path source from http repo' => ['https://example.org/packages.json', $source('../foo', 'perforce'), true],
            'git helper with local path source from http repo' => ['https://example.org/packages.json', $source('gcrypt::/srv/foo'), true],
            'git helper with file url source from http repo' => ['https://example.org/packages.json', $source('gcrypt::file:///srv/foo'), true],
            'git ext helper source from http repo' => ['https://example.org/packages.json', $source('ext::foo bar'), true],
            'git ext helper with url source from http repo' => ['https://example.org/packages.json', $source('ext::foo://bar'), true],
            'git fd helper source from http repo' => ['https://example.org/packages.json', $source('fd::3'), true],
            'git helper with remote url source from http repo' => ['https://example.org/packages.json', $source('codecommit::us-east-1://foo'), false],
            'ipv6 scp-like source with user from http repo' => ['https://example.org/packages.json', $source('git@[::1]:foo/bar.git'), false],
            'git helper with local scheme source from http repo' => ['https://example.org/packages.json', $source('hg::static-file:///srv/foo'), true],
            'git helper with other remote url source from http repo' => ['https://example.org/packages.json', $source('gcrypt::https://example.org/foo'), true],
            'git ext scheme source from http repo' => ['https://example.org/packages.json', $source('ext://foo bar'), true],
            'git fd scheme source from http repo' => ['https://example.org/packages.json', $source('fd://3'), true],
            'git unknown scheme source from http repo' => ['https://example.org/packages.json', $source('foo://example.org/bar'), true],
            'git codecommit source from http repo' => ['https://example.org/packages.json', $source('codecommit://foo'), false],
            'git protocol source from http repo' => ['https://example.org/packages.json', $source('git://example.org/foo.git'), false],
            'git+ssh source from http repo' => ['https://example.org/packages.json', $source('git+ssh://git@example.org/foo.git'), false],
            'scp-like source with absolute path from http repo' => ['https://example.org/packages.json', $source('git@example.org:/srv/foo.git'), false],
            'hg source with svn scheme from http repo' => ['https://example.org/packages.json', $source('svn+foo://x/../../srv/foo', 'hg'), true],
            'hg source with uppercase scheme from http repo' => ['https://example.org/packages.json', $source('HTTPS://x/../../srv/foo', 'hg'), true],
            'hg source with unsupported static-https scheme from http repo' => ['https://example.org/packages.json', $source('static-https://x/../../srv/foo', 'hg'), true],
            'hg ssh source from http repo' => ['https://example.org/packages.json', $source('ssh://hg@example.org/foo', 'hg'), false],
            'hg static-http source from http repo' => ['https://example.org/packages.json', $source('static-http://example.org/foo', 'hg'), false],
            'svn source from http repo' => ['https://example.org/packages.json', $source('svn://example.org/foo', 'svn'), false],
            'svn source with ssh scheme from http repo' => ['https://example.org/packages.json', $source('ssh://example.org/foo', 'svn'), true],
            'fossil source from http repo' => ['https://example.org/packages.json', $source('https://example.org/foo', 'fossil'), false],
            'fossil source with svn scheme from http repo' => ['https://example.org/packages.json', $source('svn://x/../../srv/foo', 'fossil'), true],
            'custom type source from http repo' => ['https://example.org/packages.json', $source('https://example.org/foo', 'custom'), false],
            'custom type local source from http repo' => ['https://example.org/packages.json', $source('../foo', 'custom'), true],
            'remote urls from http repo' => ['https://example.org/packages.json', $source('git@example.org:foo/bar.git'), false],
            'path dist from local repo' => ['file:///srv/repo/packages.json', $dist('path', '/srv/foo'), false],
            'file dist from local repo' => ['file:///srv/repo/packages.json', $dist('zip', 'file:///srv/foo.zip'), false],
        ];
    }
}
