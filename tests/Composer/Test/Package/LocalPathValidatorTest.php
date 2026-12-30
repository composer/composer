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

namespace Composer\Test\Package;

use Composer\IO\NullIO;
use Composer\Package\AliasPackage;
use Composer\Package\LocalPathValidator;
use Composer\Package\Package;
use Composer\Repository\ComposerRepository;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;

class LocalPathValidatorTest extends TestCase
{
    /**
     * @dataProvider provideLocalPathPackages
     *
     * @param string $repositoryUrl
     * @param array<string, mixed> $data
     * @param bool $expectError
     */
    public function testValidate($repositoryUrl, array $data, $expectError)
    {
        $repository = new ComposerRepository(
            array('url' => $repositoryUrl),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );

        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        if (isset($data['dist'])) {
            $package->setDistType($data['dist'][0]);
            $package->setDistUrl($data['dist'][1]);
        }
        if (isset($data['source'])) {
            $package->setSourceType(isset($data['source-type']) ? $data['source-type'] : 'git');
            $package->setSourceUrl($data['source']);
            $package->setSourceReference('abc');
        }
        if (isset($data['dist-reference'])) {
            $package->setDistReference($data['dist-reference']);
        }
        if (isset($data['version'])) {
            $package->replaceVersion($data['version'], '1.0.0');
        }
        $mirrors = array('source-mirrors' => array(), 'dist-mirrors' => array());
        foreach ($mirrors as $key => $value) {
            foreach (isset($data[$key]) ? $data[$key] : array() as $url) {
                $mirrors[$key][] = array('url' => $url, 'preferred' => true);
            }
        }
        $package->setSourceMirrors($mirrors['source-mirrors']);
        $package->setDistMirrors($mirrors['dist-mirrors']);
        $package->setRepository($repository);

        $e = null;
        try {
            LocalPathValidator::validate($package);
        } catch (\Composer\Exception\SecurityException $e) {
        }

        $this->assertSame($expectError, $e !== null);
    }

    public function testValidateHidesCredentials()
    {
        $repository = new ComposerRepository(
            array('url' => 'https://example.org/packages.json'),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('s3://key:secret@bucket/foo.zip');
        $package->setRepository($repository);

        $this->setExpectedException('Composer\Exception\SecurityException', 's3://key:***@bucket/foo.zip');
        LocalPathValidator::validate($package);
    }

    public function testValidateChecksAliasedPackage()
    {
        $repository = new ComposerRepository(
            array('url' => 'https://example.org/packages.json'),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('file:///srv/foo.zip');
        $package->setRepository($repository);

        $this->setExpectedException('Composer\Exception\SecurityException', 'file:///srv/foo.zip');
        LocalPathValidator::validate(new AliasPackage($package, '1.0.9999999.9999999-dev', '1.0.x-dev'));
    }

    public function provideLocalPathPackages()
    {
        return array(
            'path dist from http repo' => array('https://example.org/packages.json', array('dist' => array('path', '/srv/foo')), true),
            'uppercase path dist from http repo' => array('https://example.org/packages.json', array('dist' => array('PATH', '/srv/foo')), true),
            'file dist from http repo' => array('http://example.org/packages.json', array('dist' => array('zip', 'FILE:///srv/foo.zip')), true),
            'bare path dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', '/srv/foo.zip')), true),
            'file source from http repo' => array('https://example.org/packages.json', array('source' => 'file:///srv/foo.git'), true),
            'relative source from http repo' => array('https://example.org/packages.json', array('source' => '../foo'), true),
            'local dist mirror only from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('file:///srv/%package%.zip')), true),
            'local dist mirror first from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('file:///srv/%package%.zip', 'https://a.example.org/%package%.zip', 'https://b.example.org/%package%.zip')), true),
            'local dist mirror in the middle from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('https://a.example.org/%package%.zip', 'file:///srv/%package%.zip', 'https://b.example.org/%package%.zip')), true),
            'local dist mirror last from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('https://a.example.org/%package%.zip', 'https://b.example.org/%package%.zip', 'file:///srv/%package%.zip')), true),
            'remote dist mirrors from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('https://a.example.org/%package%.zip', 'https://b.example.org/%package%.zip')), false),
            'local dist mirrors from local repo' => array('file:///srv/repo/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('file:///srv/%package%.zip', 'https://a.example.org/%package%.zip')), false),
            'local source mirror only from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('file:///srv/%normalizedUrl%.git')), true),
            'local source mirror first from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('file:///srv/%normalizedUrl%.git', 'https://a.example.org/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git')), true),
            'local source mirror in the middle from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('https://a.example.org/%normalizedUrl%.git', 'file:///srv/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git')), true),
            'local source mirror last from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('https://a.example.org/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git', 'file:///srv/%normalizedUrl%.git')), true),
            'remote source mirrors from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('https://a.example.org/%normalizedUrl%.git', 'https://b.example.org/%normalizedUrl%.git')), false),
            'local source mirrors from local repo' => array('file:///srv/repo/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('file:///srv/%normalizedUrl%.git', 'https://a.example.org/%normalizedUrl%.git')), false),
            'local dist mirror through empty reference from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('%reference%/srv/foo.zip')), true),
            'local dist url through empty reference from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', '%reference%/srv/foo.zip')), true),
            'local source mirror through type from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('%type%/foo.git')), true),
            'local dist url through version from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', '%version%/../../srv/foo.zip'), 'version' => 'https:'), true),
            'local dist mirror hidden by reference from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('%reference%file:///srv/foo.zip'), 'dist-reference' => 'abc'), true),
            'stream wrapper dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'compress.zlib:///srv/foo.zip')), true),
            'unknown scheme dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'foo://bar/../../srv/foo.zip')), true),
            'incomplete scheme dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https:/../srv/foo.zip')), true),
            'dist with leading space from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', ' https://example.org/../../srv/foo.zip')), true),
            'stream wrapper dist mirror from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/foo.zip'), 'dist-mirrors' => array('phar:///srv/foo.phar/foo.zip')), true),
            'bare filename dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'auth.json')), true),
            'parent dir source from http repo' => array('https://example.org/packages.json', array('source' => '..'), true),
            'bare dirname source from http repo' => array('https://example.org/packages.json', array('source' => 'foo'), true),
            'special char relative source from http repo' => array('https://example.org/packages.json', array('source' => '@a/b:c'), true),
            'drive letter source from http repo' => array('https://example.org/packages.json', array('source' => 'C:foo'), true),
            'hg bundle source from http repo' => array('https://example.org/packages.json', array('source' => 'bundle:foo.hg', 'source-type' => 'hg'), true),
            'unknown scheme fossil source from http repo' => array('https://example.org/packages.json', array('source' => 'foo:/../srv/foo.fossil', 'source-type' => 'fossil'), true),
            'hg source from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo', 'source-type' => 'hg'), false),
            'local source mirror through placeholder prefix from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo.git', 'source-mirrors' => array('%type%:foo')), true),
            'remote dist with placeholders from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'https://example.org/%package%/%version%-%reference%.%type%')), false),
            'ftp dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'ftp://example.org/foo.zip')), false),
            'ssh source from http repo' => array('https://example.org/packages.json', array('source' => 'ssh://git@example.org:22/foo/bar.git'), false),
            'svn+ssh source from http repo' => array('https://example.org/packages.json', array('source' => 'svn+ssh://example.org/foo', 'source-type' => 'svn'), false),
            'scp-like source without user from http repo' => array('https://example.org/packages.json', array('source' => 'example.org:foo/bar.git'), false),
            'ipv6 scp-like source from http repo' => array('https://example.org/packages.json', array('source' => '[::1]:foo/bar.git'), false),
            'perforce source from http repo' => array('https://example.org/packages.json', array('source' => 'perforce.example.org:1666', 'source-type' => 'perforce'), false),
            'ftps dist from http repo' => array('https://example.org/packages.json', array('dist' => array('zip', 'ftps://example.org/foo.zip')), true),
            'perforce port only source from http repo' => array('https://example.org/packages.json', array('source' => '1666', 'source-type' => 'perforce'), false),
            'perforce ssl source from http repo' => array('https://example.org/packages.json', array('source' => 'ssl:perforce.example.org:1666', 'source-type' => 'perforce'), false),
            'perforce command source from http repo' => array('https://example.org/packages.json', array('source' => 'rsh:foo', 'source-type' => 'perforce'), true),
            'perforce path source from http repo' => array('https://example.org/packages.json', array('source' => '../foo', 'source-type' => 'perforce'), true),
            'git helper with local path source from http repo' => array('https://example.org/packages.json', array('source' => 'gcrypt::/srv/foo'), true),
            'git helper with file url source from http repo' => array('https://example.org/packages.json', array('source' => 'gcrypt::file:///srv/foo'), true),
            'git ext helper source from http repo' => array('https://example.org/packages.json', array('source' => 'ext::foo bar'), true),
            'git ext helper with url source from http repo' => array('https://example.org/packages.json', array('source' => 'ext::foo://bar'), true),
            'git fd helper source from http repo' => array('https://example.org/packages.json', array('source' => 'fd::3'), true),
            'git helper with remote url source from http repo' => array('https://example.org/packages.json', array('source' => 'codecommit::us-east-1://foo'), false),
            'ipv6 scp-like source with user from http repo' => array('https://example.org/packages.json', array('source' => 'git@[::1]:foo/bar.git'), false),
            'git helper with local scheme source from http repo' => array('https://example.org/packages.json', array('source' => 'hg::static-file:///srv/foo'), true),
            'git helper with other remote url source from http repo' => array('https://example.org/packages.json', array('source' => 'gcrypt::https://example.org/foo'), true),
            'git ext scheme source from http repo' => array('https://example.org/packages.json', array('source' => 'ext://foo bar'), true),
            'git fd scheme source from http repo' => array('https://example.org/packages.json', array('source' => 'fd://3'), true),
            'git unknown scheme source from http repo' => array('https://example.org/packages.json', array('source' => 'foo://example.org/bar'), true),
            'git codecommit source from http repo' => array('https://example.org/packages.json', array('source' => 'codecommit://foo'), false),
            'git protocol source from http repo' => array('https://example.org/packages.json', array('source' => 'git://example.org/foo.git'), false),
            'git+ssh source from http repo' => array('https://example.org/packages.json', array('source' => 'git+ssh://git@example.org/foo.git'), false),
            'scp-like source with absolute path from http repo' => array('https://example.org/packages.json', array('source' => 'git@example.org:/srv/foo.git'), false),
            'hg source with svn scheme from http repo' => array('https://example.org/packages.json', array('source' => 'svn+foo://x/../../srv/foo', 'source-type' => 'hg'), true),
            'hg source with uppercase scheme from http repo' => array('https://example.org/packages.json', array('source' => 'HTTPS://x/../../srv/foo', 'source-type' => 'hg'), true),
            'hg source with unsupported static-https scheme from http repo' => array('https://example.org/packages.json', array('source' => 'static-https://x/../../srv/foo', 'source-type' => 'hg'), true),
            'hg ssh source from http repo' => array('https://example.org/packages.json', array('source' => 'ssh://hg@example.org/foo', 'source-type' => 'hg'), false),
            'hg static-http source from http repo' => array('https://example.org/packages.json', array('source' => 'static-http://example.org/foo', 'source-type' => 'hg'), false),
            'svn source from http repo' => array('https://example.org/packages.json', array('source' => 'svn://example.org/foo', 'source-type' => 'svn'), false),
            'svn source with ssh scheme from http repo' => array('https://example.org/packages.json', array('source' => 'ssh://example.org/foo', 'source-type' => 'svn'), true),
            'fossil source from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo', 'source-type' => 'fossil'), false),
            'fossil source with svn scheme from http repo' => array('https://example.org/packages.json', array('source' => 'svn://x/../../srv/foo', 'source-type' => 'fossil'), true),
            'custom type source from http repo' => array('https://example.org/packages.json', array('source' => 'https://example.org/foo', 'source-type' => 'custom'), false),
            'custom type local source from http repo' => array('https://example.org/packages.json', array('source' => '../foo', 'source-type' => 'custom'), true),
            'remote urls from http repo' => array('https://example.org/packages.json', array('source' => 'git@example.org:foo/bar.git'), false),
            'path dist from local repo' => array('file:///srv/repo/packages.json', array('dist' => array('path', '/srv/foo')), false),
            'file dist from local repo' => array('file:///srv/repo/packages.json', array('dist' => array('zip', 'file:///srv/foo.zip')), false),
        );
    }
}
