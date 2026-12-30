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

use Composer\IO\NullIO;
use Composer\Package\BasePackage;
use Composer\Package\Package;
use Composer\Json\JsonFile;
use Composer\Repository\ComposerRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\Mock\HttpDownloaderMock;
use Composer\Test\TestCase;
use Composer\Util\Http\Response;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Version\VersionParser;

class ComposerRepositoryTest extends TestCase
{
    /**
     * @dataProvider loadDataProvider
     *
     * @param mixed[]              $expected
     * @param array<string, mixed> $repoPackages
     */
    public function testLoadData(array $expected, array $repoPackages)
    {
        $repoConfig = array(
            'url' => 'http://example.org',
        );

        $repository = $this->getMockBuilder('Composer\Repository\ComposerRepository')
            ->setMethods(array('loadRootServerFile', 'createPackages'))
            ->setConstructorArgs(array(
                $repoConfig,
                new NullIO,
                FactoryMock::createConfig(),
                $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
                $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock(),
            ))
            ->getMock();

        $repository
            ->expects($this->exactly(2))
            ->method('loadRootServerFile')
            ->will($this->returnValue($repoPackages));

        $stubs = array();
        foreach ($expected as $at => $arg) {
            $stubs[] = $this->getPackage('stub/stub', '1.0.0');
        }

        $repository
            ->expects($this->at(2))
            ->method('createPackages')
            ->with($this->identicalTo($expected), $this->equalTo('root file (http://example.org/packages.json)'))
            ->will($this->returnValue($stubs));

        // Triggers initialization
        $packages = $repository->getPackages();

        // Final sanity check, ensure the correct number of packages were added.
        $this->assertCount(count($expected), $packages);
    }

    public function loadDataProvider()
    {
        return array(
            // Old repository format
            array(
                array(
                    array('name' => 'foo/bar', 'version' => '1.0.0'),
                ),
                array('foo/bar' => array(
                    'name' => 'foo/bar',
                    'versions' => array(
                        '1.0.0' => array('name' => 'foo/bar', 'version' => '1.0.0'),
                    ),
                )),
            ),
            // New repository format
            array(
                array(
                    array('name' => 'bar/foo', 'version' => '3.14'),
                    array('name' => 'bar/foo', 'version' => '3.145'),
                ),
                array('packages' => array(
                    'bar/foo' => array(
                        '3.14' => array('name' => 'bar/foo', 'version' => '3.14'),
                        '3.145' => array('name' => 'bar/foo', 'version' => '3.145'),
                    ),
                )),
            ),
        );
    }

    public function testWhatProvides()
    {
        $repo = $this->getMockBuilder('Composer\Repository\ComposerRepository')
            ->setConstructorArgs(array(
                array('url' => 'https://dummy.test.link'),
                new NullIO,
                FactoryMock::createConfig(),
                $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
                $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock(),
            ))
            ->setMethods(array('fetchFile'))
            ->getMock();

        $cache = $this->getMockBuilder('Composer\Cache')->disableOriginalConstructor()->getMock();
        $cache->expects($this->any())
            ->method('sha256')
            ->will($this->returnValue(false));

        $properties = array(
            'cache' => $cache,
            'loader' => new ArrayLoader(),
            'providerListing' => array('a' => array('sha256' => 'xxx')),
            'providersUrl' => 'https://dummy.test.link/to/%package%/file',
        );

        foreach ($properties as $property => $value) {
            $ref = new \ReflectionProperty($repo, $property);
            $ref->setAccessible(true);
            $ref->setValue($repo, $value);
        }

        $repo->expects($this->any())
            ->method('fetchFile')
            ->will($this->returnValue(array(
                'packages' => array(
                    array(array(
                        'uid' => 1,
                        'name' => 'a',
                        'version' => 'dev-master',
                        'extra' => array('branch-alias' => array('dev-master' => '1.0.x-dev')),
                    )),
                    array(array(
                        'uid' => 2,
                        'name' => 'a',
                        'version' => 'dev-develop',
                        'extra' => array('branch-alias' => array('dev-develop' => '1.1.x-dev')),
                    )),
                    array(array(
                        'uid' => 3,
                        'name' => 'a',
                        'version' => '0.6',
                    )),
                ),
            )));

        $versionParser = new VersionParser();
        $reflMethod = new \ReflectionMethod($repo, 'whatProvides');
        $reflMethod->setAccessible(true);
        $packages = $reflMethod->invoke($repo, 'a');

        $this->assertCount(5, $packages);
        $this->assertEquals(array('1', '1-alias', '2', '2-alias', '3'), array_keys($packages));
        $this->assertSame($packages['2'], $packages['2-alias']->getAliasOf());
    }

    public function testSearchWithType()
    {
        $repoConfig = array(
            'url' => 'http://example.org',
        );

        $result = array(
            'results' => array(
                array(
                    'name' => 'foo',
                    'description' => null,
                ),
            ),
        );

        $httpDownloader = new HttpDownloaderMock(array(
            'http://example.org/packages.json' => JsonFile::encode(array('search' => '/search.json?q=%query%&type=%type%')),
            'http://example.org/search.json?q=foo&type=composer-plugin' => JsonFile::encode($result),
            'http://example.org/search.json?q=foo&type=library' => JsonFile::encode(array()),
        ));
        $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')
            ->disableOriginalConstructor()
            ->getMock();

        $repository = new ComposerRepository($repoConfig, new NullIO, FactoryMock::createConfig(), $httpDownloader, $eventDispatcher);

        $this->assertSame(
            array(array('name' => 'foo', 'description' => null)),
            $repository->search('foo', RepositoryInterface::SEARCH_FULLTEXT, 'composer-plugin')
        );

        $this->assertEmpty(
            $repository->search('foo', RepositoryInterface::SEARCH_FULLTEXT, 'library')
        );
    }

    public function testSearchWithSpecialChars()
    {
        $repoConfig = array(
            'url' => 'http://example.org',
        );

        $result = array(
            'results' => array(
                array(
                    'name' => 'foo',
                    'description' => null,
                ),
            ),
        );

        $httpDownloader = new HttpDownloaderMock(array(
            'http://example.org/packages.json' => JsonFile::encode(array('search' => '/search.json?q=%query%&type=%type%')),
            'http://example.org/search.json?q=foo+bar&type=' => JsonFile::encode(array()),
        ));
        $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')
            ->disableOriginalConstructor()
            ->getMock();

        $repository = new ComposerRepository($repoConfig, new NullIO, FactoryMock::createConfig(), $httpDownloader, $eventDispatcher);

        $this->assertEmpty(
            $repository->search('foo bar', RepositoryInterface::SEARCH_FULLTEXT)
        );
    }

    public function testSearchWithAbandonedPackages()
    {
        $repoConfig = array(
            'url' => 'http://2.example.org',
        );

        $result = array(
            'results' => array(
                array(
                    'name' => 'foo1',
                    'description' => null,
                    'abandoned' => true,
                ),
                array(
                    'name' => 'foo2',
                    'description' => null,
                    'abandoned' => 'bar',
                ),
            ),
        );

        $httpDownloader = new HttpDownloaderMock(array(
            'http://2.example.org/packages.json' => JsonFile::encode(array('search' => '/search.json?q=%query%')),
            'http://2.example.org/search.json?q=foo' => JsonFile::encode($result),
        ));
        $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')
            ->disableOriginalConstructor()
            ->getMock();

        $repository = new ComposerRepository($repoConfig, new NullIO, FactoryMock::createConfig(), $httpDownloader, $eventDispatcher);

        $this->assertSame(
            array(
                array('name' => 'foo1', 'description' => null, 'abandoned' => true),
                array('name' => 'foo2', 'description' => null, 'abandoned' => 'bar'),
            ),
            $repository->search('foo')
        );
    }

    /**
     * @dataProvider provideCanonicalizeUrlTestCases
     *
     * @param string $expected
     * @param string $url
     * @param string $repositoryUrl
     */
    public function testCanonicalizeUrl($expected, $url, $repositoryUrl)
    {
        $repository = new ComposerRepository(
            array('url' => $repositoryUrl),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock()
        );

        $object = new \ReflectionObject($repository);

        $method = $object->getMethod('canonicalizeUrl');
        $method->setAccessible(true);

        // ComposerRepository::__construct ensures that the repository URL has a
        // protocol, so reset it here in order to test all cases.
        $property = $object->getProperty('url');
        $property->setAccessible(true);
        $property->setValue($repository, $repositoryUrl);

        $this->assertSame($expected, $method->invoke($repository, $url));
    }

    public function provideCanonicalizeUrlTestCases()
    {
        return array(
            array(
                'https://example.org/path/to/file',
                '/path/to/file',
                'https://example.org',
            ),
            array(
                'https://example.org/canonic_url',
                'https://example.org/canonic_url',
                'https://should-not-see-me.test',
            ),
            array(
                'file:///path/to/repository/file',
                '/path/to/repository/file',
                'file:///path/to/repository',
            ),
            array(
                // Assert that the repository URL is returned unchanged if it is
                // not a URL.
                // (Backward compatibility test)
                'invalid_repo_url',
                '/path/to/file',
                'invalid_repo_url',
            ),
            array(
                // Assert that URLs can contain sequences resembling pattern
                // references as understood by preg_replace() without messing up
                // the result.
                // (Regression test)
                'https://example.org/path/to/unusual_$0_filename',
                '/path/to/unusual_$0_filename',
                'https://example.org',
            ),
        );
    }

    /**
     * @dataProvider provideTransportOptionsDistUrls
     *
     * @param string $repositoryUrl
     * @param string $distUrl
     * @param bool   $expected
     */
    public function testTransportOptionsOnlyApplyToDistUrlsUnderTheRepositoryUrl($repositoryUrl, $distUrl, $expected)
    {
        $options = array('http' => array('header' => array('Authorization: Bearer secret')));
        $repository = new ComposerRepository(
            array('url' => $repositoryUrl, 'options' => $options),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );

        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl($distUrl);

        $method = new \ReflectionMethod($repository, 'configurePackageTransportOptions');
        $method->setAccessible(true);
        $method->invoke($repository, $package);

        $this->assertSame($expected, $repository->isOwnDistUrl($package));
        $this->assertSame($expected ? $options : array(), $package->getTransportOptions());
    }

    public function provideTransportOptionsDistUrls()
    {
        return array(
            array('https://example.org/packages.json', 'https://example.org/dists/foo.zip', true),
            array('https://example.org/packages.json', 'https://example.org?file=foo.zip', true),
            array('https://example.org/packages.json', 'https://example.org', true),
            array('https://example.org/repo/packages.json', 'https://example.org/repo/dists/foo.zip', true),
            array('https://example.org/packages.json', 'https://example.org.evil.com/foo.zip', false),
            array('https://example.org/packages.json', 'https://example.organization/foo.zip', false),
            array('https://example.org/packages.json', 'https://example.org@evil.com/foo.zip', false),
            array('https://example.org/packages.json', 'https://example.org:secret@evil.com/foo.zip', false),
            array('https://example.org/repo/packages.json', 'https://example.org/repository/foo.zip', false),
            array('https://example.org/packages.json', 'https://evil.com/foo.zip', false),
        );
    }

    public function testIsOwnDistUrlIgnoresMirrors()
    {
        $options = array('http' => array('header' => array('Authorization: Bearer secret')));
        $repository = new ComposerRepository(
            array('url' => 'https://example.org/packages.json', 'options' => $options),
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );

        // the canonical dist URL is on another host; only a mirror (which may come from untrusted
        // lock/installed data) points under the repository URL
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('https://evil.com/foo.zip');
        $package->setDistMirrors(array(array('url' => 'https://example.org/dists/foo.zip', 'preferred' => true)));

        $this->assertFalse($repository->isOwnDistUrl($package), 'a mirror must not make the repository claim ownership of the dist URL');
    }

    public function testGetProviderNamesWillReturnPartialPackageNames()
    {
        $httpDownloader = new HttpDownloaderMock(array(
            'http://example.org/packages.json' => JsonFile::encode(array(
                'providers-lazy-url' => '/foo/p/%package%.json',
                'packages' => array('foo/bar' => array(
                    'dev-branch' => array('name' => 'foo/bar'),
                    'v1.0.0' => array('name' => 'foo/bar'),
                )),
            )),
        ));

        $repository = new ComposerRepository(
            array('url' => 'http://example.org/packages.json'),
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $this->assertEquals(array('foo/bar'), $repository->getPackageNames());
    }

    public function testFindPackageWithPartialPackagesWithoutUid()
    {
        $httpDownloader = new HttpDownloaderMock(array(
            'http://example.org/packages.json' => JsonFile::encode(array(
                'metadata-url' => '/p2/%package%.json',
                'packages' => array('fbi-gov/x-files' => array(
                    'dev-main' => array('name' => 'fbi-gov/x-files', 'version' => 'dev-main', 'extra' => array('branch-alias' => array('dev-main' => '1.x-dev'))),
                    '1.0.0' => array('name' => 'fbi-gov/x-files', 'version' => '1.0.0'),
                    '1.1.0' => array('name' => 'fbi-gov/x-files', 'version' => '1.1.0'),
                )),
            )),
        ));

        $repository = new ComposerRepository(
            array('url' => 'http://example.org/packages.json'),
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $package = $repository->findPackage('fbi-gov/x-files', '1.0.0');
        $this->assertNotNull($package);
        $this->assertSame('1.0.0.0', $package->getVersion());
        // 3 versions + the dev-main alias
        $this->assertCount(4, $repository->findPackages('fbi-gov/x-files'));
    }

    public function testLoadPackagesIgnoresEntriesNamedAfterAnotherPackage()
    {
        $responses = array(
            'http://example.org/packages.json' => array('metadata-url' => '/p2/%package%.json'),
            'http://example.org/p2/foo/bar.json' => array(
                'minified' => 'composer/2.0',
                'packages' => array('foo/bar' => array(
                    array('name' => 'Foo/Bar', 'version' => '1.2.0'),
                    array('version' => '1.1.0'),
                    array('name' => 'other/lib', 'version' => '1.9.0'),
                    array('version' => '1.8.0'),
                )),
            ),
            'http://example.org/p2/foo/bar~dev.json' => array(
                'packages' => array('foo/bar' => array(
                    array('name' => 'foo/bar', 'version' => 'dev-main'),
                    array('name' => 'other/lib', 'version' => 'dev-main'),
                )),
            ),
        );
        $respond = function ($url) use ($responses) {
            return new Response(array('url' => $url), 200, array(), JsonFile::encode($responses[$url]));
        };

        $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
        $httpDownloader->expects($this->any())
            ->method('get')
            ->will($this->returnCallback($respond));
        $httpDownloader->expects($this->any())
            ->method('add')
            ->will($this->returnCallback(function ($url) use ($respond) {
                return \React\Promise\resolve($respond($url));
            }));

        $repository = new ComposerRepository(
            array('url' => 'http://example.org/packages.json'),
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $result = $repository->loadPackages(array('foo/bar' => null), BasePackage::$stabilities, array());

        $packages = array();
        foreach ($result['packages'] as $package) {
            $packages[] = $package->getName().' '.$package->getPrettyVersion();
        }

        $this->assertSame(array('foo/bar'), $result['namesFound']);
        $this->assertSame(array('foo/bar 1.2.0', 'foo/bar 1.1.0', 'foo/bar dev-main'), $packages);
    }
}
