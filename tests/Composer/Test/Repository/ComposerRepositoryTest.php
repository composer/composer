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

use Composer\Advisory\SecurityAdvisory;
use Composer\Cache;
use Composer\FilterList\FilterListEntry;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Package\Package;
use Composer\Json\JsonFile;
use Composer\Repository\ComposerRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\TestCase;
use Composer\Package\Loader\ArrayLoader;

class ComposerRepositoryTest extends TestCase
{
    /**
     * @dataProvider loadDataProvider
     *
     * @param mixed[]              $expected
     * @param array<string, mixed> $repoPackages
     */
    public function testLoadData(array $expected, array $repoPackages): void
    {
        $repoConfig = [
            'url' => 'http://example.org',
        ];

        $repository = $this->getMockBuilder('Composer\Repository\ComposerRepository')
            ->onlyMethods(['loadRootServerFile'])
            ->setConstructorArgs([
                $repoConfig,
                new NullIO,
                FactoryMock::createConfig(),
                $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
                $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock(),
            ])
            ->getMock();

        $repository
            ->expects($this->exactly(2))
            ->method('loadRootServerFile')
            ->will($this->returnValue($repoPackages));

        // Triggers initialization
        $packages = $repository->getPackages();

        // Final sanity check, ensure the correct number of packages were added.
        self::assertCount(count($expected), $packages);

        foreach ($expected as $index => $pkg) {
            self::assertSame($pkg['name'].' '.$pkg['version'], $packages[$index]->getName().' '.$packages[$index]->getPrettyVersion());
        }
    }

    public static function loadDataProvider(): array
    {
        return [
            // Old repository format
            [
                [
                    ['name' => 'foo/bar', 'version' => '1.0.0'],
                ],
                ['foo/bar' => [
                    'name' => 'foo/bar',
                    'versions' => [
                        '1.0.0' => ['name' => 'foo/bar', 'version' => '1.0.0'],
                    ],
                ]],
            ],
            // New repository format
            [
                [
                    ['name' => 'bar/foo', 'version' => '3.14'],
                    ['name' => 'bar/foo', 'version' => '3.145'],
                ],
                ['packages' => [
                    'bar/foo' => [
                        '3.14' => ['name' => 'bar/foo', 'version' => '3.14'],
                        '3.145' => ['name' => 'bar/foo', 'version' => '3.145'],
                    ],
                ]],
            ],
            // New repository format but without versions as keys should also be supported
            [
                [
                    ['name' => 'bar/foo', 'version' => '3.14'],
                    ['name' => 'bar/foo', 'version' => '3.145'],
                ],
                ['packages' => [
                    'bar/foo' => [
                        ['name' => 'bar/foo', 'version' => '3.14'],
                        ['name' => 'bar/foo', 'version' => '3.145'],
                    ],
                ]],
            ],
        ];
    }

    public function testWhatProvides(): void
    {
        $repo = $this->getMockBuilder('Composer\Repository\ComposerRepository')
            ->setConstructorArgs([
                ['url' => 'https://dummy.test.link'],
                new NullIO,
                FactoryMock::createConfig(),
                $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
                $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock(),
            ])
            ->onlyMethods(['fetchFile'])
            ->getMock();

        $cache = $this->getMockBuilder('Composer\Cache')->disableOriginalConstructor()->getMock();
        $cache->expects($this->any())
            ->method('sha256')
            ->will($this->returnValue(false));

        $properties = [
            'cache' => $cache,
            'loader' => new ArrayLoader(),
            'providerListing' => ['a' => ['sha256' => 'xxx']],
            'providersUrl' => 'https://dummy.test.link/to/%package%/file',
        ];

        foreach ($properties as $property => $value) {
            $ref = new \ReflectionProperty($repo, $property);
            if (\PHP_VERSION_ID < 80100) {
                $ref->setAccessible(true);
            }

            $ref->setValue($repo, $value);
        }

        $repo->expects($this->any())
            ->method('fetchFile')
            ->will($this->returnValue([
                'packages' => [
                    [[
                        'uid' => 1,
                        'name' => 'a',
                        'version' => 'dev-master',
                        'extra' => ['branch-alias' => ['dev-master' => '1.0.x-dev']],
                    ]],
                    [[
                        'uid' => 2,
                        'name' => 'a',
                        'version' => 'dev-develop',
                        'extra' => ['branch-alias' => ['dev-develop' => '1.1.x-dev']],
                    ]],
                    [[
                        'uid' => 3,
                        'name' => 'a',
                        'version' => '0.6',
                    ]],
                ],
            ]));

        $reflMethod = new \ReflectionMethod(ComposerRepository::class, 'whatProvides');
        (\PHP_VERSION_ID < 80100) and $reflMethod->setAccessible(true);
        $packages = $reflMethod->invoke($repo, 'a');

        self::assertCount(5, $packages);
        self::assertEquals(['1', '1-alias', '2', '2-alias', '3'], array_keys($packages));
        self::assertSame($packages['2'], $packages['2-alias']->getAliasOf());
    }

    public function testSearchWithType(): void
    {
        $repoConfig = [
            'url' => 'http://example.org',
        ];

        $result = [
            'results' => [
                [
                    'name' => 'foo',
                    'description' => null,
                ],
            ],
        ];

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                ['url' => 'http://example.org/packages.json', 'body' => JsonFile::encode(['search' => '/search.json?q=%query%&type=%type%'])],
                ['url' => 'http://example.org/search.json?q=foo&type=composer-plugin', 'body' => JsonFile::encode($result)],
                ['url' => 'http://example.org/search.json?q=foo&type=library', 'body' => JsonFile::encode([])],
            ],
            true
        );
        $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')
            ->disableOriginalConstructor()
            ->getMock();

        $config = FactoryMock::createConfig();
        $config->merge(['config' => ['cache-read-only' => true]]);
        $repository = new ComposerRepository($repoConfig, new NullIO, $config, $httpDownloader, $eventDispatcher);

        self::assertSame(
            [['name' => 'foo', 'description' => null]],
            $repository->search('foo', RepositoryInterface::SEARCH_FULLTEXT, 'composer-plugin')
        );

        self::assertEmpty(
            $repository->search('foo', RepositoryInterface::SEARCH_FULLTEXT, 'library')
        );
    }

    public function testSearchWithSpecialChars(): void
    {
        $repoConfig = [
            'url' => 'http://example.org',
        ];

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                ['url' => 'http://example.org/packages.json', 'body' => JsonFile::encode(['search' => '/search.json?q=%query%&type=%type%'])],
                ['url' => 'http://example.org/search.json?q=foo+bar&type=', 'body' => JsonFile::encode([])],
            ],
            true
        );
        $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')
            ->disableOriginalConstructor()
            ->getMock();

        $config = FactoryMock::createConfig();
        $config->merge(['config' => ['cache-read-only' => true]]);
        $repository = new ComposerRepository($repoConfig, new NullIO, $config, $httpDownloader, $eventDispatcher);

        self::assertEmpty(
            $repository->search('foo bar', RepositoryInterface::SEARCH_FULLTEXT)
        );
    }

    public function testSearchWithAbandonedPackages(): void
    {
        $repoConfig = [
            'url' => 'http://example.org',
        ];

        $result = [
            'results' => [
                [
                    'name' => 'foo1',
                    'description' => null,
                    'abandoned' => true,
                ],
                [
                    'name' => 'foo2',
                    'description' => null,
                    'abandoned' => 'bar',
                ],
            ],
        ];

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                ['url' => 'http://example.org/packages.json', 'body' => JsonFile::encode(['search' => '/search.json?q=%query%'])],
                ['url' => 'http://example.org/search.json?q=foo', 'body' => JsonFile::encode($result)],
            ],
            true
        );

        $eventDispatcher = $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')
            ->disableOriginalConstructor()
            ->getMock();

        $config = FactoryMock::createConfig();
        $config->merge(['config' => ['cache-read-only' => true]]);
        $repository = new ComposerRepository($repoConfig, new NullIO, $config, $httpDownloader, $eventDispatcher);

        self::assertSame(
            [
                ['name' => 'foo1', 'description' => null, 'abandoned' => true],
                ['name' => 'foo2', 'description' => null, 'abandoned' => 'bar'],
            ],
            $repository->search('foo')
        );
    }

    /**
     * @dataProvider provideCanonicalizeUrlTestCases
     * @param non-empty-string $url
     * @param non-empty-string $repositoryUrl
     */
    public function testCanonicalizeUrl(string $expected, string $url, string $repositoryUrl): void
    {
        $repository = new ComposerRepository(
            ['url' => $repositoryUrl],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock()
        );

        $object = new \ReflectionObject($repository);

        $method = $object->getMethod('canonicalizeUrl');
        (\PHP_VERSION_ID < 80100) and $method->setAccessible(true);

        // ComposerRepository::__construct ensures that the repository URL has a
        // protocol, so reset it here in order to test all cases.
        $property = $object->getProperty('url');
        (\PHP_VERSION_ID < 80100) and $property->setAccessible(true);
        $property->setValue($repository, $repositoryUrl);

        self::assertSame($expected, $method->invoke($repository, $url));
    }

    public static function provideCanonicalizeUrlTestCases(): array
    {
        return [
            [
                'https://example.org/path/to/file',
                '/path/to/file',
                'https://example.org',
            ],
            [
                'https://example.org/canonic_url',
                'https://example.org/canonic_url',
                'https://should-not-see-me.test',
            ],
            [
                'file:///path/to/repository/file',
                '/path/to/repository/file',
                'file:///path/to/repository',
            ],
            [
                // Assert that the repository URL is returned unchanged if it is
                // not a URL.
                // (Backward compatibility test)
                'invalid_repo_url',
                '/path/to/file',
                'invalid_repo_url',
            ],
            [
                // Assert that URLs can contain sequences resembling pattern
                // references as understood by preg_replace() without messing up
                // the result.
                // (Regression test)
                'https://example.org/path/to/unusual_$0_filename',
                '/path/to/unusual_$0_filename',
                'https://example.org',
            ],
        ];
    }

    public function testGetProviderNamesWillReturnPartialPackageNames(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'http://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'providers-lazy-url' => '/foo/p/%package%.json',
                        'packages' => ['foo/bar' => [
                            'dev-branch' => ['name' => 'foo/bar'],
                            'v1.0.0' => ['name' => 'foo/bar'],
                        ]],
                    ]),
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'http://example.org/packages.json'],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        self::assertEquals(['foo/bar'], $repository->getPackageNames());
    }

    public function testFindPackageWithPartialPackagesWithoutUid(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'http://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => '/p2/%package%.json',
                        'packages' => ['fbi-gov/x-files' => [
                            'dev-main' => ['name' => 'fbi-gov/x-files', 'version' => 'dev-main', 'extra' => ['branch-alias' => ['dev-main' => '1.x-dev']]],
                            '1.0.0' => ['name' => 'fbi-gov/x-files', 'version' => '1.0.0'],
                            '1.1.0' => ['name' => 'fbi-gov/x-files', 'version' => '1.1.0'],
                        ]],
                    ]),
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'http://example.org/packages.json'],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $package = $repository->findPackage('fbi-gov/x-files', '1.0.0');
        self::assertNotNull($package);
        self::assertSame('1.0.0.0', $package->getVersion());
        // 3 versions + the dev-main alias
        self::assertCount(4, $repository->findPackages('fbi-gov/x-files'));
    }

    public function testGetSecurityAdvisoriesAssertRepositoryHttpOptionsAreUsed(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'packages' => ['foo/bar' => [
                            'dev-branch' => ['name' => 'foo/bar'],
                            'v1.0.0' => ['name' => 'foo/bar'],
                        ]],
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'security-advisories' => [
                            'api-url' => 'https://example.org/security-advisories',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/security-advisories',
                    'body' => JsonFile::encode(['advisories' => []]),
                    'options' => [
                        'http' => [
                            'verify_peer' => false,
                            'method' => 'POST',
                            'header' => [
                                'Content-type: application/x-www-form-urlencoded',
                            ],
                            'timeout' => 10,
                            'content' => http_build_query(['packages' => ['foo/bar']]),
                        ],
                        'idempotent' => true,
                    ],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        self::assertSame([
            'namesFound' => [],
            'advisories' => [],
        ], $repository->getSecurityAdvisories(['foo/bar' => new Constraint('=', '1.0.0.0')]));
    }

    public function testGetSecurityAdvisoriesAssertRepositoryAdvisoriesIsZeroIndexedArrayWithConsecutiveKeys(): void
    {
        $packageName = 'foo/bar';
        $advisory1 = $this->generateSecurityAdvisory($packageName, 'CVE-1999-1000', '>=1.0.0,<1.1.0');
        $advisory2 = $this->generateSecurityAdvisory($packageName, 'CVE-1999-1000', '>=2.0.0');
        $advisory3 = $this->generateSecurityAdvisory($packageName, 'CVE-1999-1000', '>=1.0.0,<1.1.0');

        $expectedPackageAdvisories = [
            $advisory1,
            $advisory3,
        ];

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'packages' => [
                            $packageName => [
                                'dev-branch' => ['name' => $packageName],
                                'v1.0.0' => ['name' => $packageName],
                            ],
                        ],
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'security-advisories' => [
                            'api-url' => 'https://example.org/security-advisories',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/security-advisories',
                    'body' => JsonFile::encode([
                        'advisories' => [
                            $packageName => [
                                $advisory1,
                                $advisory2,
                                $advisory3,
                            ],
                        ],
                    ]),
                    'options' => [
                        'http' => [
                            'verify_peer' => false,
                            'method' => 'POST',
                            'header' => [
                                'Content-type: application/x-www-form-urlencoded',
                            ],
                            'timeout' => 10,
                            'content' => http_build_query(['packages' => [$packageName]]),
                        ],
                        'idempotent' => true,
                    ],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        [
            'advisories' => $actualAdvisories,
        ] = $repository->getSecurityAdvisories([$packageName => new Constraint('=', '1.0.0.0')]);

        $this->assertIsArray($actualAdvisories);
        $this->assertArrayHasKey($packageName, $actualAdvisories);
        $actualPackageAdvisories = $actualAdvisories[$packageName];
        $this->assertSameSize($expectedPackageAdvisories, $actualPackageAdvisories);
        foreach ($expectedPackageAdvisories as $i => $expectedAdvisory) {
            $this->assertArrayHasKey($i, $actualPackageAdvisories);
            $this->assertSame($expectedAdvisory['advisoryId'], $actualPackageAdvisories[$i]->advisoryId);
        }
    }

    public function testGetSecurityAdvisoriesFallsBackToPartialAdvisoriesWithoutApiUrl(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'packages' => [],
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'available-package-patterns' => ['foo/*'],
                        'security-advisories' => ['metadata' => true],
                    ]),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'body' => JsonFile::encode([
                        'packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]],
                        'security-advisories' => [['advisoryId' => 'ACME-2026-001', 'affectedVersions' => '<1.0.1']],
                        'minified' => 'composer/2.0',
                    ]),
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json'],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $advisories = $repository->getSecurityAdvisories(['foo/bar' => new Constraint('=', '1.0.0.0')], false)['advisories'];

        self::assertCount(1, $advisories['foo/bar']);
        self::assertSame('ACME-2026-001', $advisories['foo/bar'][0]->advisoryId);
        self::assertNotInstanceOf(SecurityAdvisory::class, $advisories['foo/bar'][0]);
    }

    public function testAuditRevalidatesSuffixWithoutMarkingPackageVersionsFresh(): void
    {
        $url = 'https://repo.packagist.org';
        $metadata = $url.'/p2/foo/bar.json';
        $date = 'Wed, 01 Jan 2020 00:00:00 GMT';
        $headers = ['Accept-Encoding: identity', 'Range: bytes=-512'];
        $suffix = ',"security-advisories":[{"advisoryId":"PKSA-test","affectedVersions":"<2"}],"filter":{"malware":[{"constraint":"*","reason":"test","id":"test","url":"https://example.org"}]}}';
        $downloader = $this->getHttpDownloaderMock();
        $downloader->expects([
            ['url' => $url.'/packages.json', 'body' => JsonFile::encode([
                'metadata-url' => $url.'/p2/%package%.json',
                'security-advisories' => ['metadata' => true, 'api-url' => $url.'/api/security-advisories/'],
                'filter' => ['metadata' => true, 'lists' => ['malware' => ['enabled' => true]]],
            ]), 'headers' => ['Last-Modified: '.$date]],
            [
                'url' => $metadata, 'status' => 206, 'options' => ['http' => ['header' => $headers]],
                'headers' => ['Content-Range: bytes 512-1023/1024', 'Last-Modified: '.$date],
                'body' => str_pad($suffix, 512, ' ', STR_PAD_LEFT),
            ],
            [
                'url' => $metadata, 'status' => 304,
                'options' => ['http' => ['header' => array_merge(['If-Modified-Since: '.$date], $headers)]],
            ],
            ['url' => $metadata, 'options' => [], 'body' => '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]}'.$suffix],
        ], true);

        $config = FactoryMock::createConfig();
        $constraints = ['foo/bar' => new Constraint('=', '1.0.0.0')];
        $first = new ComposerRepository(['url' => $url], new NullIO(), $config, $downloader);
        $second = new ComposerRepository(['url' => $url], new NullIO(), $config, $downloader);
        foreach ([$first, $second] as $repo) {
            $result = $repo->getSecurityAdvisories($constraints, true);
            self::assertSame('PKSA-test', $result['advisories']['foo/bar'][0]->advisoryId);
            self::assertCount(1, $repo->getFilter($constraints, ['malware'])['filter']['malware']);
        }

        self::assertCount(1, $second->loadPackages($constraints, ['stable' => 0], [])['packages']);
    }

    /**
     * @dataProvider invalidAuditSuffixes
     */
    public function testAuditRetriesIncompleteSuffix(int $status, string $range, string $body): void
    {
        $url = 'https://repo.packagist.org';
        $downloader = $this->getHttpDownloaderMock();
        $downloader->expects([
            ['url' => $url.'/packages.json', 'body' => JsonFile::encode([
                'metadata-url' => $url.'/p2/%package%.json',
                'security-advisories' => ['metadata' => true, 'api-url' => $url.'/api/security-advisories/'],
            ])],
            ['url' => $url.'/p2/foo/bar.json', 'status' => $status, 'headers' => ['Content-Range: '.$range], 'body' => $body],
            ['url' => $url.'/p2/foo/bar.json', 'options' => [], 'body' => '{"packages":{},"security-advisories":[{"advisoryId":"PKSA-test","affectedVersions":"*"}]}'],
        ], true);
        $repo = new ComposerRepository(['url' => $url], new NullIO(), FactoryMock::createConfig(), $downloader);
        $result = $repo->getSecurityAdvisories(['foo/bar' => new MatchAllConstraint()], true);
        self::assertCount(1, $result['advisories']['foo/bar']);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function invalidAuditSuffixes(): array
    {
        return [
            'range rejected' => [416, 'bytes */100', ''],
            'missing start' => [206, 'bytes 100-101/102', ']}'],
            'missing end' => [206, 'bytes 100-125/200', ',"security-advisories":[]}'],
            'malformed JSON' => [206, 'bytes 100-125/126', ',"security-advisories":[!}'],
        ];
    }

    public function testLargeAuditUsesLargerRangeAndAcceptsFullResponses(): void
    {
        $url = 'https://repo.packagist.org';
        $requests = [['url' => $url.'/packages.json', 'body' => JsonFile::encode([
            'metadata-url' => $url.'/p2/%package%.json',
            'security-advisories' => ['metadata' => true, 'api-url' => $url.'/api/security-advisories/'],
        ])]];
        $constraints = [];
        for ($i = 0; $i < 51; ++$i) {
            $constraints['foo/pkg'.$i] = new MatchAllConstraint();
            $requests[] = [
                'url' => $url.'/p2/foo/pkg'.$i.'.json',
                'options' => ['http' => ['header' => ['Accept-Encoding: identity', 'Range: bytes=-8192']]],
                'body' => '{"packages":{},"security-advisories":[]}',
            ];
        }
        $downloader = $this->getHttpDownloaderMock();
        $downloader->expects($requests, true);
        $repo = new ComposerRepository(['url' => $url], new NullIO(), FactoryMock::createConfig(), $downloader);
        self::assertCount(51, $repo->getSecurityAdvisories($constraints, true)['namesFound']);
    }

    public function testAuditCanUseCachedFullMetadataOffline(): void
    {
        $url = 'https://repo.packagist.org';
        $date = 'Wed, 01 Jan 2020 00:00:00 GMT';
        $downloader = $this->getHttpDownloaderMock();
        $downloader->expects([
            ['url' => $url.'/packages.json', 'headers' => ['Last-Modified: '.$date], 'body' => JsonFile::encode([
                'metadata-url' => $url.'/p2/%package%.json',
                'security-advisories' => ['metadata' => true, 'api-url' => $url.'/api/security-advisories/'],
            ])],
            [
                'url' => $url.'/p2/foo/bar.json', 'headers' => ['Last-Modified: '.$date],
                'body' => '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"security-advisories":[{"advisoryId":"PKSA-test","affectedVersions":"*"}]}',
            ],
            ['url' => $url.'/p2/foo/bar.json', 'status' => 499],
        ], true);

        $config = FactoryMock::createConfig();
        $constraints = ['foo/bar' => new Constraint('=', '1.0.0.0')];
        $repo = new ComposerRepository(['url' => $url], new NullIO(), $config, $downloader);
        self::assertCount(1, $repo->loadPackages($constraints, ['stable' => 0], [])['packages']);

        $offline = new ComposerRepository(['url' => $url], new NullIO(), $config, $downloader);
        self::assertCount(1, $offline->getSecurityAdvisories($constraints, true)['advisories']['foo/bar']);
    }

    public function testOtherRepositoriesStillReceiveFullMetadataRequests(): void
    {
        $url = 'https://example.org';
        $downloader = $this->getHttpDownloaderMock();
        $downloader->expects([
            ['url' => $url.'/packages.json', 'body' => JsonFile::encode([
                'metadata-url' => $url.'/p2/%package%.json',
                'security-advisories' => ['metadata' => true, 'api-url' => $url.'/api/security-advisories/'],
            ])],
            ['url' => $url.'/p2/foo/bar.json', 'options' => [], 'body' => '{"security-advisories":[],"packages":{}}'],
        ], true);
        $repo = new ComposerRepository(['url' => $url], new NullIO(), FactoryMock::createConfig(), $downloader);
        self::assertCount(1, $repo->getSecurityAdvisories(['foo/bar' => new MatchAllConstraint()], true)['namesFound']);
    }

    public function testGetSecurityAdvisoriesBatchesLargeRequests(): void
    {
        $packageNames = [];
        for ($i = 0; $i < 1200; $i++) {
            $packageNames[] = 'foo/pkg'.$i;
        }
        $advisory = $this->generateSecurityAdvisory('foo/pkg1100', 'CVE-1999-1000', '>=1.0.0');

        $expectations = [
            [
                'url' => 'https://example.org/packages.json',
                'body' => JsonFile::encode([
                    'metadata-url' => 'https://example.org/p2/%package%.json',
                    'security-advisories' => [
                        'api-url' => 'https://example.org/security-advisories',
                    ],
                ]),
                'options' => ['http' => ['verify_peer' => false]],
            ],
        ];
        // 1200 names must be split into 500/500/200 so that no request exceeds the
        // servers' max_input_vars, which would silently drop the trailing packages
        foreach ([array_slice($packageNames, 0, 500), array_slice($packageNames, 500, 500), array_slice($packageNames, 1000)] as $index => $batch) {
            $expectations[] = [
                'url' => 'https://example.org/security-advisories',
                'body' => JsonFile::encode(['advisories' => $index === 2 ? ['foo/pkg1100' => [$advisory]] : []]),
                'options' => [
                    'http' => [
                        'verify_peer' => false,
                        'method' => 'POST',
                        'header' => ['Content-type: application/x-www-form-urlencoded'],
                        'timeout' => 10,
                        'content' => http_build_query(['packages' => $batch]),
                    ],
                    'idempotent' => true,
                ],
            ];
        }

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects($expectations, true);

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $constraintMap = [];
        foreach ($packageNames as $packageName) {
            $constraintMap[$packageName] = new MatchAllConstraint();
        }

        $result = $repository->getSecurityAdvisories($constraintMap);

        $httpDownloader->assertComplete();
        self::assertSame(['foo/pkg1100'], array_keys($result['advisories']));
        self::assertSame($advisory['advisoryId'], $result['advisories']['foo/pkg1100'][0]->advisoryId);
    }

    public function testGetSecurityAdvisoriesOnlyQueriesTheApiOncePerPackageName(): void
    {
        $fooAdvisory = $this->generateSecurityAdvisory('foo/bar', 'CVE-1999-1000', '>=1.0.0');
        $bazAdvisory = $this->generateSecurityAdvisory('baz/qux', 'CVE-1999-2000', '>=2.0.0');

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects([
            [
                'url' => 'https://example.org/packages.json',
                'body' => JsonFile::encode([
                    'metadata-url' => 'https://example.org/p2/%package%.json',
                    'security-advisories' => [
                        'api-url' => 'https://example.org/security-advisories',
                    ],
                ]),
                'options' => ['http' => ['verify_peer' => false]],
            ],
            [
                'url' => 'https://example.org/security-advisories',
                'body' => JsonFile::encode(['advisories' => ['foo/bar' => [$fooAdvisory]]]),
                'options' => [
                    'http' => [
                        'verify_peer' => false,
                        'method' => 'POST',
                        'header' => ['Content-type: application/x-www-form-urlencoded'],
                        'timeout' => 10,
                        'content' => http_build_query(['packages' => ['foo/bar', 'nope/missing']]),
                    ],
                    'idempotent' => true,
                ],
            ],
            [
                'url' => 'https://example.org/security-advisories',
                // foo/bar was requested by the caller and served from the cache, so returning it must not warn
                'body' => JsonFile::encode(['advisories' => ['baz/qux' => [$bazAdvisory], 'foo/bar' => [$fooAdvisory]]]),
                'options' => [
                    'http' => [
                        'verify_peer' => false,
                        'method' => 'POST',
                        'header' => ['Content-type: application/x-www-form-urlencoded'],
                        'timeout' => 10,
                        'content' => http_build_query(['packages' => ['baz/qux']]),
                    ],
                    'idempotent' => true,
                ],
            ],
        ], true);

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            $io = new BufferIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $first = $repository->getSecurityAdvisories(['foo/bar' => new MatchAllConstraint(), 'nope/missing' => new MatchAllConstraint()]);
        self::assertSame(['foo/bar'], $first['namesFound']);
        self::assertSame($fooAdvisory['advisoryId'], $first['advisories']['foo/bar'][0]->advisoryId);

        // different casing still hits the cache
        $second = $repository->getSecurityAdvisories(['Foo/Bar' => new Constraint('==', '0.9.0.0')]);
        self::assertSame(['foo/bar'], $second['namesFound']);
        self::assertSame([], $second['advisories']);

        $third = $repository->getSecurityAdvisories(['foo/bar' => new MatchAllConstraint(), 'nope/missing' => new MatchAllConstraint(), 'baz/qux' => new MatchAllConstraint()]);
        self::assertSame(['foo/bar', 'baz/qux'], $third['namesFound']);
        self::assertSame($fooAdvisory['advisoryId'], $third['advisories']['foo/bar'][0]->advisoryId);
        self::assertSame($bazAdvisory['advisoryId'], $third['advisories']['baz/qux'][0]->advisoryId);

        self::assertStringNotContainsString('not requested', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testGetFilterWithMatchingLists(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => ['test' => ['enabled' => true]],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/p2/acme/package.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'test' => [[
                                'constraint' => '*',
                                'url' => 'https://example.org/acme/package/filters.json',
                                'reason' => 'Malicious code detected',
                                'id' => 'ID-test',
                            ]],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        ['filter' => $filter] = $repository->getFilter(['acme/package' => new Constraint('=', '1.0.0.0')], ['test']);

        $constraint = new MatchAllConstraint();
        $constraint->setPrettyString('*');
        $this->assertEquals(['test' => [new FilterListEntry('acme/package', $constraint, 'test', 'https://example.org/acme/package/filters.json', 'Malicious code detected', 'ID-test')]], $filter);
    }

    public function testUserFilterDisabledFalseShortCircuitsHasFilterAndGetFilterLists(): void
    {
        // No HTTP requests should be issued when the user has set `filter: false`,
        // so we configure the mock with no expectations.
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects([], true);

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'filter' => false],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $this->assertFalse($repository->hasFilter());
        $this->assertSame([], $repository->getFilterLists());
    }

    public function testUserFilterPerListOptOut(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => [
                                'malware' => ['enabled' => true],
                                'typosquatting' => ['enabled' => true],
                                'deprecated' => ['enabled' => true],
                            ],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            [
                'url' => 'https://example.org/packages.json',
                'options' => ['http' => ['verify_peer' => false]],
                'filter' => [
                    'typosquatting' => false,
                    // Opting out of a list this repo doesn't advertise is harmless.
                    'unknown-list' => false,
                ],
            ],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $this->assertTrue($repository->hasFilter());
        $this->assertSame(['malware', 'deprecated'], $repository->getFilterLists());
    }

    public function testUserFilterAcceptsTrueAsNoOp(): void
    {
        // `true` is undocumented but accepted silently so layered configs can
        // round-trip a key without losing data; it has no effect because
        // unmentioned lists are already enabled.
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => [
                                'malware' => ['enabled' => true],
                                'typosquatting' => ['enabled' => true],
                            ],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            [
                'url' => 'https://example.org/packages.json',
                'options' => ['http' => ['verify_peer' => false]],
                'filter' => [
                    'malware' => true,
                    'typosquatting' => false,
                ],
            ],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        $this->assertTrue($repository->hasFilter());
        $this->assertSame(['malware'], $repository->getFilterLists());
    }

    public function testGetFilterSkipsMetadataFetchesForPackagesNotInSummary(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => ['malware' => ['enabled' => true]],
                            'summary-url' => '/lists/all/summary.json',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/lists/all/summary.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => ['evil/pkg' => '^1.0'],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/p2/evil/pkg.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => [[
                                'constraint' => '*',
                                'url' => 'https://example.org/evil/pkg/filters.json',
                                'reason' => 'Confirmed malware',
                                'id' => 'ID-test',
                            ]],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        ['filter' => $filter] = $repository->getFilter(
            [
                'evil/pkg' => new Constraint('=', '1.0.0.0'),
                'safe/pkg' => new Constraint('=', '1.0.0.0'),
            ],
            ['malware']
        );

        $this->assertArrayHasKey('malware', $filter);
        $this->assertCount(1, $filter['malware']);
        $this->assertSame('evil/pkg', $filter['malware'][0]->packageName);
    }

    public function testGetFilterSkipsSummaryListsNotInConfiguredLists(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        // typosquatting list is in the summary but not in configuredLists; no metadata fetch should happen.
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => [
                                'malware' => ['enabled' => true],
                                'typosquatting' => ['enabled' => true],
                            ],
                            'summary-url' => '/lists/all/summary.json',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/lists/all/summary.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'typosquatting' => ['lookalike/pkg' => '*'],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        ['filter' => $filter] = $repository->getFilter(
            ['lookalike/pkg' => new Constraint('=', '1.0.0.0')],
            ['malware']
        );

        $this->assertSame([], $filter);
    }

    public function testGetFilterSkipsPackagesWithNonIntersectingSummaryConstraint(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => ['malware' => ['enabled' => true]],
                            'summary-url' => '/lists/all/summary.json',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/lists/all/summary.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => ['evil/pkg' => '^1.0'],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        // Requested constraint =2.5.0 does not intersect summary constraint ^1.0; no metadata fetch.
        ['filter' => $filter] = $repository->getFilter(
            ['evil/pkg' => new Constraint('=', '2.5.0.0')],
            ['malware']
        );

        $this->assertSame([], $filter);
    }

    public function testGetFilterSkipsSummaryWhenMetadataAlreadyFetched(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        // Only one fetch of each URL is expected: the second getFilter() call must skip the
        // summary entirely (freshMetadataUrls is non-empty) and short-circuit the metadata fetch.
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => ['malware' => ['enabled' => true]],
                            'summary-url' => '/lists/all/summary.json',
                        ],
                    ]),
                    'headers' => ['Last-Modified: Wed, 01 Jan 2020 00:00:00 GMT'],
                ],
                [
                    'url' => 'https://example.org/lists/all/summary.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => ['evil/pkg' => '*'],
                        ],
                    ]),
                    'headers' => ['Last-Modified: Wed, 01 Jan 2020 00:00:00 GMT'],
                ],
                [
                    'url' => 'https://example.org/p2/evil/pkg.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => [[
                                'constraint' => '*',
                                'url' => 'https://example.org/evil/pkg/filters.json',
                                'reason' => 'Confirmed malware',
                                'id' => 'ID-test',
                            ]],
                        ],
                    ]),
                    'headers' => ['Last-Modified: Wed, 01 Jan 2020 00:00:00 GMT'],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        ['filter' => $firstFilter] = $repository->getFilter(
            ['evil/pkg' => new Constraint('=', '1.0.0.0')],
            ['malware']
        );
        $this->assertCount(1, $firstFilter['malware']);

        // Second call on the same instance: freshMetadataUrls is populated, so no further HTTP requests should be issued.
        ['filter' => $secondFilter] = $repository->getFilter(
            ['evil/pkg' => new Constraint('=', '1.0.0.0')],
            ['malware']
        );
        $this->assertCount(1, $secondFilter['malware']);
        $this->assertSame('evil/pkg', $secondFilter['malware'][0]->packageName);
    }

    public function testGetFilterReusesCachedSummaryOn304(): void
    {
        $config = FactoryMock::createConfig();
        $repoArgs = ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]];

        $packagesJsonBody = JsonFile::encode([
            'metadata-url' => 'https://example.org/p2/%package%.json',
            'filter' => [
                'metadata' => true,
                'lists' => ['malware' => ['enabled' => true]],
                'summary-url' => '/lists/all/summary.json',
            ],
        ]);
        $summaryBody = JsonFile::encode([
            'filter' => ['malware' => ['evil/pkg' => '*']],
        ]);
        $metadataBody = JsonFile::encode([
            'filter' => [
                'malware' => [[
                    'constraint' => '*',
                    'url' => 'https://example.org/evil/pkg/filters.json',
                    'reason' => 'Confirmed malware',
                    'id' => 'ID-test',
                ]],
            ],
        ]);

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                // First call: fresh fetches, populating the on-disk cache.
                ['url' => 'https://example.org/packages.json', 'body' => $packagesJsonBody, 'headers' => ['Last-Modified: Wed, 01 Jan 2020 00:00:00 GMT']],
                ['url' => 'https://example.org/lists/all/summary.json', 'body' => $summaryBody, 'headers' => ['Last-Modified: Wed, 01 Jan 2020 00:00:00 GMT']],
                ['url' => 'https://example.org/p2/evil/pkg.json', 'body' => $metadataBody, 'headers' => ['Last-Modified: Wed, 01 Jan 2020 00:00:00 GMT']],
                // Second call: cache age on packages.json keeps it cache-fresh; summary + metadata revalidate via 304.
                ['url' => 'https://example.org/lists/all/summary.json', 'status' => 304, 'body' => ''],
                ['url' => 'https://example.org/p2/evil/pkg.json', 'status' => 304, 'body' => ''],
            ],
            true
        );

        $firstRepo = new ComposerRepository($repoArgs, new NullIO(), $config, $httpDownloader);
        ['filter' => $firstFilter] = $firstRepo->getFilter(
            ['evil/pkg' => new Constraint('=', '1.0.0.0')],
            ['malware']
        );
        $this->assertCount(1, $firstFilter['malware']);

        $secondRepo = new ComposerRepository($repoArgs, new NullIO(), $config, $httpDownloader);
        ['filter' => $secondFilter] = $secondRepo->getFilter(
            ['evil/pkg' => new Constraint('=', '1.0.0.0')],
            ['malware']
        );

        $this->assertCount(1, $secondFilter['malware']);
        $this->assertSame('evil/pkg', $secondFilter['malware'][0]->packageName);
    }

    public function testGetFilterUsesApiUrlInsteadOfSummary(): void
    {
        $expectedApiRequestBody = json_encode([
            'packages' => ['pkg://composer/evil/pkg', 'pkg://composer/safe/pkg'],
            'lists' => ['malware'],
        ]);

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => ['malware' => ['enabled' => true]],
                            'api-url' => '/api/filter',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/api/filter',
                    'options' => [
                        'http' => [
                            'verify_peer' => false,
                            'method' => 'POST',
                            'header' => ['Content-type: application/json'],
                            'timeout' => 10,
                            'content' => $expectedApiRequestBody,
                        ],
                        'idempotent' => true,
                    ],
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => [[
                                'package' => 'evil/pkg',
                                'constraint' => '*',
                                'url' => 'https://example.org/evil/pkg/filters.json',
                                'reason' => 'Confirmed malware',
                                'id' => 'ID-api',
                            ]],
                        ],
                    ]),
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        ['filter' => $filter] = $repository->getFilter(
            [
                'evil/pkg' => new Constraint('=', '1.0.0.0'),
                'safe/pkg' => new Constraint('=', '1.0.0.0'),
            ],
            ['malware']
        );

        $this->assertArrayHasKey('malware', $filter);
        $this->assertCount(1, $filter['malware']);
        $this->assertSame('evil/pkg', $filter['malware'][0]->packageName);
        $this->assertSame('ID-api', $filter['malware'][0]->id);
    }

    public function testGetFilterSkipsApiUrlWhenMetadataAlreadyFetched(): void
    {
        // When per-package metadata has already been fetched in this run, api-url must be
        // skipped: the existing per-package metadata loop will short-circuit on the cache and
        // surface the filter entries from there. We simulate that prior fetch by seeding
        // freshMetadataUrls via reflection.
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'lists' => ['malware' => ['enabled' => true]],
                            'api-url' => '/api/filter',
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
                [
                    'url' => 'https://example.org/p2/evil/pkg.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => [[
                                'constraint' => '*',
                                'url' => 'https://example.org/evil/pkg/filters.json',
                                'reason' => 'From metadata',
                                'id' => 'ID-meta',
                            ]],
                        ],
                    ]),
                    'options' => ['http' => ['verify_peer' => false]],
                ],
            ],
            true
        );

        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => ['http' => ['verify_peer' => false]]],
            new NullIO(),
            FactoryMock::createConfig(),
            $httpDownloader
        );

        // Pretend a previous metadata fetch has already happened in this run.
        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        (\PHP_VERSION_ID < 80100) and $reflFresh->setAccessible(true);
        $reflFresh->setValue($repository, ['https://example.org/p2/some-other/pkg.json' => true]);

        ['filter' => $filter] = $repository->getFilter(
            ['evil/pkg' => new Constraint('=', '1.0.0.0')],
            ['malware']
        );

        // api-url POST is not in the expectations list — strict mode would fail if it was hit.
        // The filter entry comes from the per-package metadata file, not from api-url.
        $this->assertCount(1, $filter['malware']);
        $this->assertSame('ID-meta', $filter['malware'][0]->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function generateSecurityAdvisory(string $packageName, ?string $cve, string $affectedVersions): array
    {
        return [
            'advisoryId' => uniqid('PKSA-'),
            'packageName' => $packageName,
            'remoteId' => 'test',
            'title' => 'Security Advisory',
            'link' => null,
            'cve' => $cve,
            'affectedVersions' => $affectedVersions,
            'source' => 'Tests',
            'reportedAt' => '2024-04-31 12:37:47',
            'composerRepository' => 'Package Repository',
            'severity' => 'high',
            'sources' => [
                [
                    'name' => 'Security Advisory',
                    'remoteId' => 'test',
                ],
            ],
        ];
    }

    /**
     * @dataProvider provideTransportOptionsDistUrls
     * @param non-empty-string $repositoryUrl
     */
    public function testTransportOptionsOnlyApplyToDistUrlsUnderTheRepositoryUrl(string $repositoryUrl, string $distUrl, bool $expected): void
    {
        $options = ['http' => ['header' => ['Authorization: Bearer secret']]];
        $repository = new ComposerRepository(
            ['url' => $repositoryUrl, 'options' => $options],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );

        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl($distUrl);

        $method = new \ReflectionMethod($repository, 'configurePackageTransportOptions');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke($repository, $package);

        self::assertSame($expected, $repository->isOwnDistUrl($package));
        self::assertSame($expected ? $options : [], $package->getTransportOptions());
    }

    public static function provideTransportOptionsDistUrls(): array
    {
        return [
            ['https://example.org/packages.json', 'https://example.org/dists/foo.zip', true],
            ['https://example.org/packages.json', 'https://example.org?file=foo.zip', true],
            ['https://example.org/packages.json', 'https://example.org', true],
            ['https://example.org/repo/packages.json', 'https://example.org/repo/dists/foo.zip', true],
            ['https://example.org/packages.json', 'https://example.org.evil.com/foo.zip', false],
            ['https://example.org/packages.json', 'https://example.organization/foo.zip', false],
            ['https://example.org/packages.json', 'https://example.org@evil.com/foo.zip', false],
            ['https://example.org/packages.json', 'https://example.org:secret@evil.com/foo.zip', false],
            ['https://example.org/repo/packages.json', 'https://example.org/repository/foo.zip', false],
            ['https://example.org/packages.json', 'https://evil.com/foo.zip', false],
        ];
    }

    public function testIsOwnDistUrlIgnoresMirrors(): void
    {
        $options = ['http' => ['header' => ['Authorization: Bearer secret']]];
        $repository = new ComposerRepository(
            ['url' => 'https://example.org/packages.json', 'options' => $options],
            new NullIO(),
            FactoryMock::createConfig(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock()
        );

        // the canonical dist URL is on another host; only a mirror (which may come from untrusted
        // lock/installed data) points under the repository URL
        $package = new Package('foo/bar', '1.0.0.0', '1.0.0');
        $package->setDistType('zip');
        $package->setDistUrl('https://evil.com/foo.zip');
        $package->setDistMirrors([['url' => 'https://example.org/dists/foo.zip', 'preferred' => true]]);

        self::assertFalse($repository->isOwnDistUrl($package), 'a mirror must not make the repository claim ownership of the dist URL');
    }

    public function testCachedLastModifiedTooFarInTheFutureIsNotUsed(): void
    {
        $config = FactoryMock::createConfig();
        $options = ['http' => ['verify_peer' => false]];

        $packagesJson = ['metadata-url' => 'https://example.org/p2/%package%.json'];
        $metadata = ['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]]];
        $devMetadata = ['packages' => ['foo/bar' => []]];
        $futureDate = gmdate('D, d M Y H:i:s', time() + 3600).' GMT';
        $nearFutureDate = gmdate('D, d M Y H:i:s', time() + 60).' GMT';

        // Seed the cache as an older Composer version would have left it, storing whatever Last-Modified the server sent
        $cache = new Cache(new NullIO(), $config->get('cache-repo-dir').'/https---example.org-packages.json', 'a-z0-9.$~_');
        $cache->write('packages.json', JsonFile::encode($packagesJson + ['last-modified' => $futureDate]));
        $cache->write('provider-foo~bar.json', JsonFile::encode($metadata + ['last-modified' => $futureDate]));
        $cache->write('provider-foo~bar~dev.json', JsonFile::encode($devMetadata + ['last-modified' => $nearFutureDate]));

        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects(
            [
                // last-modified 1h in the future must not be sent as If-Modified-Since
                ['url' => 'https://example.org/packages.json', 'options' => $options, 'body' => JsonFile::encode($packagesJson)],
                ['url' => 'https://example.org/p2/foo/bar.json', 'options' => $options, 'body' => JsonFile::encode($metadata)],
                // 1min in the future is tolerated as clock skew
                ['url' => 'https://example.org/p2/foo/bar~dev.json', 'options' => ['http' => ['verify_peer' => false, 'header' => ['If-Modified-Since: '.$nearFutureDate]]], 'status' => 304, 'body' => ''],
            ],
            true
        );

        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json', 'options' => $options], new NullIO(), $config, $httpDownloader);
        self::assertNotNull($repository->findPackage('foo/bar', '1.0.0'));
        // a second lookup reuses the metadata fetched above instead of downloading it again
        self::assertNotNull($repository->findPackage('foo/bar', '1.0.0'));
    }

    public function testRequirePublishedTimeOption(): void
    {
        $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
        $config = FactoryMock::createConfig();

        $repository = new ComposerRepository(['url' => 'https://example.org'], new NullIO, $config, $httpDownloader);
        self::assertTrue($repository->requiresPublishedTime());

        $repository = new ComposerRepository(['url' => 'https://example.org', 'require-published-time' => false], new NullIO, $config, $httpDownloader);
        self::assertFalse($repository->requiresPublishedTime());
    }
}
