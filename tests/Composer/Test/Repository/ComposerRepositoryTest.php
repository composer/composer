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
use Composer\Config;
use Composer\Downloader\TransportException;
use Composer\EventDispatcher\EventDispatcher;
use Composer\FilterList\FilterListEntry;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Package\BasePackage;
use Composer\Package\Package;
use Composer\PartialComposer;
use Composer\Json\JsonFile;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PostFileDownloadEvent;
use Composer\Plugin\PreFileDownloadEvent;
use Composer\Repository\ComposerRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Repository\RepositorySet;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\Mock\FactoryMock;
use Composer\Test\Mock\HttpDownloaderMock;
use Composer\Test\TestCase;
use Composer\Package\Loader\ArrayLoader;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use Composer\Util\Platform;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class ComposerRepositoryTest extends TestCase
{
    private const METADATA_URL = 'https://example.org/p2/%package%.json';
    private const FOO_URL = 'https://example.org/p2/foo/bar.json';
    private const MODIFIED = 'Wed, 01 Jan 2020 00:00:00 GMT';
    private const UPDATED = 'Thu, 02 Jan 2020 00:00:00 GMT';
    private const CONDITIONAL = 'If-Modified-Since: '.self::MODIFIED;
    private const FILTER_ROOT = ['filter' => [
        'metadata' => true,
        'api-url' => 'https://example.org/filter-api.json',
        'lists' => ['malware' => ['enabled' => true]],
    ]];

    /** @var list<string> */
    private $tempHomes = [];
    /** @var ComposerRepository */
    private $metadataRepo;
    /** @var Cache */
    private $metadataCache;
    /** @var EventDispatcher */
    private $metadataEvents;
    /** @var BufferIO */
    private $metadataIO;
    /** @var MetadataHttpDownloader|null */
    private $metadataHttp;

    protected function tearDown(): void
    {
        try {
            if (null !== $this->metadataHttp) {
                $this->metadataHttp->assertComplete();
            }
        } finally {
            foreach ($this->tempHomes as $dir) {
                self::removeTestDirectory($dir);
            }

            parent::tearDown();
        }
    }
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
            ->willReturn($repoPackages);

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
            ->willReturn(false);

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
            ->willReturn([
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
            ]);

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
        self::assertArrayHasKey('namesFound', $first);
        self::assertSame(['foo/bar'], $first['namesFound']);
        self::assertSame($fooAdvisory['advisoryId'], $first['advisories']['foo/bar'][0]->advisoryId);

        // different casing still hits the cache
        $second = $repository->getSecurityAdvisories(['Foo/Bar' => new Constraint('==', '0.9.0.0')]);
        self::assertArrayHasKey('namesFound', $second);
        self::assertSame(['foo/bar'], $second['namesFound']);
        self::assertArrayHasKey('advisories', $second);
        self::assertSame([], $second['advisories']);

        $third = $repository->getSecurityAdvisories(['foo/bar' => new MatchAllConstraint(), 'nope/missing' => new MatchAllConstraint(), 'baz/qux' => new MatchAllConstraint()]);
        self::assertArrayHasKey('namesFound', $third);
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

    public function testPreloadDefersPackageCreationUntilLookup(): void
    {
        $httpDownloader = $this->getHttpDownloaderMock();
        $httpDownloader->expects([
            [
                'url' => 'https://example.org/packages.json',
                'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
            ],
            [
                'url' => 'https://example.org/p2/foo/bar.json',
                'body' => JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]]]),
            ],
        ], true);

        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], new NullIO(), FactoryMock::createConfig(), $httpDownloader);
        $loader = $this->getMockBuilder(ArrayLoader::class)->onlyMethods(['loadPackages'])->getMock();
        $loader->expects(self::never())->method('loadPackages');
        $property = new \ReflectionProperty($repository, 'loader');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $original = $property->getValue($repository);
        $property->setValue($repository, $loader);

        $fallback = $this->createMock(RepositoryInterface::class);
        $fallback->expects(self::never())->method('loadPackages');
        $set = new RepositorySet();
        $set->addRepository($repository);
        $set->addRepository($fallback);
        $set->preloadPackages(['foo/bar']);

        $property->setValue($repository, $original);
        $packages = $set->findPackages('foo/bar');
        self::assertCount(1, $packages);
        self::assertSame('1.0.0', $packages[0]->getPrettyVersion());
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

    public function testStartCachedAsyncDownloadDefersJsonDecodeAndAvoidsPinningArraysInFlight(): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Wed, 01 Jan 2020 00:00:00 GMT';
        $packageCount = 15;

        $cacheDir = $config->get('home').'/peak-cache-repo';
        $cache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
        $statuses = [];
        for ($i = 0; $i < $packageCount; $i++) {
            $pkgName = 'vendor/pkg'.$i;
            $statuses[$pkgName] = $i % 2 === 0 ? 304 : 200;
            $versions = [];
            for ($v = 1; $v <= 250; $v++) {
                $versions[] = [
                    'name' => $pkgName,
                    'version' => '1.0.'.$v,
                    'description' => 'Cached package metadata entry '.$v,
                    'require' => ['php' => '>=7.2.5', 'psr/log' => '^1.0 || ^2.0 || ^3.0', 'symfony/console' => '^5.4 || ^6.4'],
                    'autoload' => ['psr-4' => ['Vendor\\Pkg'.$i.'\\' => 'src/']],
                    'dist' => ['type' => 'zip', 'url' => 'https://example.org/dist/'.$pkgName.'/1.0.'.$v.'.zip', 'shasum' => str_repeat('a', 40)],
                ];
            }
            $payload = JsonFile::encode([
                'packages' => [$pkgName => $versions],
                'last-modified' => $lastModified,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            self::assertTrue($cache->write('provider-'.strtr($pkgName, '/', '~').'.json', $payload));
        }

        [$eager, $load] = $this->measureCacheMemory($cacheDir, $statuses, $lastModified);
        self::assertSame(array_fill_keys(array_keys($statuses), 250), $eager['counts']);
        self::assertSame($packageCount, $load['sampled']);
        foreach ($statuses as $name => $status) {
            if ($status === 304) {
                self::assertCount(250, $load['versions'][$name]);
            } else {
                self::assertSame(['2.0.0.0'], $load['versions'][$name]);
            }
        }

        if ($eager['zendAlloc'] === true && $load['zendAlloc'] === true) {
            self::assertGreaterThan(1024 * 1024, $eager['decodedBytes']);
            self::assertLessThan((int) ($eager['decodedBytes'] * 0.4), $load['pendingBytes']);
        }
        if (!function_exists('proc_open')) {
            self::markTestSkipped('A fresh process is required to measure peak allocations');
        }
        if ($eager['zendAlloc'] === true && $load['zendAlloc'] === true) {
            self::assertGreaterThan(1024 * 1024, $eager['peakDelta']);
            self::assertGreaterThanOrEqual(0, $load['dispatchDelta']);
            self::assertLessThan((int) ($eager['peakDelta'] * 0.4), $load['dispatchDelta']);
        }
    }

    /**
     * @dataProvider provideCanonicalZeroDecodePayloads
     */
    public function testCanonicalCacheZeroDecodePeakMemoryOnHttp200(bool $includeUnicodeEscape): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('A fresh process is required to measure peak allocations');
        }

        $config = $this->createTrackedConfig();
        $lastModified = 'Wed, 01 Jan 2020 00:00:00 GMT';

        // Generate a genuine >1 MB (>= 1,050,000 bytes) canonical cached payload
        $versions = [];
        for ($v = 1; $v <= 3300; $v++) {
            $versions[] = [
                'name' => 'vendor/large',
                'version' => '1.0.'.$v,
                'description' => ($includeUnicodeEscape ? 'Package caf__ESC__ metadata entry ' : 'Package plain metadata entry ').$v,
                'require' => ['php' => '>=7.2.5', 'psr/log' => '^1.0 || ^2.0 || ^3.0', 'symfony/console' => '^5.4 || ^6.4'],
                'dist' => ['type' => 'zip', 'url' => 'https://example.org/dist/vendor/large/1.0.'.$v.'.zip', 'shasum' => str_repeat('a', 40)],
            ];
        }
        $rawPayload = JsonFile::encode([
            'packages' => ['vendor/large' => $versions],
            'last-modified' => $lastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($includeUnicodeEscape) {
            $rawPayload = str_replace('__ESC__', '\\u00e9', $rawPayload);
            self::assertStringContainsString('\\u00e9', $rawPayload);
        } else {
            self::assertStringNotContainsString('\\u', $rawPayload);
        }
        self::assertGreaterThanOrEqual(1050000, Platform::strlen($rawPayload));

        $cacheDir = $config->get('home').'/cache-repo';
        $cache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
        self::assertTrue($cache->write('provider-vendor~large.json', $rawPayload));
        [$decode, $load] = $this->measureCacheMemory($cacheDir, ['vendor/large' => 200], $lastModified);
        self::assertSame(['vendor/large' => 3300], $decode['counts']);
        self::assertSame(['vendor/large'], $load['namesFound']);
        self::assertSame(['2.0.0.0'], $load['versions']['vendor/large']);
        if ($decode['zendAlloc'] !== true || $load['zendAlloc'] !== true) {
            self::markTestSkipped('Zend memory allocation tracking is unavailable');
        }

        self::assertGreaterThan(4 * 1024 * 1024, $decode['peakDelta']);
        self::assertLessThan((int) ($decode['peakDelta'] * 0.4), $load['peakDelta']);
        self::assertLessThan($decode['peak'], $load['peak']);
    }

    /**
     * @param array<string, int> $statuses
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function measureCacheMemory(string $cacheDir, array $statuses, string $lastModified): array
    {
        $probe = __DIR__.'/../Fixtures/Repository/cache-metadata-memory.php';
        $metrics = [];
        foreach (['decode', 'load'] as $mode) {
            if (function_exists('proc_open')) {
                $php = array_merge([PHP_BINARY], (new PhpExecutableFinder())->findArguments());
                $process = new Process(array_merge($php, ['-d', 'memory_limit=-1', $probe, $mode, $cacheDir, JsonFile::encode($statuses)]));
                $process->mustRun();
                $metrics[$mode] = json_decode($process->getOutput(), true);
            } else {
                $measure = require $probe;
                $metrics[$mode] = $measure($mode, $cacheDir, $statuses);
            }
            self::assertIsArray($metrics[$mode], $mode.' probe returned invalid JSON');
        }
        self::assertSame(1, $metrics['load']['rootFetches']);
        self::assertSame('', $metrics['load']['output']);
        self::assertEqualsCanonicalizing(array_keys($statuses), array_keys($metrics['load']['options']));
        foreach ($metrics['load']['options'] as $options) {
            self::assertSame(['http' => ['header' => ['If-Modified-Since: '.$lastModified]]], $options);
        }

        return [$metrics['decode'], $metrics['load']];
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideCanonicalZeroDecodePayloads(): array
    {
        return [
            'plain canonical >1MB' => [false],
            'canonical with unrelated unicode escape >1MB' => [true],
        ];
    }

    /**
     * @dataProvider provideSnapshotResponses
     */
    public function testConditionalResponseServesCapturedSnapshotAfterCacheEvictionAndReplacement(int $status): void
    {
        $otherUrl = 'https://example.org/p2/baz/qux.json';
        $http = $this->initMetadataRepository([
            self::transfer(self::FOO_URL, $status, [self::CONDITIONAL]),
            self::transfer($otherUrl, $status, [self::CONDITIONAL]),
        ]);
        $snapshot = self::packageMetadata('foo/bar', '1.0.0', self::MODIFIED);
        $this->seedMetadata('foo/bar', $snapshot);
        $this->seedMetadata('baz/qux', self::packageMetadata('baz/qux', '1.0.0', self::MODIFIED));

        $changed = [];
        $this->metadataEvents->addListener(PluginEvents::PRE_FILE_DOWNLOAD, function (PreFileDownloadEvent $event) use ($otherUrl, &$changed): void {
            $url = $event->getProcessedUrl();
            if ($url === self::FOO_URL) {
                self::assertTrue($this->metadataCache->remove('provider-foo~bar.json'));
                $changed[] = $url;
            } elseif ($url === $otherUrl) {
                $this->seedMetadata('baz/qux', self::packageMetadata('baz/qux', '9.9.9', self::MODIFIED));
                $changed[] = $url;
            }
        });

        $this->assertLoads(['foo/bar' => ['1.0.0.0'], 'baz/qux' => ['1.0.0.0']], 'foo/bar', 'baz/qux');
        self::assertSame([self::FOO_URL, $otherUrl], $changed);
        self::assertSame(2, $http->attempts);
        if ($status === 304) {
            $this->seedMetadata('foo/bar', $snapshot);
            self::assertSame(
                [json_decode($snapshot, true), 'cached file (provider-foo~bar.json originating from '.self::FOO_URL.')'],
                self::cachedDownload($this->metadataRepo, 'foo/bar')
            );
            self::assertSame('', $this->metadataIO->getOutput());
        } else {
            self::assertStringContainsString('could not be fully loaded', $this->metadataIO->getOutput());
        }
    }

    /** @return array<string, array{int}> */
    public static function provideSnapshotResponses(): array
    {
        return ['not modified' => [304], 'degraded fallback' => [503]];
    }

    /**
     * @dataProvider provideNonCanonicalLastModifiedCases
     */
    public function testStartCachedAsyncDownloadNonCanonicalCachedJsonExtractsLastModifiedAndServes304(string $cachedJson, ?string $expectedHeaderValue): void
    {
        $conditional = null !== $expectedHeaderValue;
        $this->initMetadataRepository([
            $conditional
                ? self::transfer(self::FOO_URL, 304, ['If-Modified-Since: '.$expectedHeaderValue])
                : self::transfer(self::FOO_URL, 200, [], self::packageMetadata('foo/bar', '2.0.0')),
        ]);
        $this->seedMetadata('foo/bar', $cachedJson);

        $this->assertLoads(['foo/bar' => [$conditional ? '1.0.0.0' : '2.0.0.0']], 'foo/bar');
        self::assertSame('', $this->metadataIO->getOutput());
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function provideNonCanonicalLastModifiedCases(): array
    {
        $lm = 'Wed, 01 Jan 2020 00:00:00 GMT';

        return [
            'non-tail last-modified' => [
                '{"last-modified":"'.$lm.'","packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]}}',
                $lm,
            ],
            'escaped slash in value' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last-modified":"Wed, 01 Jan 2020 00:00:00 \\/ GMT"}',
                'Wed, 01 Jan 2020 00:00:00 / GMT',
            ],
            'pretty-printed with spaces' => [
                '{"packages": {"foo/bar": [{"name": "foo/bar", "version": "1.0.0"}]}, "last-modified": "'.$lm.'"}',
                $lm,
            ],
            'unicode-escaped key' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last\\u002dmodified":"'.$lm.'"}',
                $lm,
            ],
            'nested last-modified only' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0","extra":{"last-modified":"'.$lm.'"}}]}}',
                null,
            ],
            'crlf injection rejected' => [
                JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]], 'last-modified' => $lm."\r\nX-Injected: 1"], 0),
                null,
            ],
            'trailing lf rejected' => [
                JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]], 'last-modified' => $lm."\n"], 0),
                null,
            ],
            'del control char rejected' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last-modified":"'.$lm."\x7f".'"}',
                null,
            ],
            'without last-modified' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]}}',
                null,
            ],
        ];
    }

    public function testCorruptCacheWithValidLastModifiedTailSelfHealsOn304(): void
    {
        $http = $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 304, [self::CONDITIONAL]),
            self::transfer(self::FOO_URL, 200, [], self::packageMetadata('foo/bar', '2.0.0'), ['Last-Modified: '.self::UPDATED]),
        ]);
        $this->seedMetadata('foo/bar', self::corruptMetadata());

        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
        self::assertSame(2, $http->attempts);
        $repaired = $this->metadataCache->read('provider-foo~bar.json');
        self::assertIsString($repaired);
        self::assertSame('2.0.0', json_decode($repaired, true)['packages']['foo/bar'][0]['version']);

        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
        self::assertSame('', $this->metadataIO->getOutput());
    }

    public function testKnown404ShortCircuitsBeforeCacheRead(): void
    {
        $url = 'https://example.org/p2/foo/missing.json';
        $this->initMetadataRepository([self::transfer($url, 404)]);
        $this->assertLoads([], 'foo/missing');

        $cache = $this->getMockBuilder(Cache::class)->disableOriginalConstructor()->getMock();
        $cache->expects($this->never())->method('read');
        $this->setRepositoryCache($this->metadataRepo, $cache);
        self::assertSame([null, 'downloaded file ('.$url.')'], self::cachedDownload($this->metadataRepo, 'foo/missing'));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provide404Modes(): array
    {
        return [
            '404 response' => [false],
            '404 TransportException' => [true],
        ];
    }

    public function testUnicodeEscapedLastModifiedKeyDegradedFallbackOn503(): void
    {
        $this->initMetadataRepository([self::transfer(self::FOO_URL, 503, [self::CONDITIONAL])]);
        $this->seedMetadata('foo/bar', '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last\u002dmodified":"'.self::MODIFIED.'"}');

        $this->assertLoads(['foo/bar' => ['1.0.0.0']], 'foo/bar');
        self::assertStringContainsString('could not be fully loaded', $this->metadataIO->getOutput());
    }

    public function testUnreadableEntryFetchedInThisRunIsDownloadedAgainAsAFirstRequest(): void
    {
        $http = $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 200, [], self::packageMetadata('foo/bar', '1.0.0')),
            self::transfer(self::FOO_URL, 304, [], self::packageMetadata('foo/bar', '2.0.0')),
            self::transfer(self::FOO_URL, 304),
        ]);
        $downloads = 0;
        $this->metadataEvents->addListener(PluginEvents::POST_FILE_DOWNLOAD, static function (PostFileDownloadEvent $event) use (&$downloads): void {
            if (self::FOO_URL === $event->getUrl()) {
                ++$downloads;
            }
        });
        $this->seedMetadata('foo/bar', '{broken');
        $this->metadataCache->setReadOnly(true);

        $this->assertLoads(['foo/bar' => ['1.0.0.0']], 'foo/bar');
        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
        self::assertSame(2, $downloads);
        $this->assertLoads([], 'foo/bar');

        // repaired by another process: the URL is still fresh, so the entry is reused without a request
        $this->metadataCache->setReadOnly(false);
        $this->seedMetadata('foo/bar', self::packageMetadata('foo/bar', '3.0.0'));
        $this->assertLoads(['foo/bar' => ['3.0.0.0']], 'foo/bar');
        self::assertSame(3, $http->attempts);
    }

    public function testCanonicalCacheDateTooFarInTheFutureIsNotSent(): void
    {
        $this->initMetadataRepository([self::transfer(self::FOO_URL, 200, [], self::packageMetadata('foo/bar', '2.0.0'))]);
        $this->seedMetadata('foo/bar', self::packageMetadata('foo/bar', '1.0.0', gmdate('D, d M Y H:i:s', time() + 3600).' GMT'));

        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
    }

    public function testPluginConditionalHeader304WithoutCachedLastModifiedDecodesValidAndReturnsEmptyOnCorrupt(): void
    {
        $headers = ['If-None-Match: "etag-1"', 'Authorization: Bearer plugin-token'];
        $http = $this->initMetadataRepository([
            self::transfer('https://mirror.example.org/p2/foo/bar.json', 304, $headers),
            self::transfer('https://mirror.example.org/p2/baz/corrupt.json', 304, $headers),
        ]);
        $this->metadataEvents->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($headers): void {
            if (0 === strpos($event->getProcessedUrl(), 'https://example.org/p2/')) {
                $event->setProcessedUrl(str_replace('https://example.org/p2/', 'https://mirror.example.org/p2/', $event->getProcessedUrl()));
                $event->setTransportOptions(['http' => ['header' => $headers]]);
            }
        });
        $this->seedMetadata('foo/bar', self::packageMetadata('foo/bar', '1.0.0'));
        $this->seedMetadata('baz/corrupt', '{corrupt json');

        $this->assertLoads(['foo/bar' => ['1.0.0.0']], 'foo/bar');
        self::assertSame(1, $http->attempts);
        $this->assertLoads([], 'baz/corrupt');
        self::assertSame('', $this->metadataIO->getOutput());
    }

    /**
     * @param array<string, array{int, bool, bool, int, int}> $cases
     * @dataProvider provideDecodeProbeCases
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testJsonDecodeCallCountsInSeparateProcess(array $cases): void
    {
        self::assertFalse(class_exists(ComposerRepository::class, false));
        self::assertFalse(class_exists(JsonFile::class, false));
        $counter = require __DIR__.'/../Fixtures/Repository/cache-decode-functions.php';

        $method = new \ReflectionMethod(ComposerRepository::class, 'startCachedAsyncDownload');
        $file = $method->getFileName();
        self::assertIsString($file);
        $lines = file($file);
        self::assertIsArray($lines);
        $start = $method->getStartLine();
        $end = $method->getEndLine();
        self::assertIsInt($start);
        self::assertIsInt($end);
        $source = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        self::assertSame(0, preg_match('/\\\\json_decode\s*\(|\b(?:parseJson|decodeJson)\s*\(/i', $source), 'The cache decode must be visible to the namespace probe');

        $lastModified = 'Wed, 01 Jan 2020 00:00:00 GMT';
        $root = 'https://example.org/packages.json';
        $http = new class extends HttpDownloaderMock {
            /** @var int[] */
            public $dispatchErrors = [];

            public function add(string $url, array $options = []): PromiseInterface
            {
                $this->dispatchErrors[] = \json_last_error();

                return parent::add($url, $options);
            }
        };
        $io = new BufferIO();
        $config = $this->createTrackedConfig();
        $repo = new ComposerRepository(['url' => $root], $io, $config, $http);
        $cache = new Cache(new NullIO(), $config->get('home').'/cache-repo', 'a-z0-9.$~_');
        $this->setRepositoryCache($repo, $cache);
        $expectations = [['url' => $root, 'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json'])]];
        $payloads = [];
        foreach ($cases as $name => [$status, $canonical, $escaped]) {
            $description = $escaped ? ',"description":"caf\\u00e9"' : '';
            $packages = '"packages":{"'.$name.'":[{"name":"'.$name.'","version":"1.0.0"'.$description.'}]}';
            $tail = '"last-modified":"'.$lastModified.'"';
            $payload = '{'.($canonical ? $packages.','.$tail : $tail.','.$packages).'}';
            self::assertTrue($cache->write('provider-'.strtr($name, '/', '~').'.json', $payload));
            $payloads[$name] = $payload;
            $counter->seeded[$payload] = true;
            $expectations[] = [
                'url' => 'https://example.org/p2/'.$name.'.json',
                'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                'status' => $status,
                'headers' => $status === 200 ? ['Last-Modified: Thu, 02 Jan 2020 00:00:00 GMT'] : [],
                'body' => $status === 200 ? JsonFile::encode(['packages' => [$name => [['name' => $name, 'version' => '2.0.0']]]]) : '',
            ];
        }
        $http->expects($expectations, true);
        $stability = ['stable' => BasePackage::STABILITY_STABLE];
        $repo->loadPackages([], $stability, []);
        $counter->jsonCalls = 0;

        foreach ($cases as $name => [$status, , , $expectedCalls, $dispatchError]) {
            $counter->repositoryCalls = $counter->cacheCalls = 0;
            self::primeJsonError();
            $result = $repo->loadPackages([$name => null], $stability, []);
            $postError = \json_last_error();

            self::assertSame([$dispatchError], $http->dispatchErrors, $name);
            $http->dispatchErrors = [];
            self::assertSame($expectedCalls, $counter->repositoryCalls, $name);
            self::assertSame($expectedCalls, $counter->cacheCalls, $name);
            if ($status === 304) {
                self::assertSame(JSON_ERROR_NONE, $postError, $name);
            }
            $package = reset($result['packages']);
            self::assertNotFalse($package);
            self::assertSame($status === 200 ? '2.0.0.0' : '1.0.0.0', $package->getVersion(), $name);
        }

        self::assertGreaterThan(0, $counter->jsonCalls);
        $counter->cacheCalls = 1;
        ($counter->decodeFromRepository)($payloads['foo/canonical304']);
        self::assertSame(2, $counter->cacheCalls);
        JsonFile::parseJson($payloads['foo/canonical304']);
        self::assertSame(3, $counter->cacheCalls);
        $http->assertComplete();
        self::assertSame('', $io->getOutput());
    }

    /**
     * @return array<string, array{array<string, array{int, bool, bool, int, int}>}>
     */
    public static function provideDecodeProbeCases(): array
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('Installing the namespace probe requires an isolated process');
        }

        $cases = [
            // HTTP status, canonical tail, escaped description, decode calls, JSON error at dispatch.
            'foo/canonical200' => [200, true, false, 0, JSON_ERROR_SYNTAX],
            'foo/unicode200' => [200, true, true, 0, JSON_ERROR_SYNTAX],
            'foo/noncanonical304' => [304, false, false, 1, JSON_ERROR_NONE],
            'foo/canonical304' => [304, true, false, 1, JSON_ERROR_SYNTAX],
            'foo/unicode304' => [304, true, true, 1, JSON_ERROR_SYNTAX],
        ];
        return ['ordered metadata requests' => [$cases]];
    }

    private static function primeJsonError(): void
    {
        \json_decode('{');
        self::assertSame(JSON_ERROR_SYNTAX, \json_last_error());
    }

    public function testCorruptCacheWithValidLastModifiedTailPropagates503(): void
    {
        $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 503, [self::CONDITIONAL]),
            self::transfer(self::FOO_URL, 503),
        ]);
        $this->seedMetadata('foo/bar', self::corruptMetadata());

        $this->assertLoadFailsWith503();
        self::assertSame([], self::repositoryProperty('freshMetadataUrls')->getValue($this->metadataRepo));
        self::assertStringContainsString('could not be fully loaded', $this->metadataIO->getOutput());
    }

    /**
     * @dataProvider provideLastModifiedZeroPayloads
     */
    public function testLastModifiedZeroRejectedAndPropagates503(string $cachedJson): void
    {
        $this->initMetadataRepository([self::transfer(self::FOO_URL, 503)]);
        $this->seedMetadata('foo/bar', $cachedJson);
        $this->assertLoadFailsWith503();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideLastModifiedZeroPayloads(): array
    {
        return [
            'canonical tail last-modified zero' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last-modified":"0"}',
            ],
            'non-canonical last-modified zero' => [
                '{"last-modified":"0","packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]}}',
            ],
        ];
    }

    public function testCorruptCacheOffline499OnRecoveryDoesNotNegativeCacheAndRecoversAfterDiskRepair(): void
    {
        $http = $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 304, [self::CONDITIONAL]),
            self::transfer(self::FOO_URL, 499),
            self::transfer(self::FOO_URL, 304, ['If-Modified-Since: '.self::UPDATED]),
        ]);
        $this->seedMetadata('foo/bar', self::corruptMetadata());

        $this->assertLoads([], 'foo/bar');
        self::assertSame(2, $http->attempts);
        $this->assertMetadataCaches([], []);
        $this->seedMetadata('foo/bar', self::packageMetadata('foo/bar', '2.0.0', self::UPDATED));
        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
    }

    public function testCorruptCacheRecoveryWithNetworkDisabled(): void
    {
        if (!HttpDownloader::isCurlEnabled()) {
            $this->markTestSkipped('Needs the cURL HTTP downloader.');
        }

        $prior = Platform::getEnv('COMPOSER_DISABLE_NETWORK');
        Platform::putEnv('COMPOSER_DISABLE_NETWORK', '1');
        try {
            $config = $this->createTrackedConfig();
            $io = new BufferIO();
            $settlements = [];
            $http = $this->createSettlementSpyHttpDownloader($io, $config, $settlements);
            $this->metadataRepo = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $http);
            $this->metadataCache = $this->installCache($this->metadataRepo, $config->get('home').'/cache-repo');
            $this->seedMetadata('foo/bar', self::corruptMetadata());
            self::repositoryProperty('rootData')->setValue($this->metadataRepo, ['metadata-url' => self::METADATA_URL]);
            self::repositoryProperty('lazyProvidersUrl')->setValue($this->metadataRepo, self::METADATA_URL);

            $this->assertLoads([], 'foo/bar');
            self::assertSame([['fulfilled', 304], ['rejected', 499]], $settlements);
            $this->assertMetadataCaches([], []);
        } finally {
            if (false === $prior) {
                Platform::clearEnv('COMPOSER_DISABLE_NETWORK');
            } else {
                Platform::putEnv('COMPOSER_DISABLE_NETWORK', $prior);
            }
        }
    }

    /**
     * @dataProvider provideForced304RetryBodies
     */
    public function testCorruptCacheWithPluginConditionalHeaderReturning304OnRetryIsBoundedAndDoesNotMarkFresh(string $retryBody): void
    {
        $etag = 'If-None-Match: "etag-1"';
        $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 304, [$etag, self::CONDITIONAL]),
            self::transfer(self::FOO_URL, 304, [$etag], $retryBody),
        ]);
        $this->setPluginHeaders([$etag]);
        $this->seedMetadata('foo/bar', self::corruptMetadata());

        $this->assertLoads([], 'foo/bar');
        $this->assertMetadataCaches([], []);
        self::assertSame('', $this->metadataIO->getOutput());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideForced304RetryBodies(): array
    {
        return [
            'empty 304 body' => [''],
            'non-empty 304 body' => ['not-json'],
        ];
    }

    /**
     * @dataProvider provide404Modes
     */
    public function test200WithoutLastModifiedFollowedBy404PreservesFreshMetadataUrlsForGetFilter(bool $rejectWithException): void
    {
        $http = $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 200, [], self::packageMetadata('foo/bar', '1.0.0')),
            self::transfer(self::FOO_URL, 404),
        ], self::FILTER_ROOT);
        $http->fulfillHttpErrors = !$rejectWithException;
        // an entry cached in this run is reused without a request, so keep the second lookup on the network
        $this->metadataCache->setReadOnly(true);

        $this->assertLoads(['foo/bar' => ['1.0.0.0']], 'foo/bar');
        $this->assertLoads([], 'foo/bar');
        $this->assertMetadataCaches([self::FOO_URL => true], [self::FOO_URL => true]);
        $this->assertEmptyMalwareFilter();
        self::assertSame('', $this->metadataIO->getOutput());
    }

    public function testReadOnly200FollowedByCorruptCacheRecovery404PreservesGetFilterRouting(): void
    {
        $http = $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 200, [self::CONDITIONAL], self::packageMetadata('foo/bar', '1.0.0'), ['Last-Modified: '.self::UPDATED]),
            self::transfer(self::FOO_URL, 404),
        ], self::FILTER_ROOT);
        $http->fulfillHttpErrors = true;
        $this->seedMetadata('foo/bar', self::corruptMetadata());
        $this->metadataCache->setReadOnly(true);

        $this->assertLoads(['foo/bar' => ['1.0.0.0']], 'foo/bar');
        $this->assertMetadataCaches([self::FOO_URL => true], []);
        $this->assertLoads([], 'foo/bar');
        $this->assertMetadataCaches(['' => true], [self::FOO_URL => true]);
        $this->assertEmptyMalwareFilter();
        self::assertSame('', $this->metadataIO->getOutput());
    }

    public function testCorruptCache304OnMirrorAWithRetrySwitchedToMirrorB404InvalidatesMirrorA(): void
    {
        $mirrorA = 'https://mirror-a.example.org/p2/foo/bar.json';
        $mirrorB = 'https://mirror-b.example.org/p2/foo/bar.json';
        $http = $this->initMetadataRepository([
            self::transfer($mirrorA, 304, [self::CONDITIONAL]),
            self::transfer($mirrorB, 404),
            self::transfer($mirrorA, 200, [self::CONDITIONAL], self::packageMetadata('foo/bar', '2.0.0'), ['Last-Modified: '.self::UPDATED]),
        ]);
        $dispatches = 0;
        $this->metadataEvents->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use (&$dispatches, $mirrorA, $mirrorB): void {
            if (self::FOO_URL === $event->getProcessedUrl()) {
                $event->setProcessedUrl(++$dispatches === 2 ? $mirrorB : $mirrorA);
            }
        });
        $this->seedMetadata('foo/bar', self::corruptMetadata());

        $this->assertLoads([], 'foo/bar');
        self::assertSame(2, $http->attempts);
        $this->assertMetadataCaches([], [$mirrorB => true]);
        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
        self::assertSame('', $this->metadataIO->getOutput());
    }

    public function testConcurrent200AndCorrupt304SharingRewrittenUrlPreservesFreshMetadataForGetFilter(): void
    {
        $mirror = 'https://mirror.example.org/p2/shared.json';
        $entryUrl = 'https://example.org/foo/ok/filters.json';
        $metadata = JsonFile::encode([
            'packages' => ['foo/ok' => [['name' => 'foo/ok', 'version' => '1.0.0']]],
            'filter' => ['malware' => [['constraint' => '*', 'url' => $entryUrl, 'reason' => 'Cached shared malware entry', 'id' => 'ID-shared-malware']]],
        ]);
        $http = $this->initMetadataRepository([
            self::transfer($mirror, 200, [], $metadata, ['Last-Modified: '.self::UPDATED]),
            self::transfer($mirror, 304, [self::CONDITIONAL]),
            self::transfer($mirror, 404),
            self::transfer($mirror, 304, ['If-Modified-Since: '.self::UPDATED]),
        ], self::FILTER_ROOT);
        $http->deferFirstPair = true;
        $http->fulfillHttpErrors = true;
        $this->rewriteMetadataUrl($mirror);
        $this->seedMetadata('foo/corrupt', self::corruptMetadata('foo/corrupt'));

        $this->assertLoads(['foo/ok' => ['1.0.0.0']], 'foo/ok', 'foo/corrupt');
        self::assertSame(3, $http->attempts);
        $this->assertMetadataCaches([$mirror => true], [$mirror => true]);

        ['filter' => $filter] = $this->metadataRepo->getFilter(['foo/ok' => new Constraint('=', '1.0.0.0')], ['malware']);
        $constraint = new MatchAllConstraint();
        $constraint->setPrettyString('*');
        self::assertEquals(
            ['malware' => [new FilterListEntry('foo/ok', $constraint, 'malware', $entryUrl, 'Cached shared malware entry', 'ID-shared-malware')]],
            $filter
        );
        self::assertSame('', $this->metadataIO->getOutput());
    }

    /**
     * @dataProvider provideSameUrlRecoveryCases
     * @param non-empty-string|null $mirror
     */
    public function testConcurrentSameUrlCaseVariants200ThenCorrupt304PreservesFreshness(bool $readOnly, ?int $recoveryStatus, ?string $mirror = null): void
    {
        $url = $mirror ?? self::FOO_URL;
        $requests = [
            self::transfer($url, 200, [self::CONDITIONAL], self::packageMetadata('foo/bar', '1.0.0'), ['Last-Modified: '.self::UPDATED]),
            self::transfer($url, 304, [self::CONDITIONAL]),
        ];
        if (null !== $recoveryStatus) {
            $requests[] = self::transfer($url, $recoveryStatus);
        }
        $http = $this->initMetadataRepository($requests, self::FILTER_ROOT);
        $http->deferFirstPair = true;
        $http->fulfillHttpErrors = true;
        if (null !== $mirror) {
            $this->rewriteMetadataUrl($mirror);
        }
        $this->seedMetadata('foo/bar', self::corruptMetadata());
        $this->metadataCache->setReadOnly($readOnly);

        $this->assertLoads(['foo/bar' => $readOnly ? ['1.0.0.0'] : ['1.0.0.0', '1.0.0.0']], 'Foo/Bar', 'foo/bar');
        self::assertSame(count($requests), $http->attempts);
        $this->assertMetadataCaches([$url => true], $recoveryStatus === 404 ? [$url => true] : []);
        if (!$readOnly && null === $mirror) {
            $this->assertLoads(['foo/bar' => ['1.0.0.0']], 'foo/bar');
        } elseif ($recoveryStatus === 404) {
            $this->assertEmptyMalwareFilter();
        }
        self::assertSame('', $this->metadataIO->getOutput());
    }

    /** @return array<string, array{bool, ?int, 2?: non-empty-string}> */
    public static function provideSameUrlRecoveryCases(): array
    {
        return [
            'writable cache repaired by concurrent 200' => [false, null],
            'writable cache repaired through a rewritten URL' => [false, null, 'https://mirror-a.example.org/p2/foo/bar.json'],
            'read-only cache recovery 304' => [true, 304],
            'read-only cache recovery 404' => [true, 404],
        ];
    }

    public function testCorruptCacheDegraded503WithPluginEtag304OnRetryPropagates503(): void
    {
        $etag = 'If-None-Match: "etag-1"';
        $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 503, [$etag, self::CONDITIONAL]),
            self::transfer(self::FOO_URL, 304, [$etag]),
        ]);
        $this->setPluginHeaders([$etag]);
        $this->seedMetadata('foo/bar', self::corruptMetadata());

        $this->assertLoadFailsWith503();
        self::assertSame([], self::repositoryProperty('freshMetadataUrls')->getValue($this->metadataRepo));
        self::assertStringContainsString('could not be fully loaded', $this->metadataIO->getOutput());
    }

    public function testCorruptCache503RecoveredBy200DoesNotEmitDegradedWarningOrEnterDegradedMode(): void
    {
        $this->initMetadataRepository([
            self::transfer(self::FOO_URL, 503, [self::CONDITIONAL]),
            self::transfer(self::FOO_URL, 200, [], self::packageMetadata('foo/bar', '2.0.0'), ['Last-Modified: '.self::UPDATED]),
            self::transfer('https://example.org/p2/baz/qux.json', 503, [self::CONDITIONAL]),
        ]);
        $this->seedMetadata('foo/bar', self::corruptMetadata());
        $this->seedMetadata('baz/qux', self::packageMetadata('baz/qux', '1.0.0', self::MODIFIED));

        $this->assertLoads(['foo/bar' => ['2.0.0.0']], 'foo/bar');
        self::assertSame('', $this->metadataIO->getOutput());
        self::assertFalse(self::repositoryProperty('degradedMode')->getValue($this->metadataRepo));

        $this->assertLoads(['baz/qux' => ['1.0.0.0']], 'baz/qux');
        self::assertStringContainsString('could not be fully loaded', $this->metadataIO->getOutput());
        self::assertTrue(self::repositoryProperty('degradedMode')->getValue($this->metadataRepo));
    }

    private function createTrackedConfig(): Config
    {
        $config = FactoryMock::createConfig();
        $this->tempHomes[] = $config->get('home');

        return $config;
    }

    private function createEventDispatcher(Config $config): EventDispatcher
    {
        $composer = new PartialComposer();
        $composer->setConfig($config);
        $composer->setPackage(self::getRootPackage());

        return new EventDispatcher($composer, new NullIO(), $this->getProcessExecutorMock());
    }

    /**
     * @param list<array{url: non-empty-string, options: array<mixed>, status: int, body: string, headers: list<string>}> $requests
     * @param array<mixed> $root
     */
    private function initMetadataRepository(array $requests, array $root = []): MetadataHttpDownloader
    {
        $config = $this->createTrackedConfig();
        $this->metadataHttp = new MetadataHttpDownloader();
        $this->metadataIO = new BufferIO();
        $this->metadataEvents = $this->createEventDispatcher($config);
        $url = 'https://example.org/packages.json';
        $this->metadataRepo = new ComposerRepository(['url' => $url], $this->metadataIO, $config, $this->metadataHttp, $this->metadataEvents);
        $this->metadataCache = $this->installCache($this->metadataRepo, $config->get('home').'/cache-repo');
        $this->metadataHttp->expectedAttempts = count($requests);
        array_unshift($requests, ['url' => $url, 'body' => JsonFile::encode($root + ['metadata-url' => self::METADATA_URL])]);
        $this->metadataHttp->expects($requests, true);

        return $this->metadataHttp;
    }

    /**
     * @param non-empty-string $url
     * @param list<string> $requestHeaders
     * @param list<string> $headers
     * @return array{url: non-empty-string, options: array<mixed>, status: int, body: string, headers: list<string>}
     */
    private static function transfer(string $url, int $status, array $requestHeaders = [], string $body = '', array $headers = []): array
    {
        $options = $requestHeaders === [] ? [] : ['http' => ['header' => $requestHeaders]];

        return ['url' => $url, 'options' => $options, 'status' => $status, 'body' => $body, 'headers' => $headers];
    }

    private static function packageMetadata(string $name, string $version, ?string $modified = null): string
    {
        $data = ['packages' => [$name => [['name' => $name, 'version' => $version]]]];
        if (null !== $modified) {
            $data['last-modified'] = $modified;
        }

        return JsonFile::encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function corruptMetadata(string $name = 'foo/bar'): string
    {
        return '{"packages":{"'.$name.'":[{"last-modified":"'.self::MODIFIED.'"}';
    }

    private function seedMetadata(string $name, string $bytes): void
    {
        self::assertTrue($this->metadataCache->write('provider-'.str_replace('/', '~', $name).'.json', $bytes));
    }

    /** @param array<string, list<string>> $expectedVersions */
    private function assertLoads(array $expectedVersions, string ...$names): void
    {
        $result = $this->metadataRepo->loadPackages(array_fill_keys($names, null), ['stable' => BasePackage::STABILITY_STABLE], []);
        $versions = [];
        foreach ($result['packages'] as $package) {
            $versions[$package->getName()][] = $package->getVersion();
        }
        self::assertSame(array_keys($expectedVersions), $result['namesFound']);
        self::assertSame($expectedVersions, $versions);
    }

    /**
     * @param array<string, bool> $fresh
     * @param array<string, bool> $notFound
     */
    private function assertMetadataCaches(array $fresh, array $notFound): void
    {
        self::assertSame($fresh, self::repositoryProperty('freshMetadataUrls')->getValue($this->metadataRepo));
        self::assertSame($notFound, self::repositoryProperty('packagesNotFoundCache')->getValue($this->metadataRepo));
    }

    private function assertLoadFailsWith503(): void
    {
        try {
            $this->metadataRepo->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
            self::fail('Expected a failed metadata download');
        } catch (TransportException $e) {
            self::assertSame(503, $e->getStatusCode());
        }
    }

    private function assertEmptyMalwareFilter(): void
    {
        ['filter' => $filter] = $this->metadataRepo->getFilter(['foo/bar' => new Constraint('=', '1.0.0.0')], ['malware']);
        self::assertSame([], $filter);
    }

    /** @param non-empty-string $url */
    private function rewriteMetadataUrl(string $url): void
    {
        $this->metadataEvents->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($url): void {
            if (0 === strpos($event->getProcessedUrl(), 'https://example.org/p2/')) {
                $event->setProcessedUrl($url);
            }
        });
    }

    /** @param list<string> $headers */
    private function setPluginHeaders(array $headers): void
    {
        $this->metadataEvents->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($headers): void {
            if (self::FOO_URL === $event->getProcessedUrl()) {
                $event->setTransportOptions(['http' => ['header' => $headers]]);
            }
        });
    }

    /** @return mixed */
    private static function cachedDownload(ComposerRepository $repository, string $name)
    {
        $method = new \ReflectionMethod($repository, 'startCachedAsyncDownload');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $resolved = null;
        $method->invoke($repository, $name, $name)->then(static function ($spec) use (&$resolved): void {
            $resolved = $spec;
        });

        return $resolved;
    }

    private static function repositoryProperty(string $name): \ReflectionProperty
    {
        $property = new \ReflectionProperty(ComposerRepository::class, $name);
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property;
    }

    private function installCache(ComposerRepository $repository, string $directory): Cache
    {
        $cache = new Cache(new NullIO(), $directory, 'a-z0-9.$~_');
        $this->setRepositoryCache($repository, $cache);

        return $cache;
    }

    /**
     * @param list<array{string, int|null}> $settlements
     */
    private function createSettlementSpyHttpDownloader(BufferIO $io, Config $config, array &$settlements): HttpDownloader
    {
        return new class($io, $config, $settlements) extends HttpDownloader {
            /** @var list<array{string, int|null}> */
            private $settlements;

            /**
             * @param list<array{string, int|null}> $settlements
             */
            public function __construct(BufferIO $io, Config $config, array &$settlements)
            {
                parent::__construct($io, $config);
                $this->settlements = &$settlements;
            }

            public function add($url, $options = []): PromiseInterface
            {
                $settlements = &$this->settlements;

                return parent::add($url, $options)->then(
                    static function (Response $response) use (&$settlements): Response {
                        $settlements[] = ['fulfilled', $response->getStatusCode()];

                        return $response;
                    },
                    static function ($e) use (&$settlements): PromiseInterface {
                        $settlements[] = ['rejected', $e instanceof TransportException ? $e->getStatusCode() : null];

                        return \React\Promise\reject($e);
                    }
                );
            }
        };
    }

    private function setRepositoryCache(ComposerRepository $repository, Cache $cache): void
    {
        self::repositoryProperty('cache')->setValue($repository, $cache);
    }
}

final class MetadataHttpDownloader extends HttpDownloaderMock
{
    /** @var bool */
    public $fulfillHttpErrors = false;
    /** @var bool */
    public $deferFirstPair = false;
    /** @var int */
    public $expectedAttempts = 0;
    /** @var int */
    public $attempts = 0;
    /** @var int */
    private $rootDownloads = 0;
    /** @var list<array{Deferred<Response>, Response}> */
    private $pending = [];

    public function get($fileUrl, $options = []): Response
    {
        ++$this->rootDownloads;

        return parent::get($fileUrl, $options);
    }

    public function add(string $url, array $options = []): PromiseInterface
    {
        assert('' !== $url);
        ++$this->attempts;
        try {
            $response = parent::get($url, $options);
        } catch (TransportException $e) {
            $status = (int) $e->getCode();
            if (!$this->fulfillHttpErrors) {
                $e->setStatusCode($status);

                return \React\Promise\reject($e);
            }
            $response = new Response(['url' => $url], $status, array_values($e->getHeaders() ?? []), $e->getResponse());
        }

        if ($this->deferFirstPair && $this->attempts <= 2) {
            $deferred = new Deferred();
            $this->pending[] = [$deferred, $response];

            return $deferred->promise();
        }

        return \React\Promise\resolve($response);
    }

    public function addCopy(string $url, string $to, array $options = [])
    {
        ++$this->attempts;
        \PHPUnit\Framework\Assert::fail('Unexpected download to '.$to.' from '.$url);
    }

    public function countActiveJobs(?int $index = null): int
    {
        if ([] !== $this->pending) {
            \PHPUnit\Framework\Assert::assertCount(2, $this->pending, 'Both metadata requests must be in flight before the 200 response repairs the cache.');
            $pending = $this->pending;
            $this->pending = [];
            foreach ($pending as [$deferred, $response]) {
                $deferred->resolve($response);
            }
        }

        return 0;
    }

    public function assertComplete(): void
    {
        parent::assertComplete();
        \PHPUnit\Framework\Assert::assertSame(1, $this->rootDownloads);
        \PHPUnit\Framework\Assert::assertSame($this->expectedAttempts, $this->attempts);
    }
}
