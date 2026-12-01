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
use Composer\Plugin\PreFileDownloadEvent;
use Composer\Repository\ComposerRepository;
use Composer\Repository\RepositoryInterface;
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

class ComposerRepositoryTest extends TestCase
{
    /** @var list<string> */
    private $tempHomes = [];

    protected function tearDown(): void
    {
        foreach ($this->tempHomes as $dir) {
            self::removeDirectoryRecursively($dir);
        }
        $this->tempHomes = [];

        parent::tearDown();
    }

    private static function removeDirectoryRecursively(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }
                self::removeDirectoryRecursively($path.'/'.$entry);
            }
        }
        @rmdir($path);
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
                    'options' => ['http' => [
                        'verify_peer' => false,
                        'method' => 'POST',
                        'header' => [
                            'Content-type: application/x-www-form-urlencoded',
                        ],
                        'timeout' => 10,
                        'content' => http_build_query(['packages' => ['foo/bar']]),
                    ]],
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
                'options' => ['http' => [
                    'verify_peer' => false,
                    'method' => 'POST',
                    'header' => ['Content-type: application/x-www-form-urlencoded'],
                    'timeout' => 10,
                    'content' => http_build_query(['packages' => $batch]),
                ]],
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
                'options' => ['http' => [
                    'verify_peer' => false,
                    'method' => 'POST',
                    'header' => ['Content-type: application/x-www-form-urlencoded'],
                    'timeout' => 10,
                    'content' => http_build_query(['packages' => ['foo/bar', 'nope/missing']]),
                ]],
            ],
            [
                'url' => 'https://example.org/security-advisories',
                // foo/bar was requested by the caller and served from the cache, so returning it must not warn
                'body' => JsonFile::encode(['advisories' => ['baz/qux' => [$bazAdvisory], 'foo/bar' => [$fooAdvisory]]]),
                'options' => ['http' => [
                    'verify_peer' => false,
                    'method' => 'POST',
                    'header' => ['Content-type: application/x-www-form-urlencoded'],
                    'timeout' => 10,
                    'content' => http_build_query(['packages' => ['baz/qux']]),
                ]],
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
                    'headers' => ['Last-Modified: Tue, 01 Jan 2099 00:00:00 GMT'],
                ],
                [
                    'url' => 'https://example.org/lists/all/summary.json',
                    'body' => JsonFile::encode([
                        'filter' => [
                            'malware' => ['evil/pkg' => '*'],
                        ],
                    ]),
                    'headers' => ['Last-Modified: Tue, 01 Jan 2099 00:00:00 GMT'],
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
                    'headers' => ['Last-Modified: Tue, 01 Jan 2030 00:00:00 GMT'],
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
                ['url' => 'https://example.org/packages.json', 'body' => $packagesJsonBody, 'headers' => ['Last-Modified: Tue, 01 Jan 2030 00:00:00 GMT']],
                ['url' => 'https://example.org/lists/all/summary.json', 'body' => $summaryBody, 'headers' => ['Last-Modified: Tue, 01 Jan 2030 00:00:00 GMT']],
                ['url' => 'https://example.org/p2/evil/pkg.json', 'body' => $metadataBody, 'headers' => ['Last-Modified: Tue, 01 Jan 2030 00:00:00 GMT']],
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
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $packageCount = 15;

        $rawPayloads = [];
        $packageMap = [];
        for ($i = 0; $i < $packageCount; $i++) {
            $pkgName = 'vendor/pkg'.$i;
            $packageMap[$pkgName] = null;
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
            $rawPayloads[$pkgName] = JsonFile::encode([
                'packages' => [$pkgName => $versions],
                'last-modified' => $lastModified,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        // Baseline: live memory required to eagerly decode and pin all 15 array trees concurrently
        gc_collect_cycles();
        $beforeEager = memory_get_usage(false);
        $eagerDecoded = [];
        foreach ($rawPayloads as $pkgName => $json) {
            $eagerDecoded[$pkgName] = json_decode($json, true);
        }
        $eagerMemoryDelta = memory_get_usage(false) - $beforeEager;
        unset($eagerDecoded);
        gc_collect_cycles();

        $deferreds = [];
        $seenOptions = [];
        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $httpDownloader->expects($this->once())
            ->method('get')
            ->with('https://example.org/packages.json')
            ->willReturn(new Response(
                ['url' => 'https://example.org/packages.json'],
                200,
                [],
                JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json'])
            ));
        $httpDownloader->expects($this->exactly($packageCount))
            ->method('add')
            ->willReturnCallback(static function (string $url, array $options) use (&$deferreds, &$seenOptions): PromiseInterface {
                $seenOptions[$url] = $options;
                $deferred = new Deferred();
                $deferreds[$url] = $deferred;

                return $deferred->promise();
            });

        $inFlightMemoryDelta = null;
        $beforeDispatch = 0;
        $httpDownloader->method('countActiveJobs')
            ->willReturnCallback(static function () use (&$deferreds, &$inFlightMemoryDelta, &$beforeDispatch, $packageCount): int {
                if (count($deferreds) < $packageCount) {
                    return 0;
                }
                gc_collect_cycles();
                $inFlightMemoryDelta = memory_get_usage(false) - $beforeDispatch;

                foreach ($deferreds as $url => $deferred) {
                    assert('' !== $url);
                    self::assertSame(1, preg_match('#^https://example\.org/p2/(vendor/pkg(\d+))\.json$#', $url, $m));
                    $pkgName = $m[1];
                    $pkgIdx = (int) $m[2];
                    if ($pkgIdx % 2 === 0) {
                        $deferred->resolve(new Response(['url' => $url], 304, [], ''));
                    } else {
                        $deferred->resolve(new Response(
                            ['url' => $url],
                            200,
                            ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'],
                            JsonFile::encode(['packages' => [$pkgName => [['name' => $pkgName, 'version' => '2.0.0']]]])
                        ));
                    }
                }
                $deferreds = [];

                return 0;
            });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cacheDir = $config->get('home').'/cache-repo';
        $cache = $this->injectCountingCache($repository, $cacheDir);
        foreach ($rawPayloads as $pkgName => $json) {
            self::assertTrue($cache->write('provider-'.strtr($pkgName, '/', '~').'.json', $json));
        }
        $repository->loadPackages([], ['stable' => BasePackage::STABILITY_STABLE], []);

        gc_collect_cycles();
        $beforeDispatch = memory_get_usage(false);
        $result = $repository->loadPackages($packageMap, ['stable' => BasePackage::STABILITY_STABLE], []);

        $probeBefore = memory_get_usage(false);
        $probeBuf = str_repeat('x', 131072);
        $zendAllocActive = '0' !== getenv('USE_ZEND_ALLOC') && (memory_get_usage(false) - $probeBefore) > 0;
        unset($probeBuf);

        self::assertIsInt($inFlightMemoryDelta);
        if ($zendAllocActive) {
            self::assertGreaterThan(1024 * 1024, $eagerMemoryDelta);
            self::assertLessThan(
                (int) ($eagerMemoryDelta * 0.4),
                $inFlightMemoryDelta,
                sprintf('Pending closures pinned %d bytes vs %d bytes for eager decode', $inFlightMemoryDelta, $eagerMemoryDelta)
            );
        }

        $expectedUrls = [];
        for ($i = 0; $i < $packageCount; $i++) {
            $expectedUrls[] = 'https://example.org/p2/vendor/pkg'.$i.'.json';
        }
        self::assertCount($packageCount, $seenOptions);
        self::assertEqualsCanonicalizing($expectedUrls, array_keys($seenOptions));
        foreach ($expectedUrls as $expectedUrl) {
            self::assertSame(['http' => ['header' => ['If-Modified-Since: '.$lastModified]]], $seenOptions[$expectedUrl]);
        }

        $versionsByName = [];
        foreach ($result['packages'] as $pkg) {
            $versionsByName[$pkg->getName()][] = $pkg->getVersion();
        }
        for ($i = 0; $i < $packageCount; $i++) {
            $pkgName = 'vendor/pkg'.$i;
            self::assertArrayHasKey($pkgName, $versionsByName);
            if ($i % 2 === 0) {
                self::assertCount(250, $versionsByName[$pkgName]);
            } else {
                self::assertSame(['2.0.0.0'], $versionsByName[$pkgName]);
            }
        }
        self::assertSame('', $io->getOutput());

        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available');
        }

        // Measure peak memory in isolated PHP child subprocesses without calling memory_reset_peak_usage() in PHPUnit's process
        $peakCacheDir = $config->get('home').'/peak-cache-repo';
        $peakSeedCache = new Cache(new NullIO(), $peakCacheDir, 'a-z0-9.$~_');
        foreach ($rawPayloads as $pkgName => $json) {
            self::assertTrue($peakSeedCache->write('provider-'.strtr($pkgName, '/', '~').'.json', $json));
        }
        $probeScript = $config->get('home').'/inflight_peak_probe.php';
        $autoloadPath = dirname(__DIR__, 4).'/vendor/autoload.php';
        $probeCode = <<<'PHP'
<?php declare(strict_types=1);
require $argv[1];

use Composer\Cache;
use Composer\Config;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\BasePackage;
use Composer\Repository\ComposerRepository;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

$mode = $argv[2];
$cacheDir = $argv[3];
$packageCount = (int) $argv[4];

$config = new Config(false);
$config->merge(['config' => ['home' => dirname($cacheDir)]]);

$io = new BufferIO();
$deferreds = [];
$httpDownloader = new class($io, $config, $deferreds, $packageCount) extends HttpDownloader {
    /** @var array<string, Deferred> */
    private $deferreds;
    /** @var int */
    private $packageCount;
    /** @var int */
    public $dispatchPeak = 0;
    /** @var int */
    public $sampled = 0;

    /**
     * @param array<string, Deferred> $deferreds
     */
    public function __construct(BufferIO $io, Config $config, array &$deferreds, int $packageCount)
    {
        parent::__construct($io, $config);
        $this->deferreds = &$deferreds;
        $this->packageCount = $packageCount;
    }

    public function get($fileUrl, $options = []): Response
    {
        return new Response(
            ['url' => 'https://example.org/packages.json'],
            200,
            [],
            JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json'])
        );
    }

    public function add(string $url, array $options = []): PromiseInterface
    {
        $deferred = new Deferred();
        $this->deferreds[$url] = $deferred;

        return $deferred->promise();
    }

    public function countActiveJobs(?int $index = null): int
    {
        if (count($this->deferreds) < $this->packageCount) {
            return 0;
        }
        gc_collect_cycles();
        $this->sampled = count($this->deferreds);
        $this->dispatchPeak = memory_get_peak_usage(false);
        foreach ($this->deferreds as $url => $deferred) {
            if (1 !== preg_match('#^https://example\.org/p2/(vendor/pkg(\d+))\.json$#', $url, $m)) {
                exit(3);
            }
            $pkgName = $m[1];
            $pkgIdx = (int) $m[2];
            if ($pkgIdx % 2 === 0) {
                $deferred->resolve(new Response(['url' => $url], 304, [], ''));
            } else {
                $deferred->resolve(new Response(
                    ['url' => $url],
                    200,
                    ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'],
                    JsonFile::encode(['packages' => [$pkgName => [['name' => $pkgName, 'version' => '2.0.0']]]])
                ));
            }
        }
        $this->deferreds = [];

        return 0;
    }
};

$repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
$cache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
$ref = new \ReflectionProperty($repository, 'cache');
if (\PHP_VERSION_ID < 80100) {
    $ref->setAccessible(true);
}
$ref->setValue($repository, $cache);
$repository->loadPackages([], ['stable' => BasePackage::STABILITY_STABLE], []);

gc_collect_cycles();
$probeBefore = memory_get_usage(false);
$probeBuf = str_repeat('x', 262144);
$zendAllocActive = '0' !== getenv('USE_ZEND_ALLOC') && (memory_get_usage(false) - $probeBefore) > 0;
unset($probeBuf);
gc_collect_cycles();
$basePeak = memory_get_peak_usage(false);

if ($mode === 'eager') {
    $eager = [];
    for ($i = 0; $i < $packageCount; $i++) {
        $raw = $cache->read('provider-vendor~pkg'.$i.'.json');
        if (!is_string($raw)) {
            exit(2);
        }
        $eager[$i] = json_decode($raw, true);
    }
    $peak = memory_get_peak_usage(false);
    echo json_encode([
        'zendAllocActive' => $zendAllocActive,
        'delta' => $peak - $basePeak,
        'count' => count($eager),
    ]);
    exit(0);
}

$packageMap = [];
for ($i = 0; $i < $packageCount; $i++) {
    $packageMap['vendor/pkg'.$i] = null;
}
$repository->loadPackages($packageMap, ['stable' => BasePackage::STABILITY_STABLE], []);
if ($httpDownloader->sampled !== $packageCount) {
    fwrite(STDERR, 'Expected '.$packageCount.' sampled requests, got '.$httpDownloader->sampled);
    exit(4);
}
echo json_encode([
    'zendAllocActive' => $zendAllocActive,
    'sampled' => $httpDownloader->sampled,
    'delta' => $httpDownloader->dispatchPeak - $basePeak,
]);
PHP;
        self::assertNotFalse(file_put_contents($probeScript, $probeCode));

        $phpFinder = new PhpExecutableFinder();
        $phpArgs = array_merge([PHP_BINARY], $phpFinder->findArguments());

        $eagerProc = new Process(array_merge($phpArgs, ['-d', 'memory_limit=-1', $probeScript, $autoloadPath, 'eager', $peakCacheDir, (string) $packageCount]));
        $eagerProc->run();
        self::assertTrue($eagerProc->isSuccessful(), 'Eager peak probe failed: '.$eagerProc->getErrorOutput().$eagerProc->getOutput());
        $eagerMetrics = json_decode($eagerProc->getOutput(), true);
        self::assertIsArray($eagerMetrics);

        $dispatchProc = new Process(array_merge($phpArgs, ['-d', 'memory_limit=-1', $probeScript, $autoloadPath, 'dispatch', $peakCacheDir, (string) $packageCount]));
        $dispatchProc->run();
        self::assertTrue($dispatchProc->isSuccessful(), 'Dispatch peak probe failed: '.$dispatchProc->getErrorOutput().$dispatchProc->getOutput());
        $dispatchMetrics = json_decode($dispatchProc->getOutput(), true);
        self::assertIsArray($dispatchMetrics);
        self::assertSame($packageCount, $dispatchMetrics['sampled'] ?? null);

        if (true === ($eagerMetrics['zendAllocActive'] ?? false) && true === ($dispatchMetrics['zendAllocActive'] ?? false)) {
            self::assertGreaterThan(1024 * 1024, (int) $eagerMetrics['delta']);
            self::assertGreaterThanOrEqual(0, (int) $dispatchMetrics['delta']);
            self::assertLessThan(
                (int) ($eagerMetrics['delta'] * 0.4),
                (int) $dispatchMetrics['delta'],
                sprintf('Dispatch peak reached +%d bytes vs +%d bytes for eager decode', (int) $dispatchMetrics['delta'], (int) $eagerMetrics['delta'])
            );
        }
    }

    /**
     * @dataProvider provideCanonicalZeroDecodePayloads
     */
    public function testCanonicalCacheZeroDecodePeakMemoryOnHttp200(bool $includeUnicodeEscape): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available');
        }

        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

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

        // Measure peak memory in isolated PHP subprocesses (portable across PHP 7.2-8.5 without memory_reset_peak_usage())
        $home = $config->get('home');
        $cacheDir = $home.'/cache-repo';
        $payloadFile = $home.'/large-payload.json';
        $probeScript = $home.'/peak_probe.php';
        $autoloadPath = dirname(__DIR__, 4).'/vendor/autoload.php';

        $seedCache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
        self::assertTrue($seedCache->write('provider-vendor~large.json', $rawPayload));
        self::assertNotFalse(file_put_contents($payloadFile, $rawPayload));
        unset($rawPayload, $versions);

        $probeCode = <<<'PHP'
<?php declare(strict_types=1);
require $argv[1];

use Composer\Cache;
use Composer\Config;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\BasePackage;
use Composer\Repository\ComposerRepository;
use Composer\Test\Mock\HttpDownloaderMock;

$mode = $argv[2];
$payloadFile = $argv[3];
$cacheDir = $argv[4];
$lastModified = $argv[5];

$config = new Config(false);
$config->merge(['config' => ['home' => dirname($cacheDir)]]);

$httpDownloader = new HttpDownloaderMock();
$expectations = [
    [
        'url' => 'https://example.org/packages.json',
        'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
    ],
];
if ($mode === 'load') {
    $expectations[] = [
        'url' => 'https://example.org/p2/vendor/large.json',
        'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
        'status' => 200,
        'body' => JsonFile::encode(['packages' => ['vendor/large' => [['name' => 'vendor/large', 'version' => '2.0.0']]]]),
        'headers' => ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'],
    ];
}
$httpDownloader->expects($expectations, true);

$io = new BufferIO();
$repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
$ref = new \ReflectionProperty($repository, 'cache');
if (\PHP_VERSION_ID < 80100) {
    $ref->setAccessible(true);
}
$ref->setValue($repository, new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_'));
$repository->loadPackages([], ['stable' => BasePackage::STABILITY_STABLE], []);

gc_collect_cycles();
$probeBefore = memory_get_usage(false);
$probeBuf = str_repeat('x', 262144);
$zendAllocActive = '0' !== getenv('USE_ZEND_ALLOC') && (memory_get_usage(false) - $probeBefore) > 0;
unset($probeBuf);
gc_collect_cycles();
$basePeak = memory_get_peak_usage(false);

if ($mode === 'decode') {
    $raw = file_get_contents($payloadFile);
    if (false === $raw) {
        fwrite(STDERR, 'Failed to read payload');
        exit(2);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        fwrite(STDERR, 'Failed to decode payload');
        exit(3);
    }
    $peak = memory_get_peak_usage(false);
    echo json_encode([
        'zendAllocActive' => $zendAllocActive,
        'basePeak' => $basePeak,
        'peak' => $peak,
        'delta' => $peak - $basePeak,
        'count' => count($decoded['packages']['vendor/large'] ?? []),
    ]);
    exit(0);
}

$result = $repository->loadPackages(['vendor/large' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
$peak = memory_get_peak_usage(false);
$expProp = new \ReflectionProperty(HttpDownloaderMock::class, 'expectations');
if (\PHP_VERSION_ID < 80100) {
    $expProp->setAccessible(true);
}
$remaining = $expProp->getValue($httpDownloader);
$firstPkg = reset($result['packages']);
echo json_encode([
    'zendAllocActive' => $zendAllocActive,
    'basePeak' => $basePeak,
    'peak' => $peak,
    'delta' => $peak - $basePeak,
    'namesFound' => $result['namesFound'],
    'version' => false !== $firstPkg ? $firstPkg->getVersion() : null,
    'remainingExpectations' => is_array($remaining) ? count($remaining) : -1,
    'output' => $io->getOutput(),
]);
PHP;
        self::assertNotFalse(file_put_contents($probeScript, $probeCode));

        $phpFinder = new PhpExecutableFinder();
        $phpArgs = array_merge([PHP_BINARY], $phpFinder->findArguments());

        $decodeProcess = new Process(array_merge($phpArgs, ['-d', 'memory_limit=-1', $probeScript, $autoloadPath, 'decode', $payloadFile, $cacheDir, $lastModified]));
        $decodeProcess->run();
        self::assertTrue($decodeProcess->isSuccessful(), 'Decode probe failed: '.$decodeProcess->getErrorOutput().$decodeProcess->getOutput());
        $decodeMetrics = json_decode($decodeProcess->getOutput(), true);
        self::assertIsArray($decodeMetrics);
        self::assertSame(3300, $decodeMetrics['count'] ?? null);

        $loadProcess = new Process(array_merge($phpArgs, ['-d', 'memory_limit=-1', $probeScript, $autoloadPath, 'load', $payloadFile, $cacheDir, $lastModified]));
        $loadProcess->run();
        self::assertTrue($loadProcess->isSuccessful(), 'Load probe failed: '.$loadProcess->getErrorOutput().$loadProcess->getOutput());
        $loadMetrics = json_decode($loadProcess->getOutput(), true);
        self::assertIsArray($loadMetrics);

        self::assertSame(['vendor/large'], $loadMetrics['namesFound'] ?? null);
        self::assertSame('2.0.0.0', $loadMetrics['version'] ?? null);
        self::assertSame(0, $loadMetrics['remainingExpectations'] ?? null);
        self::assertSame('', $loadMetrics['output'] ?? null);
        if (true !== ($decodeMetrics['zendAllocActive'] ?? false) || true !== ($loadMetrics['zendAllocActive'] ?? false)) {
            self::markTestSkipped('Zend memory allocation tracking is unavailable');
        }

        self::assertGreaterThan(4 * 1024 * 1024, (int) $decodeMetrics['delta']);
        self::assertLessThan(
            (int) ($decodeMetrics['delta'] * 0.4),
            (int) $loadMetrics['delta'],
            sprintf('HTTP 200 run peaked at +%d bytes (peak %d) vs +%d bytes (peak %d) for single json_decode', (int) $loadMetrics['delta'], (int) $loadMetrics['peak'], (int) $decodeMetrics['delta'], (int) $decodeMetrics['peak'])
        );
        self::assertLessThan((int) $decodeMetrics['peak'], (int) $loadMetrics['peak']);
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

    public function testStartCachedAsyncDownload304DecodesCapturedSnapshotEvenIfCacheEvictedOrReplacedMidFlight(): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 304,
                    'body' => '',
                ],
                [
                    'url' => 'https://example.org/p2/baz/qux.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 304,
                    'body' => '',
                ],
            ],
            true
        );

        $dispatcher = $this->createEventDispatcher($config);
        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', JsonFile::encode([
            'packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]],
            'last-modified' => $lastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        self::assertTrue($cache->write('provider-baz~qux.json', JsonFile::encode([
            'packages' => ['baz/qux' => [['name' => 'baz/qux', 'version' => '1.0.0']]],
            'last-modified' => $lastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        // Evict one file and overwrite the other mid-flight to verify the captured raw snapshot is decoded
        $evictedCount = 0;
        $replacedCount = 0;
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($cache, $lastModified, &$evictedCount, &$replacedCount): void {
            if ($event->getProcessedUrl() === 'https://example.org/p2/foo/bar.json') {
                self::assertTrue($cache->remove('provider-foo~bar.json'));
                $evictedCount++;
            } elseif ($event->getProcessedUrl() === 'https://example.org/p2/baz/qux.json') {
                self::assertTrue($cache->write('provider-baz~qux.json', JsonFile::encode([
                    'packages' => ['baz/qux' => [['name' => 'baz/qux', 'version' => '9.9.9']]],
                    'last-modified' => $lastModified,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                $replacedCount++;
            }
        });

        $result = $repository->loadPackages(['foo/bar' => null, 'baz/qux' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(1, $evictedCount);
        self::assertSame(1, $replacedCount);
        self::assertCount(2, $attemptedAdds);
        self::assertCount(2, $result['packages']);
        $versions = [];
        foreach ($result['packages'] as $pkg) {
            $versions[$pkg->getName()] = $pkg->getVersion();
        }
        self::assertSame(['foo/bar' => '1.0.0.0', 'baz/qux' => '1.0.0.0'], $versions);

        // Verify startCachedAsyncDownload() reports the 'cached file (...)' source string on a digest-matching fresh hit
        self::assertTrue($cache->write('provider-foo~bar.json', JsonFile::encode([
            'packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]],
            'last-modified' => $lastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        $method = new \ReflectionMethod($repository, 'startCachedAsyncDownload');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $spec = null;
        $method->invoke($repository, 'foo/bar', 'foo/bar')->then(static function ($resolved) use (&$spec): void {
            $spec = $resolved;
        });
        self::assertIsArray($spec);
        self::assertSame('cached file (provider-foo~bar.json originating from https://example.org/p2/foo/bar.json)', $spec[1]);
        self::assertSame('', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    /**
     * @dataProvider provideNonCanonicalLastModifiedCases
     */
    public function testStartCachedAsyncDownloadNonCanonicalCachedJsonExtractsLastModifiedAndServes304(string $cachedJson, ?string $expectedHeaderValue): void
    {
        $config = $this->createTrackedConfig();
        $expectedOptions = null === $expectedHeaderValue
            ? []
            : ['http' => ['header' => ['If-Modified-Since: '.$expectedHeaderValue]]];

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                null !== $expectedHeaderValue
                    ? [
                        'url' => 'https://example.org/p2/foo/bar.json',
                        'options' => $expectedOptions,
                        'status' => 304,
                        'body' => '',
                    ]
                    : [
                        'url' => 'https://example.org/p2/foo/bar.json',
                        'options' => [],
                        'status' => 200,
                        'body' => JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '2.0.0']]]]),
                    ],
            ],
            true
        );

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', $cachedJson));

        $result = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $result['packages']);
        self::assertSame(null !== $expectedHeaderValue ? '1.0.0.0' : '2.0.0.0', reset($result['packages'])->getVersion());
        self::assertCount(1, $attemptedAdds);
        self::assertSame($expectedOptions, $attemptedAdds[0]['options']);
        self::assertSame('', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function provideNonCanonicalLastModifiedCases(): array
    {
        $lm = 'Tue, 01 Jan 2030 00:00:00 GMT';

        return [
            'non-tail last-modified' => [
                '{"last-modified":"'.$lm.'","packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]}}',
                $lm,
            ],
            'escaped slash in value' => [
                '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last-modified":"Tue, 01 Jan 2030 00:00:00 \\/ GMT"}',
                'Tue, 01 Jan 2030 00:00:00 / GMT',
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
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 304,
                    'body' => '',
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => [],
                    'status' => 200,
                    'body' => JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '2.0.0']]]]),
                    'headers' => ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'],
                ],
            ],
            true
        );

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        // Corrupt/truncated JSON whose tail still matches the fast-path regex
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$lastModified.'"}'));

        $result = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/bar'], $result['namesFound']);
        self::assertCount(1, $result['packages']);
        self::assertSame('2.0.0.0', reset($result['packages'])->getVersion());
        self::assertCount(2, $attemptedAdds);
        self::assertSame([], $attemptedAdds[1]['options']);

        // Cache on disk is repaired and subsequent lookup serves 2.0.0 without another recovery fetch
        $repairedRaw = $cache->read('provider-foo~bar.json');
        self::assertIsString($repairedRaw);
        $repairedDecoded = json_decode($repairedRaw, true);
        self::assertIsArray($repairedDecoded);
        self::assertSame('2.0.0', $repairedDecoded['packages']['foo/bar'][0]['version'] ?? null);

        $second = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/bar'], $second['namesFound']);
        self::assertCount(1, $second['packages']);
        self::assertSame('2.0.0.0', reset($second['packages'])->getVersion());
        self::assertCount(2, $attemptedAdds);
        self::assertSame('', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testKnown404ShortCircuitsBeforeCacheRead(): void
    {
        $config = $this->createTrackedConfig();

        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $httpDownloader->expects($this->never())->method('add');

        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], new NullIO(), $config, $httpDownloader);
        $reflLazy = new \ReflectionProperty($repository, 'lazyProvidersUrl');
        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        if (\PHP_VERSION_ID < 80100) {
            $reflLazy->setAccessible(true);
            $reflNotFound->setAccessible(true);
        }
        $reflLazy->setValue($repository, 'https://example.org/p2/%package%.json');
        $reflNotFound->setValue($repository, ['https://example.org/p2/foo/missing.json' => true]);

        $mockCache = $this->getMockBuilder(Cache::class)->disableOriginalConstructor()->getMock();
        $mockCache->expects($this->never())->method('read');
        $this->setRepositoryCache($repository, $mockCache);

        $method = new \ReflectionMethod($repository, 'startCachedAsyncDownload');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $resolved = null;
        $promise = $method->invoke($repository, 'foo/missing', 'foo/missing');
        $promise->then(static function ($spec) use (&$resolved): void {
            $resolved = $spec;
        });

        self::assertSame([null, 'downloaded file (https://example.org/p2/foo/missing.json)'], $resolved);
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

    public function testHttp503DegradedFallbackServesCapturedSnapshotEvenIfCacheEvictedOrReplacedMidFlight(): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
                [
                    'url' => 'https://example.org/p2/baz/qux.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
            ],
            true
        );

        $dispatcher = $this->createEventDispatcher($config);
        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', JsonFile::encode([
            'packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]],
            'last-modified' => $lastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        self::assertTrue($cache->write('provider-baz~qux.json', JsonFile::encode([
            'packages' => ['baz/qux' => [['name' => 'baz/qux', 'version' => '1.0.0']]],
            'last-modified' => $lastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        // Evict one file and overwrite the other mid-flight before HTTP 503 rejection
        $evictedCount = 0;
        $replacedCount = 0;
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($cache, $lastModified, &$evictedCount, &$replacedCount): void {
            if ($event->getProcessedUrl() === 'https://example.org/p2/foo/bar.json') {
                self::assertTrue($cache->remove('provider-foo~bar.json'));
                $evictedCount++;
            } elseif ($event->getProcessedUrl() === 'https://example.org/p2/baz/qux.json') {
                self::assertTrue($cache->write('provider-baz~qux.json', JsonFile::encode([
                    'packages' => ['baz/qux' => [['name' => 'baz/qux', 'version' => '9.9.9']]],
                    'last-modified' => $lastModified,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                $replacedCount++;
            }
        });

        $result = $repository->loadPackages(['foo/bar' => null, 'baz/qux' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(1, $evictedCount);
        self::assertSame(1, $replacedCount);
        self::assertCount(2, $attemptedAdds);
        self::assertCount(2, $result['packages']);
        $versions = [];
        foreach ($result['packages'] as $pkg) {
            $versions[$pkg->getName()] = $pkg->getVersion();
        }
        self::assertSame(['foo/bar' => '1.0.0.0', 'baz/qux' => '1.0.0.0'], $versions);
        self::assertStringContainsString('could not be fully loaded', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testUnicodeEscapedLastModifiedKeyDegradedFallbackOn503(): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
            ],
            true
        );

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write(
            'provider-foo~bar.json',
            '{"packages":{"foo/bar":[{"name":"foo/bar","version":"1.0.0"}]},"last\\u002dmodified":"'.$lastModified.'"}'
        ));

        $result = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $attemptedAdds);
        self::assertCount(1, $result['packages']);
        self::assertSame('1.0.0.0', reset($result['packages'])->getVersion());
        self::assertStringContainsString('could not be fully loaded', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testPluginConditionalHeader304WithoutCachedLastModifiedDecodesValidAndReturnsEmptyOnCorrupt(): void
    {
        $config = $this->createTrackedConfig();

        $pluginHeaders = ['If-None-Match: "etag-1"', 'Authorization: Bearer plugin-token'];
        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://mirror.example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => $pluginHeaders]],
                    'status' => 304,
                    'body' => '',
                ],
                [
                    'url' => 'https://mirror.example.org/p2/baz/corrupt.json',
                    'options' => ['http' => ['header' => $pluginHeaders]],
                    'status' => 304,
                    'body' => '',
                ],
            ],
            true
        );

        $dispatcher = $this->createEventDispatcher($config);
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($pluginHeaders): void {
            $url = $event->getProcessedUrl();
            if (0 === strpos($url, 'https://example.org/p2/')) {
                $event->setProcessedUrl(str_replace('https://example.org/p2/', 'https://mirror.example.org/p2/', $url));
                $event->setTransportOptions(['http' => ['header' => $pluginHeaders]]);
            }
        });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', JsonFile::encode([
            'packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        self::assertTrue($cache->write('provider-baz~corrupt.json', '{corrupt json'));

        // Valid cache without last-modified: lazily decoded on plugin-conditioned 304
        $validResult = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/bar'], $validResult['namesFound']);
        self::assertCount(1, $validResult['packages']);
        self::assertSame('1.0.0.0', reset($validResult['packages'])->getVersion());
        self::assertCount(1, $attemptedAdds);

        // Corrupt cache without last-modified: does not trigger corrupt-tail retry (no Composer If-Modified-Since was sent)
        $corruptResult = $repository->loadPackages(['baz/corrupt' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['namesFound' => [], 'packages' => []], $corruptResult);
        self::assertCount(2, $attemptedAdds);
        self::assertSame('', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testJsonDecodeCallCountsInSeparateProcess(): void
    {
        $reflMethod = new \ReflectionMethod(ComposerRepository::class, 'startCachedAsyncDownload');
        $fileName = $reflMethod->getFileName();
        $startLine = $reflMethod->getStartLine();
        $endLine = $reflMethod->getEndLine();
        self::assertIsString($fileName);
        self::assertIsInt($startLine);
        self::assertIsInt($endLine);
        $sourceLines = file($fileName);
        self::assertIsArray($sourceLines);
        $methodSource = implode('', array_slice($sourceLines, $startLine - 1, $endLine - $startLine + 1));
        self::assertSame(0, preg_match('/\\\\json_decode\s*\(/i', $methodSource), 'startCachedAsyncDownload() must call unqualified json_decode() so the namespace probe counts every cache decode');
        self::assertSame(0, preg_match('/\b(?:parseJson|decodeJson)\s*\(/i', $methodSource), 'startCachedAsyncDownload() must not bypass the namespace json_decode() probe via JsonFile/Response decode helpers');

        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available');
        }

        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $cacheDir = $config->get('home').'/cache-repo';
        $probeScript = $config->get('home').'/json_decode_count_probe.php';
        $autoloadPath = dirname(__DIR__, 4).'/vendor/autoload.php';

        $probeCode = <<<'PHP'
<?php declare(strict_types=1);

namespace Composer\Repository {
    function json_decode($json, $assoc = false, $depth = 512, $options = 0)
    {
        $GLOBALS['__composer_test_json_decode_count'] = ($GLOBALS['__composer_test_json_decode_count'] ?? 0) + 1;
        if (is_string($json) && isset($GLOBALS['__composer_test_seeded_payloads'][$json])) {
            $GLOBALS['__composer_test_cache_json_decode_count'] = ($GLOBALS['__composer_test_cache_json_decode_count'] ?? 0) + 1;
        }

        return \json_decode($json, $assoc, $depth, $options);
    }
}

namespace Composer\Json {
    function json_decode($json, $assoc = false, $depth = 512, $options = 0)
    {
        $GLOBALS['__composer_test_json_ns_calls'] = ($GLOBALS['__composer_test_json_ns_calls'] ?? 0) + 1;
        if (is_string($json) && isset($GLOBALS['__composer_test_seeded_payloads'][$json])) {
            $GLOBALS['__composer_test_cache_json_decode_count'] = ($GLOBALS['__composer_test_cache_json_decode_count'] ?? 0) + 1;
        }

        return \json_decode($json, $assoc, $depth, $options);
    }
}

namespace {
    require $argv[1];

    $cacheDir = $argv[2];
    $lastModified = $argv[3];

    if (class_exists(\Composer\Repository\ComposerRepository::class, false)) {
        fwrite(STDERR, 'ComposerRepository was already loaded before installing json_decode probe');
        exit(2);
    }
    if (class_exists(\Composer\Json\JsonFile::class, false)) {
        fwrite(STDERR, 'JsonFile was already loaded before installing json_decode probe');
        exit(2);
    }

    $config = new \Composer\Config(false);
    $config->merge(['config' => ['home' => dirname($cacheDir)]]);

    $dispatchLastErrors = [];
    $expected = [
        'https://example.org/p2/foo/canonical200.json' => new \Composer\Util\Http\Response(
            ['url' => 'https://example.org/p2/foo/canonical200.json'],
            200,
            ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'],
            \Composer\Json\JsonFile::encode(['packages' => ['foo/canonical200' => [['name' => 'foo/canonical200', 'version' => '2.0.0']]]])
        ),
        'https://example.org/p2/foo/unicode200.json' => new \Composer\Util\Http\Response(
            ['url' => 'https://example.org/p2/foo/unicode200.json'],
            200,
            ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'],
            \Composer\Json\JsonFile::encode(['packages' => ['foo/unicode200' => [['name' => 'foo/unicode200', 'version' => '2.0.0']]]])
        ),
        'https://example.org/p2/foo/noncanonical304.json' => new \Composer\Util\Http\Response(
            ['url' => 'https://example.org/p2/foo/noncanonical304.json'],
            304,
            [],
            ''
        ),
        'https://example.org/p2/foo/canonical304.json' => new \Composer\Util\Http\Response(
            ['url' => 'https://example.org/p2/foo/canonical304.json'],
            304,
            [],
            ''
        ),
        'https://example.org/p2/foo/unicode304.json' => new \Composer\Util\Http\Response(
            ['url' => 'https://example.org/p2/foo/unicode304.json'],
            304,
            [],
            ''
        ),
    ];

    $io = new \Composer\IO\BufferIO();
    $httpDownloader = new class($io, $config, $expected, $dispatchLastErrors, $lastModified) extends \Composer\Util\HttpDownloader {
        /** @var array<string, \Composer\Util\Http\Response> */
        private $expected;
        /** @var list<int> */
        private $dispatchLastErrors;
        /** @var string */
        private $lastModified;
        /** @var int */
        public $dispatched = 0;

        /**
         * @param array<string, \Composer\Util\Http\Response> $expected
         * @param list<int> $dispatchLastErrors
         */
        public function __construct(\Composer\IO\BufferIO $io, \Composer\Config $config, array &$expected, array &$dispatchLastErrors, string $lastModified)
        {
            parent::__construct($io, $config);
            $this->expected = &$expected;
            $this->dispatchLastErrors = &$dispatchLastErrors;
            $this->lastModified = $lastModified;
        }

        public function get($fileUrl, $options = []): \Composer\Util\Http\Response
        {
            return new \Composer\Util\Http\Response(
                ['url' => 'https://example.org/packages.json'],
                200,
                [],
                \Composer\Json\JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json'])
            );
        }

        public function add($fileUrl, $options = []): \React\Promise\PromiseInterface
        {
            $this->dispatchLastErrors[] = \json_last_error();
            $this->dispatched++;
            if ($options !== ['http' => ['header' => ['If-Modified-Since: '.$this->lastModified]]]) {
                fwrite(STDERR, 'Unexpected options for '.$fileUrl.': '.var_export($options, true));
                exit(3);
            }
            if (!isset($this->expected[$fileUrl])) {
                fwrite(STDERR, 'Unexpected URL: '.$fileUrl);
                exit(4);
            }
            $resp = $this->expected[$fileUrl];
            unset($this->expected[$fileUrl]);

            return \React\Promise\resolve($resp);
        }

        public function countActiveJobs(?int $index = null): int
        {
            return 0;
        }
    };

    $repository = new \Composer\Repository\ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
    $cache = new \Composer\Cache(new \Composer\IO\NullIO(), $cacheDir, 'a-z0-9.$~_');
    $refCache = new \ReflectionProperty($repository, 'cache');
    if (\PHP_VERSION_ID < 80100) {
        $refCache->setAccessible(true);
    }
    $refCache->setValue($repository, $cache);

    $seeded = [
        'provider-foo~canonical200.json' => '{"packages":{"foo/canonical200":[{"name":"foo/canonical200","version":"1.0.0"}]},"last-modified":"'.$lastModified.'"}',
        'provider-foo~unicode200.json' => '{"packages":{"foo/unicode200":[{"name":"foo/unicode200","version":"1.0.0","description":"caf\\u00e9"}]},"last-modified":"'.$lastModified.'"}',
        'provider-foo~noncanonical304.json' => '{"last-modified":"'.$lastModified.'","packages":{"foo/noncanonical304":[{"name":"foo/noncanonical304","version":"1.0.0"}]}}',
        'provider-foo~canonical304.json' => '{"packages":{"foo/canonical304":[{"name":"foo/canonical304","version":"1.0.0"}]},"last-modified":"'.$lastModified.'"}',
        'provider-foo~unicode304.json' => '{"packages":{"foo/unicode304":[{"name":"foo/unicode304","version":"1.0.0","description":"caf\\u00e9"}]},"last-modified":"'.$lastModified.'"}',
    ];
    $GLOBALS['__composer_test_seeded_payloads'] = [];
    foreach ($seeded as $key => $payload) {
        $cache->write($key, $payload);
        $GLOBALS['__composer_test_seeded_payloads'][$payload] = true;
    }

    // Load packages.json first so probe counts only startCachedAsyncDownload()
    $repository->loadPackages([], ['stable' => \Composer\Package\BasePackage::STABILITY_STABLE], []);

    $cases = ['foo/canonical200', 'foo/unicode200', 'foo/noncanonical304', 'foo/canonical304', 'foo/unicode304'];
    $counts = [];
    $cacheCounts = [];
    $versions = [];
    $postErrors = [];
    $GLOBALS['__composer_test_json_ns_calls'] = 0;
    foreach ($cases as $pkgName) {
        $GLOBALS['__composer_test_json_decode_count'] = 0;
        $GLOBALS['__composer_test_cache_json_decode_count'] = 0;
        \json_decode('{');
        if (\JSON_ERROR_SYNTAX !== \json_last_error()) {
            fwrite(STDERR, 'Failed to prime JSON_ERROR_SYNTAX sentinel');
            exit(5);
        }
        $res = $repository->loadPackages([$pkgName => null], ['stable' => \Composer\Package\BasePackage::STABILITY_STABLE], []);
        $counts[$pkgName] = (int) $GLOBALS['__composer_test_json_decode_count'];
        $cacheCounts[$pkgName] = (int) $GLOBALS['__composer_test_cache_json_decode_count'];
        $postErrors[$pkgName] = \json_last_error();
        $first = reset($res['packages']);
        $versions[$pkgName] = false !== $first ? $first->getVersion() : null;
    }

    // Positive control: duplicate decodes in both Composer\Repository and Composer\Json are counted
    $GLOBALS['__composer_test_cache_json_decode_count'] = 1;
    \Composer\Repository\json_decode($seeded['provider-foo~canonical304.json'], true);
    $positiveRepoCount = (int) $GLOBALS['__composer_test_cache_json_decode_count'];
    \Composer\Json\JsonFile::parseJson($seeded['provider-foo~canonical304.json']);
    $positiveJsonFileCount = (int) $GLOBALS['__composer_test_cache_json_decode_count'];

    echo \json_encode([
        'counts' => $counts,
        'cacheCounts' => $cacheCounts,
        'jsonNsCalls' => (int) $GLOBALS['__composer_test_json_ns_calls'],
        'positiveRepoCount' => $positiveRepoCount,
        'positiveJsonFileCount' => $positiveJsonFileCount,
        'versions' => $versions,
        'dispatchLastErrors' => $dispatchLastErrors,
        'postErrors' => $postErrors,
        'dispatched' => $httpDownloader->dispatched,
        'remaining' => count($expected),
        'output' => $io->getOutput(),
    ]);
}
PHP;
        self::assertNotFalse(file_put_contents($probeScript, $probeCode));

        $phpFinder = new PhpExecutableFinder();
        $phpArgs = array_merge([PHP_BINARY], $phpFinder->findArguments());
        $process = new Process(array_merge($phpArgs, [$probeScript, $autoloadPath, $cacheDir, $lastModified]));
        $process->run();
        self::assertTrue($process->isSuccessful(), 'json_decode count probe failed: '.$process->getErrorOutput().$process->getOutput());

        $metrics = json_decode($process->getOutput(), true);
        self::assertIsArray($metrics);
        $expectedCounts = [
            'foo/canonical200' => 0,
            'foo/unicode200' => 0,
            'foo/noncanonical304' => 1,
            'foo/canonical304' => 1,
            'foo/unicode304' => 1,
        ];
        self::assertSame($expectedCounts, $metrics['counts'] ?? null);
        self::assertSame($expectedCounts, $metrics['cacheCounts'] ?? null);
        self::assertGreaterThan(0, (int) ($metrics['jsonNsCalls'] ?? 0));
        self::assertSame(2, $metrics['positiveRepoCount'] ?? null);
        self::assertSame(3, $metrics['positiveJsonFileCount'] ?? null);
        self::assertSame(
            [
                'foo/canonical200' => '2.0.0.0',
                'foo/unicode200' => '2.0.0.0',
                'foo/noncanonical304' => '1.0.0.0',
                'foo/canonical304' => '1.0.0.0',
                'foo/unicode304' => '1.0.0.0',
            ],
            $metrics['versions'] ?? null
        );
        self::assertSame(
            [JSON_ERROR_SYNTAX, JSON_ERROR_SYNTAX, JSON_ERROR_NONE, JSON_ERROR_SYNTAX, JSON_ERROR_SYNTAX],
            $metrics['dispatchLastErrors'] ?? null
        );
        self::assertSame(JSON_ERROR_NONE, $metrics['postErrors']['foo/canonical304'] ?? null);
        self::assertSame(JSON_ERROR_NONE, $metrics['postErrors']['foo/unicode304'] ?? null);
        self::assertSame(5, $metrics['dispatched'] ?? null);
        self::assertSame(0, $metrics['remaining'] ?? null);
        self::assertSame('', $metrics['output'] ?? null);
    }

    public function testCorruptCacheWithValidLastModifiedTailPropagates503(): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$lastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => [],
                    'status' => 503,
                    'body' => '',
                ],
            ],
            true
        );

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$lastModified.'"}'));

        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
        }

        $caught = null;
        try {
            $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        } catch (TransportException $e) {
            $caught = $e;
        }
        self::assertInstanceOf(TransportException::class, $caught);
        self::assertSame(503, $caught->getStatusCode());
        self::assertCount(2, $attemptedAdds);
        self::assertSame([], $attemptedAdds[1]['options']);
        self::assertSame([], $reflFresh->getValue($repository));
        self::assertStringContainsString('could not be fully loaded', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    /**
     * @dataProvider provideLastModifiedZeroPayloads
     */
    public function testLastModifiedZeroRejectedAndPropagates503(string $cachedJson): void
    {
        $config = $this->createTrackedConfig();

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => [],
                    'status' => 503,
                    'body' => '',
                ],
            ],
            true
        );

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', $cachedJson));

        $caught = null;
        try {
            $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        } catch (TransportException $e) {
            $caught = $e;
        }
        self::assertInstanceOf(TransportException::class, $caught);
        self::assertSame(503, $caught->getStatusCode());
        self::assertCount(1, $attemptedAdds);
        self::assertSame([], $attemptedAdds[0]['options']);
        $httpDownloader->assertComplete();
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
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $repairedLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';

        /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds */
        $attemptedAdds = new \ArrayObject();
        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $httpDownloader->expects($this->once())
            ->method('get')
            ->with('https://example.org/packages.json')
            ->willReturn(new Response(
                ['url' => 'https://example.org/packages.json'],
                200,
                [],
                JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json'])
            ));
        $httpDownloader->expects($this->exactly(3))
            ->method('add')
            ->willReturnCallback(static function (string $url, array $options = []) use ($attemptedAdds, $lastModified, $repairedLastModified): PromiseInterface {
                assert('' !== $url);
                $index = $attemptedAdds->count();
                $attemptedAdds->append(['url' => $url, 'options' => $options]);
                if (0 === $index) {
                    self::assertSame('https://example.org/p2/foo/bar.json', $url);
                    self::assertSame(['http' => ['header' => ['If-Modified-Since: '.$lastModified]]], $options);

                    return \React\Promise\resolve(new Response(['url' => $url], 304, [], ''));
                }
                if (1 === $index) {
                    self::assertSame('https://example.org/p2/foo/bar.json', $url);
                    self::assertSame([], $options);
                    $offline = new TransportException('Network disabled, request canceled', 499);
                    $offline->setStatusCode(499);

                    return \React\Promise\reject($offline);
                }
                self::assertSame('https://example.org/p2/foo/bar.json', $url);
                self::assertSame(['http' => ['header' => ['If-Modified-Since: '.$repairedLastModified]]], $options);

                return \React\Promise\resolve(new Response(['url' => $url], 304, [], ''));
            });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$lastModified.'"}'));

        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        if (\PHP_VERSION_ID < 80100) {
            $reflNotFound->setAccessible(true);
            $reflFresh->setAccessible(true);
        }

        // Offline 499 during corrupt-cache recovery returns empty without negative-caching packagesNotFoundCache
        $first = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['namesFound' => [], 'packages' => []], $first);
        self::assertSame(2, $attemptedAdds->count());
        self::assertSame([], $reflNotFound->getValue($repository));
        self::assertSame([], $reflFresh->getValue($repository));

        // After another process repairs the cache file on disk, the next lookup reads disk again and loads 2.0.0
        self::assertTrue($cache->write('provider-foo~bar.json', JsonFile::encode([
            'packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '2.0.0']]],
            'last-modified' => $repairedLastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        $second = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/bar'], $second['namesFound']);
        self::assertCount(1, $second['packages']);
        self::assertSame('2.0.0.0', reset($second['packages'])->getVersion());
        self::assertSame(3, $attemptedAdds->count());

        // Also exercise a real COMPOSER_DISABLE_NETWORK=1 HttpDownloader when cURL is enabled
        if (HttpDownloader::isCurlEnabled()) {
            $prevDisableNetwork = Platform::getEnv('COMPOSER_DISABLE_NETWORK');
            Platform::putEnv('COMPOSER_DISABLE_NETWORK', '1');
            try {
                $offlineConfig = $this->createTrackedConfig();
                $offlineIo = new BufferIO();
                /** @var list<array{string, int|null}> $offlineSettlements */
                $offlineSettlements = [];
                $offlineDownloader = $this->createSettlementSpyHttpDownloader($offlineIo, $offlineConfig, $offlineSettlements);
                $offlineRepo = new ComposerRepository(['url' => 'https://example.org/packages.json'], $offlineIo, $offlineConfig, $offlineDownloader);
                $offlineCache = $this->injectCountingCache($offlineRepo, $offlineConfig->get('home').'/cache-repo');
                self::assertTrue($offlineCache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$lastModified.'"}'));

                $reflRoot = new \ReflectionProperty($offlineRepo, 'rootData');
                $reflLazy = new \ReflectionProperty($offlineRepo, 'lazyProvidersUrl');
                if (\PHP_VERSION_ID < 80100) {
                    $reflRoot->setAccessible(true);
                    $reflLazy->setAccessible(true);
                }
                $reflRoot->setValue($offlineRepo, ['metadata-url' => 'https://example.org/p2/%package%.json']);
                $reflLazy->setValue($offlineRepo, 'https://example.org/p2/%package%.json');

                $offlineRes = $offlineRepo->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
                self::assertSame(['namesFound' => [], 'packages' => []], $offlineRes);
                self::assertSame([['fulfilled', 304], ['rejected', 499]], $offlineSettlements);
                self::assertSame([], $reflNotFound->getValue($offlineRepo));
                self::assertSame([], $reflFresh->getValue($offlineRepo));
            } finally {
                if (false === $prevDisableNetwork) {
                    Platform::clearEnv('COMPOSER_DISABLE_NETWORK');
                } else {
                    Platform::putEnv('COMPOSER_DISABLE_NETWORK', $prevDisableNetwork);
                }
            }
        }
    }

    /**
     * @dataProvider provideForced304RetryBodies
     */
    public function testCorruptCacheWithPluginConditionalHeaderReturning304OnRetryIsBoundedAndDoesNotMarkFresh(string $retryBody): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-None-Match: "etag-1"', 'If-Modified-Since: '.$lastModified]]],
                    'status' => 304,
                    'body' => '',
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-None-Match: "etag-1"']]],
                    'status' => 304,
                    'body' => $retryBody,
                ],
            ],
            true
        );

        $dispatcher = $this->createEventDispatcher($config);
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event): void {
            if ($event->getProcessedUrl() === 'https://example.org/p2/foo/bar.json') {
                $event->setTransportOptions(['http' => ['header' => ['If-None-Match: "etag-1"']]]);
            }
        });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$lastModified.'"}'));

        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
            $reflNotFound->setAccessible(true);
        }

        $result = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['namesFound' => [], 'packages' => []], $result);
        self::assertCount(2, $attemptedAdds);
        self::assertSame([], $reflFresh->getValue($repository));
        self::assertSame([], $reflNotFound->getValue($repository));
        self::assertSame('', $io->getOutput());
        $httpDownloader->assertComplete();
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
        $config = $this->createTrackedConfig();

        /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds */
        $attemptedAdds = new \ArrayObject();
        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $httpDownloader->expects($this->once())
            ->method('get')
            ->with('https://example.org/packages.json')
            ->willReturn(new Response(
                ['url' => 'https://example.org/packages.json'],
                200,
                [],
                JsonFile::encode([
                    'metadata-url' => 'https://example.org/p2/%package%.json',
                    'filter' => [
                        'metadata' => true,
                        'api-url' => 'https://example.org/filter-api.json',
                        'lists' => ['malware' => ['enabled' => true]],
                    ],
                ])
            ));
        $httpDownloader->expects($this->never())->method('addCopy');
        $httpDownloader->expects($this->exactly(2))
            ->method('add')
            ->willReturnCallback(static function (string $url, array $options = []) use ($attemptedAdds, $rejectWithException): PromiseInterface {
                assert('' !== $url);
                $index = $attemptedAdds->count();
                $attemptedAdds->append(['url' => $url, 'options' => $options]);
                self::assertSame('https://example.org/p2/foo/bar.json', $url);
                self::assertSame([], $options);

                if (0 === $index) {
                    return \React\Promise\resolve(new Response(
                        ['url' => $url],
                        200,
                        [],
                        JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]]])
                    ));
                }

                if ($rejectWithException) {
                    $notFound = new TransportException('The "'.$url.'" file could not be downloaded (HTTP/1.1 404 Not Found)', 404);
                    $notFound->setStatusCode(404);

                    return \React\Promise\reject($notFound);
                }

                return \React\Promise\resolve(new Response(['url' => $url], 404, [], ''));
            });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $this->injectCountingCache($repository, $config->get('home').'/cache-repo');

        // 1) 200 without Last-Modified sets freshMetadataUrls[$url] = true
        $first = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $first['packages']);
        self::assertSame('1.0.0.0', reset($first['packages'])->getVersion());

        // 2) Subsequent lookup bypasses shortcut (no last-modified) and receives 404; freshMetadataUrls remains preserved
        $second = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['namesFound' => [], 'packages' => []], $second);

        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
            $reflNotFound->setAccessible(true);
        }
        self::assertSame(['https://example.org/p2/foo/bar.json' => true], $reflFresh->getValue($repository));
        self::assertSame(['https://example.org/p2/foo/bar.json' => true], $reflNotFound->getValue($repository));

        // 3) getFilter() sees non-empty freshMetadataUrls, skips api-url, and short-circuits on packagesNotFoundCache
        ['filter' => $filter] = $repository->getFilter(['foo/bar' => new Constraint('=', '1.0.0.0')], ['malware']);
        self::assertSame([], $filter);
        self::assertSame(2, $attemptedAdds->count());
        self::assertSame('', $io->getOutput());
    }

    public function testReadOnly200FollowedByCorruptCacheRecovery404PreservesGetFilterRouting(): void
    {
        $config = $this->createTrackedConfig();
        $staleLastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $freshLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';

        /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds */
        $attemptedAdds = new \ArrayObject();
        $httpDownloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $httpDownloader->expects($this->once())
            ->method('get')
            ->with('https://example.org/packages.json')
            ->willReturn(new Response(
                ['url' => 'https://example.org/packages.json'],
                200,
                [],
                JsonFile::encode([
                    'metadata-url' => 'https://example.org/p2/%package%.json',
                    'filter' => [
                        'metadata' => true,
                        'api-url' => 'https://example.org/filter-api.json',
                        'lists' => ['malware' => ['enabled' => true]],
                    ],
                ])
            ));
        $httpDownloader->expects($this->never())->method('addCopy');
        $httpDownloader->expects($this->exactly(2))
            ->method('add')
            ->willReturnCallback(static function (string $url, array $options = []) use ($attemptedAdds, $staleLastModified, $freshLastModified): PromiseInterface {
                assert('' !== $url);
                $index = $attemptedAdds->count();
                $attemptedAdds->append(['url' => $url, 'options' => $options]);
                self::assertSame('https://example.org/p2/foo/bar.json', $url);

                if (0 === $index) {
                    self::assertSame(['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]], $options);

                    return \React\Promise\resolve(new Response(
                        ['url' => $url],
                        200,
                        ['Last-Modified: '.$freshLastModified],
                        JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]]])
                    ));
                }

                self::assertSame([], $options);

                return \React\Promise\resolve(new Response(['url' => $url], 404, [], ''));
            });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cacheDir = $config->get('home').'/cache-repo';
        $writableCache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
        self::assertTrue($writableCache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$staleLastModified.'"}'));
        $this->setRepositoryCache($repository, new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_', null, true));

        // 1) Read-only cache 200 marks URL fresh while leaving corrupt bytes on disk
        $first = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $first['packages']);
        self::assertSame('1.0.0.0', reset($first['packages'])->getVersion());
        $reflFresh1 = new \ReflectionProperty($repository, 'freshMetadataUrls');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh1->setAccessible(true);
        }
        self::assertSame(['https://example.org/p2/foo/bar.json' => true], $reflFresh1->getValue($repository));

        // 2) Second lookup detects corruption, preserves '' routing sentinel, and recovery gets 404
        $second = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['namesFound' => [], 'packages' => []], $second);
        $reflFresh2 = new \ReflectionProperty($repository, 'freshMetadataUrls');
        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh2->setAccessible(true);
            $reflNotFound->setAccessible(true);
        }
        self::assertSame(['' => true], $reflFresh2->getValue($repository));
        self::assertSame(['https://example.org/p2/foo/bar.json' => true], $reflNotFound->getValue($repository));

        // 3) getFilter() sees non-empty freshMetadataUrls, skips api-url, and short-circuits on packagesNotFoundCache
        ['filter' => $filter] = $repository->getFilter(['foo/bar' => new Constraint('=', '1.0.0.0')], ['malware']);
        self::assertSame([], $filter);
        self::assertSame(2, $attemptedAdds->count());
        self::assertSame('', $io->getOutput());
    }

    public function testCorruptCache304OnMirrorAWithRetrySwitchedToMirrorB404InvalidatesMirrorA(): void
    {
        $config = $this->createTrackedConfig();
        $staleLastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $healedLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                // 1) Initial conditional request to Mirror A returns 304 for corrupt disk cache
                [
                    'url' => 'https://mirror-a.example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]],
                    'status' => 304,
                    'body' => '',
                ],
                // 2) Corrupt-cache force-refresh switches to Mirror B, which returns 404
                [
                    'url' => 'https://mirror-b.example.org/p2/foo/bar.json',
                    'options' => [],
                    'status' => 404,
                    'body' => '',
                ],
                // 3) Next lookup switches back to Mirror A; Mirror A was invalidated so HTTP is sent and heals cache
                [
                    'url' => 'https://mirror-a.example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]],
                    'status' => 200,
                    'body' => JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '2.0.0']]]]),
                    'headers' => ['Last-Modified: '.$healedLastModified],
                ],
            ],
            true
        );

        /** @var \ArrayObject<string, int> $dispatchSeq */
        $dispatchSeq = new \ArrayObject(['n' => 0]);
        $dispatcher = $this->createEventDispatcher($config);
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($dispatchSeq): void {
            $url = $event->getProcessedUrl();
            if (0 === strpos($url, 'https://example.org/p2/')) {
                $n = ($dispatchSeq['n'] ?? 0) + 1;
                $dispatchSeq['n'] = $n;
                $host = 2 === $n ? 'https://mirror-b.example.org/p2/' : 'https://mirror-a.example.org/p2/';
                $event->setProcessedUrl($host.substr($url, strlen('https://example.org/p2/')));
            }
        });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$staleLastModified.'"}'));

        // 1) Mirror A returns 304 -> corrupt detected -> Mirror A invalidated -> retry hits Mirror B (404)
        $first = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['namesFound' => [], 'packages' => []], $first);
        self::assertCount(2, $attemptedAdds);
        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
        }
        self::assertSame([], $reflFresh->getValue($repository));

        // 2) Next lookup back to Mirror A contacts Mirror A over HTTP and heals cache with 2.0.0
        $second = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $second['packages']);
        self::assertSame('2.0.0.0', reset($second['packages'])->getVersion());
        self::assertCount(3, $attemptedAdds);
        self::assertSame('', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testConcurrent200AndCorrupt304SharingRewrittenUrlPreservesFreshMetadataForGetFilter(): void
    {
        $config = $this->createTrackedConfig();
        $staleLastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $freshLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';
        $sharedUrl = 'https://mirror.example.org/p2/shared.json';

        $io = new BufferIO();
        /** @var list<Deferred<Response>> $deferreds */
        $deferreds = [];
        /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds */
        $attemptedAdds = new \ArrayObject();
        $httpDownloader = new class($io, $config, $deferreds, $attemptedAdds, $sharedUrl, $freshLastModified) extends HttpDownloader {
            /** @var list<Deferred<Response>> */
            private $deferreds;
            /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> */
            private $attemptedAdds;
            /** @var non-empty-string */
            private $sharedUrl;
            /** @var string */
            private $freshLastModified;
            /** @var int */
            private $getCount = 0;

            /**
             * @param list<Deferred<Response>> $deferreds
             * @param \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds
             * @param non-empty-string $sharedUrl
             */
            public function __construct(BufferIO $io, Config $config, array &$deferreds, \ArrayObject $attemptedAdds, string $sharedUrl, string $freshLastModified)
            {
                parent::__construct($io, $config);
                $this->deferreds = &$deferreds;
                $this->attemptedAdds = $attemptedAdds;
                $this->sharedUrl = $sharedUrl;
                $this->freshLastModified = $freshLastModified;
            }

            public function get($fileUrl, $options = []): Response
            {
                $this->getCount++;
                if (1 !== $this->getCount || 'https://example.org/packages.json' !== $fileUrl) {
                    throw new \RuntimeException('Unexpected get() call: '.$fileUrl);
                }

                return new Response(
                    ['url' => 'https://example.org/packages.json'],
                    200,
                    [],
                    JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'api-url' => 'https://example.org/filter-api.json',
                            'lists' => ['malware' => ['enabled' => true]],
                        ],
                    ])
                );
            }

            public function add($fileUrl, $options = []): PromiseInterface
            {
                assert('' !== $fileUrl);
                $callIndex = $this->attemptedAdds->count();
                $this->attemptedAdds->append(['url' => $fileUrl, 'options' => $options]);

                // Calls 0 & 1 are the concurrent initial requests; hold both in flight before settling
                if ($callIndex < 2) {
                    /** @var Deferred<Response> $deferred */
                    $deferred = new Deferred();
                    $this->deferreds[] = $deferred;

                    return $deferred->promise();
                }

                // Call 2 is the corrupt-cache recovery force-refresh -> 404
                if (2 === $callIndex) {
                    return \React\Promise\resolve(new Response(['url' => $fileUrl], 404, [], ''));
                }

                // Call 3 is getFilter() per-package metadata lookup for foo/ok -> 304 (serves cached filter entry)
                return \React\Promise\resolve(new Response(['url' => $fileUrl], 304, [], ''));
            }

            public function countActiveJobs(?int $index = null): int
            {
                if ([] === $this->deferreds) {
                    return 0;
                }
                $pending = $this->deferreds;
                $this->deferreds = [];

                // Settle Request 1 (foo/ok) with 200 BEFORE Request 2 (foo/corrupt) settles with 304
                $pending[0]->resolve(new Response(
                    ['url' => $this->sharedUrl],
                    200,
                    ['Last-Modified: '.$this->freshLastModified],
                    JsonFile::encode([
                        'packages' => ['foo/ok' => [['name' => 'foo/ok', 'version' => '1.0.0']]],
                        'filter' => [
                            'malware' => [[
                                'constraint' => '*',
                                'url' => 'https://example.org/foo/ok/filters.json',
                                'reason' => 'Cached shared malware entry',
                                'id' => 'ID-shared-malware',
                            ]],
                        ],
                    ])
                ));
                $pending[1]->resolve(new Response(['url' => $this->sharedUrl], 304, [], ''));

                return 0;
            }
        };

        $dispatcher = $this->createEventDispatcher($config);
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($sharedUrl): void {
            if (0 === strpos($event->getProcessedUrl(), 'https://example.org/p2/')) {
                $event->setProcessedUrl($sharedUrl);
            }
        });

        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~corrupt.json', '{"packages":{"foo/corrupt":[{"last-modified":"'.$staleLastModified.'"}'));

        // Both requests dispatch concurrently while freshMetadataUrls is empty; Request 1 completes 200 before Request 2 gets corrupt 304 -> 404
        $loaded = $repository->loadPackages(['foo/ok' => null, 'foo/corrupt' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/ok'], $loaded['namesFound']);
        self::assertCount(1, $loaded['packages']);
        self::assertSame('1.0.0.0', reset($loaded['packages'])->getVersion());
        self::assertSame(
            [
                ['url' => $sharedUrl, 'options' => []],
                ['url' => $sharedUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]]],
                ['url' => $sharedUrl, 'options' => []],
            ],
            $attemptedAdds->getArrayCopy()
        );

        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
            $reflNotFound->setAccessible(true);
        }
        self::assertSame([$sharedUrl => true], $reflFresh->getValue($repository));
        self::assertSame([$sharedUrl => true], $reflNotFound->getValue($repository));

        // getFilter() sees non-empty freshMetadataUrls, skips api-url, and serves foo/ok's cached filter entry
        ['filter' => $filter] = $repository->getFilter(['foo/ok' => new Constraint('=', '1.0.0.0')], ['malware']);
        $expectedConstraint = new MatchAllConstraint();
        $expectedConstraint->setPrettyString('*');
        self::assertEquals(
            ['malware' => [new FilterListEntry('foo/ok', $expectedConstraint, 'malware', 'https://example.org/foo/ok/filters.json', 'Cached shared malware entry', 'ID-shared-malware')]],
            $filter
        );
        self::assertSame(
            [
                ['url' => $sharedUrl, 'options' => []],
                ['url' => $sharedUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]]],
                ['url' => $sharedUrl, 'options' => []],
                ['url' => $sharedUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$freshLastModified]]]],
            ],
            $attemptedAdds->getArrayCopy()
        );
        self::assertSame('', $io->getOutput());
    }

    /**
     * @dataProvider provideSameUrlRecoveryCases
     */
    public function testConcurrentSameUrlCaseVariants200ThenCorrupt304PreservesFreshness(bool $readOnlyCache, ?int $recoveryStatus): void
    {
        $config = $this->createTrackedConfig();
        $staleLastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $freshLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';
        $targetUrl = 'https://example.org/p2/foo/bar.json';

        $io = new BufferIO();
        /** @var list<Deferred<Response>> $deferreds */
        $deferreds = [];
        /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds */
        $attemptedAdds = new \ArrayObject();
        $httpDownloader = new class($io, $config, $deferreds, $attemptedAdds, $targetUrl, $freshLastModified, $recoveryStatus) extends HttpDownloader {
            /** @var list<Deferred<Response>> */
            private $deferreds;
            /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> */
            private $attemptedAdds;
            /** @var non-empty-string */
            private $targetUrl;
            /** @var string */
            private $freshLastModified;
            /** @var int|null */
            private $recoveryStatus;
            /** @var int */
            private $getCount = 0;

            /**
             * @param list<Deferred<Response>> $deferreds
             * @param \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds
             * @param non-empty-string $targetUrl
             */
            public function __construct(BufferIO $io, Config $config, array &$deferreds, \ArrayObject $attemptedAdds, string $targetUrl, string $freshLastModified, ?int $recoveryStatus)
            {
                parent::__construct($io, $config);
                $this->deferreds = &$deferreds;
                $this->attemptedAdds = $attemptedAdds;
                $this->targetUrl = $targetUrl;
                $this->freshLastModified = $freshLastModified;
                $this->recoveryStatus = $recoveryStatus;
            }

            public function get($fileUrl, $options = []): Response
            {
                $this->getCount++;
                if (1 !== $this->getCount || 'https://example.org/packages.json' !== $fileUrl) {
                    throw new \RuntimeException('Unexpected get() call: '.$fileUrl);
                }

                return new Response(
                    ['url' => 'https://example.org/packages.json'],
                    200,
                    [],
                    JsonFile::encode([
                        'metadata-url' => 'https://example.org/p2/%package%.json',
                        'filter' => [
                            'metadata' => true,
                            'api-url' => 'https://example.org/filter-api.json',
                            'lists' => ['malware' => ['enabled' => true]],
                        ],
                    ])
                );
            }

            public function add($fileUrl, $options = []): PromiseInterface
            {
                assert('' !== $fileUrl);
                $callIndex = $this->attemptedAdds->count();
                $this->attemptedAdds->append(['url' => $fileUrl, 'options' => $options]);

                if ($callIndex < 2) {
                    /** @var Deferred<Response> $deferred */
                    $deferred = new Deferred();
                    $this->deferreds[] = $deferred;

                    return $deferred->promise();
                }

                if (2 === $callIndex) {
                    if (null === $this->recoveryStatus) {
                        $outage = new TransportException('Unexpected 3rd HTTP request during writable cache repair', 503);
                        $outage->setStatusCode(503);

                        return \React\Promise\reject($outage);
                    }

                    return \React\Promise\resolve(new Response(['url' => $fileUrl], $this->recoveryStatus, [], ''));
                }

                throw new \RuntimeException('Unexpected extra HTTP request #'.$callIndex.' for '.$fileUrl);
            }

            public function countActiveJobs(?int $index = null): int
            {
                if ([] === $this->deferreds) {
                    return 0;
                }
                $pending = $this->deferreds;
                $this->deferreds = [];

                // Request 1 settles 200 (marking $targetUrl fresh and repairing writable disk) before Request 2 settles corrupt 304
                $pending[0]->resolve(new Response(
                    ['url' => $this->targetUrl],
                    200,
                    ['Last-Modified: '.$this->freshLastModified],
                    JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]]])
                ));
                $pending[1]->resolve(new Response(['url' => $this->targetUrl], 304, [], ''));

                return 0;
            }
        };

        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cacheDir = $config->get('home').'/cache-repo';
        $seedCache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
        self::assertTrue($seedCache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$staleLastModified.'"}'));
        if ($readOnlyCache) {
            $this->setRepositoryCache($repository, new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_', null, true));
        } else {
            $this->injectCountingCache($repository, $cacheDir);
        }

        // Case-variant names normalize to the same URL and dispatch concurrently before either settles
        $loaded = $repository->loadPackages(['Foo/Bar' => null, 'foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/bar'], $loaded['namesFound']);

        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        $reflNotFound = new \ReflectionProperty($repository, 'packagesNotFoundCache');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
            $reflNotFound->setAccessible(true);
        }
        $expectedInitialAdds = [
            ['url' => $targetUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]]],
            ['url' => $targetUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]]],
        ];

        if (!$readOnlyCache) {
            // Writable cache repaired by Request 1's 200: Request 2 re-reads repaired disk cache and loads 1.0.0 with 0 extra HTTP requests
            self::assertCount(2, $loaded['packages']);
            foreach ($loaded['packages'] as $pkg) {
                self::assertSame('1.0.0.0', $pkg->getVersion());
            }
            self::assertSame($expectedInitialAdds, $attemptedAdds->getArrayCopy());
            self::assertSame([$targetUrl => true], $reflFresh->getValue($repository));
            self::assertSame([], $reflNotFound->getValue($repository));

            $cached = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
            self::assertSame(['foo/bar'], $cached['namesFound']);
            self::assertCount(1, $cached['packages']);
            self::assertSame('1.0.0.0', reset($cached['packages'])->getVersion());
            self::assertSame($expectedInitialAdds, $attemptedAdds->getArrayCopy());
        } else {
            // Read-only cache remains corrupt on disk: Request 2 issues 3rd unconditional retry while preserving freshMetadataUrls[$targetUrl]
            self::assertCount(1, $loaded['packages']);
            self::assertSame('1.0.0.0', reset($loaded['packages'])->getVersion());
            $expectedThreeAdds = array_merge($expectedInitialAdds, [['url' => $targetUrl, 'options' => []]]);
            self::assertSame($expectedThreeAdds, $attemptedAdds->getArrayCopy());
            self::assertSame([$targetUrl => true], $reflFresh->getValue($repository));

            if (404 === $recoveryStatus) {
                self::assertSame([$targetUrl => true], $reflNotFound->getValue($repository));
                ['filter' => $filter] = $repository->getFilter(['foo/bar' => new Constraint('=', '1.0.0.0')], ['malware']);
                self::assertSame([], $filter);
                self::assertSame($expectedThreeAdds, $attemptedAdds->getArrayCopy());
            } else {
                self::assertSame([], $reflNotFound->getValue($repository));
            }
        }
        self::assertSame('', $io->getOutput());
    }

    /**
     * @return array<string, array{bool, int|null}>
     */
    public static function provideSameUrlRecoveryCases(): array
    {
        return [
            'writable cache repaired by concurrent 200 avoids 3rd request' => [false, null],
            'read-only cache recovery 304 preserves freshMetadataUrls' => [true, 304],
            'read-only cache recovery 404 preserves freshMetadataUrls and records not-found' => [true, 404],
        ];
    }

    public function testCorruptCacheDegraded503WithPluginEtag304OnRetryPropagates503(): void
    {
        $config = $this->createTrackedConfig();
        $lastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $targetUrl = 'https://example.org/p2/foo/bar.json';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                [
                    'url' => $targetUrl,
                    'options' => ['http' => ['header' => ['If-None-Match: "etag-1"', 'If-Modified-Since: '.$lastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
                [
                    'url' => $targetUrl,
                    'options' => ['http' => ['header' => ['If-None-Match: "etag-1"']]],
                    'status' => 304,
                    'body' => '',
                ],
            ],
            true
        );

        $dispatcher = $this->createEventDispatcher($config);
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($targetUrl): void {
            if ($event->getProcessedUrl() === $targetUrl) {
                $event->setTransportOptions(['http' => ['header' => ['If-None-Match: "etag-1"']]]);
            }
        });

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$lastModified.'"}'));

        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
        }

        $caught = null;
        try {
            $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        } catch (TransportException $e) {
            $caught = $e;
        }
        self::assertInstanceOf(TransportException::class, $caught);
        self::assertSame(503, $caught->getStatusCode());
        self::assertSame(
            [
                ['url' => $targetUrl, 'options' => ['http' => ['header' => ['If-None-Match: "etag-1"', 'If-Modified-Since: '.$lastModified]]]],
                ['url' => $targetUrl, 'options' => ['http' => ['header' => ['If-None-Match: "etag-1"']]]],
            ],
            $attemptedAdds
        );
        self::assertSame([], $reflFresh->getValue($repository));
        self::assertStringContainsString('could not be fully loaded', $io->getOutput());
        $httpDownloader->assertComplete();
    }

    public function testConcurrentRewrittenUrlSameCacheKeyRepairedBy200AvoidsThirdRequest(): void
    {
        $config = $this->createTrackedConfig();
        $staleLastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $freshLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';
        $mirrorUrl = 'https://mirror-a.example.org/p2/foo/bar.json';

        $io = new BufferIO();
        /** @var list<Deferred<Response>> $deferreds */
        $deferreds = [];
        /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds */
        $attemptedAdds = new \ArrayObject();
        $httpDownloader = new class($io, $config, $deferreds, $attemptedAdds, $mirrorUrl, $freshLastModified) extends HttpDownloader {
            /** @var list<Deferred<Response>> */
            private $deferreds;
            /** @var \ArrayObject<int, array{url: string, options: array<mixed>}> */
            private $attemptedAdds;
            /** @var non-empty-string */
            private $mirrorUrl;
            /** @var string */
            private $freshLastModified;
            /** @var int */
            private $getCount = 0;

            /**
             * @param list<Deferred<Response>> $deferreds
             * @param \ArrayObject<int, array{url: string, options: array<mixed>}> $attemptedAdds
             * @param non-empty-string $mirrorUrl
             */
            public function __construct(BufferIO $io, Config $config, array &$deferreds, \ArrayObject $attemptedAdds, string $mirrorUrl, string $freshLastModified)
            {
                parent::__construct($io, $config);
                $this->deferreds = &$deferreds;
                $this->attemptedAdds = $attemptedAdds;
                $this->mirrorUrl = $mirrorUrl;
                $this->freshLastModified = $freshLastModified;
            }

            public function get($fileUrl, $options = []): Response
            {
                $this->getCount++;
                if (1 !== $this->getCount || 'https://example.org/packages.json' !== $fileUrl) {
                    throw new \RuntimeException('Unexpected get() call: '.$fileUrl);
                }

                return new Response(
                    ['url' => 'https://example.org/packages.json'],
                    200,
                    [],
                    JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json'])
                );
            }

            public function add($fileUrl, $options = []): PromiseInterface
            {
                assert('' !== $fileUrl);
                $callIndex = $this->attemptedAdds->count();
                $this->attemptedAdds->append(['url' => $fileUrl, 'options' => $options]);

                if ($callIndex < 2) {
                    /** @var Deferred<Response> $deferred */
                    $deferred = new Deferred();
                    $this->deferreds[] = $deferred;

                    return $deferred->promise();
                }

                $outage = new TransportException('Unexpected 3rd HTTP request during rewritten-URL cache repair', 503);
                $outage->setStatusCode(503);

                return \React\Promise\reject($outage);
            }

            public function countActiveJobs(?int $index = null): int
            {
                if ([] === $this->deferreds) {
                    return 0;
                }
                $pending = $this->deferreds;
                $this->deferreds = [];

                // Request 1 (rewritten to Mirror A) repairs disk via 200 before Request 2 (also Mirror A) settles corrupt 304
                $pending[0]->resolve(new Response(
                    ['url' => $this->mirrorUrl],
                    200,
                    ['Last-Modified: '.$this->freshLastModified],
                    JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '1.0.0']]]])
                ));
                $pending[1]->resolve(new Response(['url' => $this->mirrorUrl], 304, [], ''));

                return 0;
            }
        };

        $dispatcher = $this->createEventDispatcher($config);
        $dispatcher->addListener(PluginEvents::PRE_FILE_DOWNLOAD, static function (PreFileDownloadEvent $event) use ($mirrorUrl): void {
            if ('https://example.org/p2/foo/bar.json' === $event->getProcessedUrl()) {
                $event->setProcessedUrl($mirrorUrl);
            }
        });

        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader, $dispatcher);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$staleLastModified.'"}'));

        $loaded = $repository->loadPackages(['Foo/Bar' => null, 'foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertSame(['foo/bar'], $loaded['namesFound']);
        self::assertCount(2, $loaded['packages']);
        foreach ($loaded['packages'] as $pkg) {
            self::assertSame('1.0.0.0', $pkg->getVersion());
        }
        self::assertSame(
            [
                ['url' => $mirrorUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]]],
                ['url' => $mirrorUrl, 'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]]],
            ],
            $attemptedAdds->getArrayCopy()
        );
        $reflFresh = new \ReflectionProperty($repository, 'freshMetadataUrls');
        if (\PHP_VERSION_ID < 80100) {
            $reflFresh->setAccessible(true);
        }
        self::assertSame([$mirrorUrl => true], $reflFresh->getValue($repository));
        self::assertSame('', $io->getOutput());
    }

    public function testCorruptCache503RecoveredBy200DoesNotEmitDegradedWarningOrEnterDegradedMode(): void
    {
        $config = $this->createTrackedConfig();
        $staleLastModified = 'Tue, 01 Jan 2030 00:00:00 GMT';
        $freshLastModified = 'Wed, 02 Jan 2030 00:00:00 GMT';

        $attemptedAdds = [];
        $httpDownloader = $this->createTrackingHttpDownloader($attemptedAdds);
        $httpDownloader->expects(
            [
                [
                    'url' => 'https://example.org/packages.json',
                    'body' => JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']),
                ],
                // 1) Corrupt cache hits 503 on Attempt 1, then recovers cleanly via 200 on Attempt 2
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
                [
                    'url' => 'https://example.org/p2/foo/bar.json',
                    'options' => [],
                    'status' => 200,
                    'body' => JsonFile::encode(['packages' => ['foo/bar' => [['name' => 'foo/bar', 'version' => '2.0.0']]]]),
                    'headers' => ['Last-Modified: '.$freshLastModified],
                ],
                // 2) Subsequent genuine 503 on valid cache DOES emit degraded warning and enter degraded mode
                [
                    'url' => 'https://example.org/p2/baz/qux.json',
                    'options' => ['http' => ['header' => ['If-Modified-Since: '.$staleLastModified]]],
                    'status' => 503,
                    'body' => '',
                ],
            ],
            true
        );

        $io = new BufferIO();
        $repository = new ComposerRepository(['url' => 'https://example.org/packages.json'], $io, $config, $httpDownloader);
        $cache = $this->injectCountingCache($repository, $config->get('home').'/cache-repo');
        self::assertTrue($cache->write('provider-foo~bar.json', '{"packages":{"foo/bar":[{"last-modified":"'.$staleLastModified.'"}'));
        self::assertTrue($cache->write('provider-baz~qux.json', JsonFile::encode([
            'packages' => ['baz/qux' => [['name' => 'baz/qux', 'version' => '1.0.0']]],
            'last-modified' => $staleLastModified,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

        $first = $repository->loadPackages(['foo/bar' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $first['packages']);
        self::assertSame('2.0.0.0', reset($first['packages'])->getVersion());
        self::assertSame('', $io->getOutput());
        $reflDegraded1 = new \ReflectionProperty($repository, 'degradedMode');
        if (\PHP_VERSION_ID < 80100) {
            $reflDegraded1->setAccessible(true);
        }
        self::assertFalse($reflDegraded1->getValue($repository));

        $second = $repository->loadPackages(['baz/qux' => null], ['stable' => BasePackage::STABILITY_STABLE], []);
        self::assertCount(1, $second['packages']);
        self::assertSame('1.0.0.0', reset($second['packages'])->getVersion());
        self::assertStringContainsString('could not be fully loaded', $io->getOutput());
        $reflDegraded2 = new \ReflectionProperty($repository, 'degradedMode');
        if (\PHP_VERSION_ID < 80100) {
            $reflDegraded2->setAccessible(true);
        }
        self::assertTrue($reflDegraded2->getValue($repository));
        $httpDownloader->assertComplete();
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
     * @param list<array{url: string, options: array<mixed>}> $attemptedAdds
     */
    private function createTrackingHttpDownloader(array &$attemptedAdds): HttpDownloaderMock
    {
        return new class($attemptedAdds) extends HttpDownloaderMock {
            /** @var list<array{url: string, options: array<mixed>}> */
            public $attemptedAdds;

            /**
             * @param list<array{url: string, options: array<mixed>}> $attemptedAdds
             */
            public function __construct(array &$attemptedAdds)
            {
                parent::__construct();
                $this->attemptedAdds = &$attemptedAdds;
            }

            public function add(string $url, array $options = []): PromiseInterface
            {
                $this->attemptedAdds[] = ['url' => $url, 'options' => $options];

                try {
                    return parent::add($url, $options);
                } catch (TransportException $e) {
                    if (null === $e->getStatusCode() && $e->getCode() > 0) {
                        $e->setStatusCode((int) $e->getCode());
                    }

                    return \React\Promise\reject($e);
                }
            }
        };
    }

    /**
     * @param array<string, int> $readCounts
     */
    private function injectCountingCache(ComposerRepository $repository, string $cacheDir, array &$readCounts = []): Cache
    {
        $cache = new class(new NullIO(), $cacheDir, 'a-z0-9.$~_', $readCounts) extends Cache {
            /** @var array<string, int> */
            private $readCounts;

            /**
             * @param array<string, int> $readCounts
             */
            public function __construct(NullIO $io, string $cacheDir, string $allowlist, array &$readCounts)
            {
                parent::__construct($io, $cacheDir, $allowlist);
                $this->readCounts = &$readCounts;
            }

            /**
             * @return string|false
             */
            public function read(string $file)
            {
                $this->readCounts[$file] = ($this->readCounts[$file] ?? 0) + 1;

                return parent::read($file);
            }
        };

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
        $ref = new \ReflectionProperty($repository, 'cache');
        if (\PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        $ref->setValue($repository, $cache);
    }
}
