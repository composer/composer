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

use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Dumper\ArrayDumper;
use Composer\Package\Link;
use Composer\Package\Version\VersionParser;
use Composer\Test\TestCase;

final class ArrayLoaderTest extends TestCase
{
    /**
     * @var ArrayLoader
     */
    private $loader;

    public function setUp(): void
    {
        $this->loader = new ArrayLoader(null);
    }

    public function testLoadPackagesSharesLinksWithoutSharingSelfVersionLinks(): void
    {
        $config = ['name' => 'vendor/package', 'version' => '1.0.0'];
        foreach (['require', 'require-dev', 'conflict', 'provide', 'replace'] as $type) {
            $config[$type] = ['VENDOR/dep' => '^1.0', 'vendor/self' => 'self.version'];
        }
        $nextConfig = $config;
        $nextConfig['version'] = '2.0.0';

        [$first, $second] = $this->loader->loadPackages([$config, $nextConfig]);

        foreach ([
            [$first->getRequires(), $second->getRequires()],
            [$first->getDevRequires(), $second->getDevRequires()],
            [$first->getConflicts(), $second->getConflicts()],
            [$first->getProvides(), $second->getProvides()],
            [$first->getReplaces(), $second->getReplaces()],
        ] as [$firstLinks, $secondLinks]) {
            self::assertSame($firstLinks['vendor/dep'], $secondLinks['vendor/dep']);
            self::assertSame('vendor/dep', $firstLinks['vendor/dep']->getTarget());
            self::assertNotSame($firstLinks['vendor/self'], $secondLinks['vendor/self']);
            self::assertSame('1.0.0', $firstLinks['vendor/self']->getConstraint()->getPrettyString());
            self::assertSame('2.0.0', $secondLinks['vendor/self']->getConstraint()->getPrettyString());
        }

        self::assertNotSame($first->getRequires()['vendor/dep'], $first->getProvides()['vendor/dep']);
    }

    public function testSelfVersion(): void
    {
        $config = [
            'name' => 'A',
            'version' => '1.2.3.4',
            'replace' => [
                'foo' => 'self.version',
            ],
        ];

        $package = $this->loader->load($config);
        $replaces = $package->getReplaces();
        self::assertEquals('== 1.2.3.4', (string) $replaces['foo']->getConstraint());
    }

    public function testReleaseAndPublishedDates(): void
    {
        $package = $this->loader->load([
            'name' => 'a/b',
            'version' => '1.0',
            'time' => '2025-01-15T10:00:00+00:00',
            'published-time' => '2026-05-19T20:20:25+00:00',
        ]);

        self::assertInstanceOf(\DateTimeInterface::class, $package->getReleaseDate());
        self::assertSame('2025-01-15T10:00:00+00:00', $package->getReleaseDate()->format(\DateTimeInterface::ATOM));
        self::assertInstanceOf(\DateTimeInterface::class, $package->getPublishedDate());
        self::assertSame('2026-05-19T20:20:25+00:00', $package->getPublishedDate()->format(\DateTimeInterface::ATOM));
    }

    public function testPublishedTimeAbsentLeavesPublishedDateNull(): void
    {
        $package = $this->loader->load([
            'name' => 'a/b',
            'version' => '1.0',
            'time' => '2025-01-15T10:00:00+00:00',
        ]);

        self::assertNotNull($package->getReleaseDate());
        self::assertNull($package->getPublishedDate());
    }

    public function testPublishedTimeFromUnixTimestamp(): void
    {
        $package = $this->loader->load([
            'name' => 'a/b',
            'version' => '1.0',
            'published-time' => '1747685025',
        ]);

        self::assertInstanceOf(\DateTimeInterface::class, $package->getPublishedDate());
        self::assertSame(1747685025, $package->getPublishedDate()->getTimestamp());
    }

    public function testTimesFromNonStringValues(): void
    {
        $package = $this->loader->load(['name' => 'a/b', 'version' => '1.0', 'time' => 1747685025]);
        self::assertInstanceOf(\DateTimeInterface::class, $package->getReleaseDate());
        self::assertSame(1747685025, $package->getReleaseDate()->getTimestamp());

        $package = $this->loader->load(['name' => 'a/b', 'version' => '1.0', 'time' => ['2026-05-19']]);
        self::assertNull($package->getReleaseDate());

        $package = $this->loader->load(['name' => 'a/b', 'version' => '1.0', 'published-time' => 1747685025]);
        self::assertInstanceOf(\DateTimeInterface::class, $package->getPublishedDate());
        self::assertSame(1747685025, $package->getPublishedDate()->getTimestamp());

        $package = $this->loader->load(['name' => 'a/b', 'version' => '1.0', 'published-time' => ['2026-05-19']]);
        self::assertNull($package->getPublishedDate());
    }

    public function testMalformedPublishedTimeIsIgnored(): void
    {
        $package = $this->loader->load([
            'name' => 'a/b',
            'version' => '1.0',
            'published-time' => 'not a date',
        ]);

        self::assertNull($package->getPublishedDate());
    }

    public function testMalformedTimeIsIgnored(): void
    {
        $package = $this->loader->load([
            'name' => 'a/b',
            'version' => '1.0',
            'time' => 'not a date',
        ]);

        self::assertNull($package->getReleaseDate());
    }

    public function testDatesAreParsedInUtc(): void
    {
        $package = $this->loader->load([
            'name' => 'a/b',
            'version' => '1.0',
            'time' => '2025-01-15 10:00:00',
            'published-time' => '2026-05-19 20:20:25',
        ]);

        self::assertInstanceOf(\DateTime::class, $package->getReleaseDate());
        self::assertSame('2025-01-15T10:00:00+00:00', $package->getReleaseDate()->format(\DateTimeInterface::ATOM));
        self::assertInstanceOf(\DateTimeImmutable::class, $package->getPublishedDate());
        self::assertSame('2026-05-19T20:20:25+00:00', $package->getPublishedDate()->format(\DateTimeInterface::ATOM));
    }

    public function testTypeDefault(): void
    {
        $config = [
            'name' => 'A',
            'version' => '1.0',
        ];

        $package = $this->loader->load($config);
        self::assertEquals('library', $package->getType());

        $config = [
            'name' => 'A',
            'version' => '1.0',
            'type' => 'foo',
        ];

        $package = $this->loader->load($config);
        self::assertEquals('foo', $package->getType());
    }

    public function testNormalizedVersionOptimization(): void
    {
        $config = [
            'name' => 'A',
            'version' => '1.2.3',
        ];

        $package = $this->loader->load($config);
        self::assertEquals('1.2.3.0', $package->getVersion());

        $config = [
            'name' => 'A',
            'version' => '1.2.3',
            'version_normalized' => '1.2.3.4',
        ];

        $package = $this->loader->load($config);
        self::assertEquals('1.2.3.4', $package->getVersion());
    }

    public static function parseDumpProvider(): array
    {
        $validConfig = [
            'name' => 'A/B',
            'version' => '1.2.3',
            'version_normalized' => '1.2.3.0',
            'description' => 'Foo bar',
            'type' => 'library',
            'keywords' => ['a', 'b', 'c'],
            'homepage' => 'http://example.com',
            'license' => ['MIT', 'GPLv3'],
            'authors' => [
                ['name' => 'Bob', 'email' => 'bob@example.org', 'homepage' => 'example.org', 'role' => 'Developer'],
            ],
            'funding' => [
                ['type' => 'example', 'url' => 'https://example.org/fund'],
            ],
            'require' => [
                'foo/bar' => '1.0',
            ],
            'require-dev' => [
                'foo/baz' => '1.0',
            ],
            'replace' => [
                'foo/qux' => '1.0',
            ],
            'conflict' => [
                'foo/quux' => '1.0',
            ],
            'provide' => [
                'foo/quuux' => '1.0',
            ],
            'autoload' => [
                'psr-0' => ['Ns\Prefix' => 'path'],
                'classmap' => ['path', 'path2'],
            ],
            'include-path' => ['path3', 'path4'],
            'target-dir' => 'some/prefix',
            'extra' => ['random' => ['things' => 'of', 'any' => 'shape']],
            'bin' => ['bin1', 'bin/foo'],
            'archive' => [
                'exclude' => ['/foo/bar', 'baz', '!/foo/bar/baz'],
            ],
            'transport-options' => ['ssl' => ['local_cert' => '/opt/certs/test.pem']],
            'abandoned' => 'foo/bar',
        ];

        return [[$validConfig]];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    protected function fixConfigWhenLoadConfigIsFalse(array $config): array
    {
        $expectedConfig = $config;
        unset($expectedConfig['transport-options']);

        return $expectedConfig;
    }

    /**
     * The default parser should default to loading the config as this
     * allows require-dev libraries to have transport options included.
     *
     * @dataProvider parseDumpProvider
     *
     * @param array<string, mixed> $config
     */
    public function testParseDumpDefaultLoadConfig(array $config): void
    {
        $package = $this->loader->load($config);
        $dumper = new ArrayDumper;
        $expectedConfig = $this->fixConfigWhenLoadConfigIsFalse($config);
        self::assertEquals($expectedConfig, $dumper->dump($package));
    }

    /**
     * @dataProvider parseDumpProvider
     *
     * @param array<string, mixed> $config
     */
    public function testParseDumpTrueLoadConfig(array $config): void
    {
        $loader = new ArrayLoader(null, true);
        $package = $loader->load($config);
        $dumper = new ArrayDumper;
        $expectedConfig = $config;
        self::assertEquals($expectedConfig, $dumper->dump($package));
    }

    /**
     * @dataProvider parseDumpProvider
     *
     * @param array<string, mixed> $config
     */
    public function testParseDumpFalseLoadConfig(array $config): void
    {
        $loader = new ArrayLoader(null, false);
        $package = $loader->load($config);
        $dumper = new ArrayDumper;
        $expectedConfig = $this->fixConfigWhenLoadConfigIsFalse($config);
        self::assertEquals($expectedConfig, $dumper->dump($package));
    }

    public function testTransportOptionCallablesAreNotLoadedFromPackageData(): void
    {
        $loader = new ArrayLoader(null, true);
        $package = $loader->load([
            'name' => 'a/b',
            'version' => '1.0.0',
            'transport-options' => [
                'ssl' => ['verify_peer' => true],
                'prevent_url_access_callable' => 'system',
                'prevent_ip_access_callable' => 'system',
            ],
        ]);

        // the callable options must be dropped so externally provided data cannot cause a call
        self::assertSame(['ssl' => ['verify_peer' => true]], $package->getTransportOptions());
    }

    public function testPackageWithBranchAlias(): void
    {
        $config = [
            'name' => 'A',
            'version' => 'dev-master',
            'extra' => ['branch-alias' => ['dev-master' => '1.0.x-dev']],
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\AliasPackage', $package);
        self::assertEquals('1.0.x-dev', $package->getPrettyVersion());

        $config = [
            'name' => 'A',
            'version' => 'dev-master',
            'extra' => ['branch-alias' => ['dev-master' => '1.0-dev']],
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\AliasPackage', $package);
        self::assertEquals('1.0.x-dev', $package->getPrettyVersion());

        $config = [
            'name' => 'B',
            'version' => '4.x-dev',
            'extra' => ['branch-alias' => ['4.x-dev' => '4.0.x-dev']],
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\AliasPackage', $package);
        self::assertEquals('4.0.x-dev', $package->getPrettyVersion());

        $config = [
            'name' => 'B',
            'version' => '4.x-dev',
            'extra' => ['branch-alias' => ['4.x-dev' => '4.0-dev']],
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\AliasPackage', $package);
        self::assertEquals('4.0.x-dev', $package->getPrettyVersion());

        $config = [
            'name' => 'C',
            'version' => '4.x-dev',
            'extra' => ['branch-alias' => ['4.x-dev' => '3.4.x-dev']],
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\CompletePackage', $package);
        self::assertEquals('4.x-dev', $package->getPrettyVersion());
    }

    public function testPackageAliasingWithoutBranchAlias(): void
    {
        // non-numeric gets a default alias
        $config = [
            'name' => 'A',
            'version' => 'dev-main',
            'default-branch' => true,
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\AliasPackage', $package);
        self::assertEquals(VersionParser::DEFAULT_BRANCH_ALIAS, $package->getPrettyVersion());

        // non-default branch gets no alias even if non-numeric
        $config = [
            'name' => 'A',
            'version' => 'dev-main',
            'default-branch' => false,
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\CompletePackage', $package);
        self::assertEquals('dev-main', $package->getPrettyVersion());

        // default branch gets no alias if already numeric
        $config = [
            'name' => 'A',
            'version' => '2.x-dev',
            'default-branch' => true,
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\CompletePackage', $package);
        self::assertEquals('2.9999999.9999999.9999999-dev', $package->getVersion());

        // default branch gets no alias if already numeric, with v prefix
        $config = [
            'name' => 'A',
            'version' => 'v2.x-dev',
            'default-branch' => true,
        ];

        $package = $this->loader->load($config);

        self::assertInstanceOf('Composer\Package\CompletePackage', $package);
        self::assertEquals('2.9999999.9999999.9999999-dev', $package->getVersion());
    }

    public function testAbandoned(): void
    {
        $config = [
            'name' => 'A',
            'version' => '1.2.3.4',
            'abandoned' => 'foo/bar',
        ];

        $package = $this->loader->load($config);
        self::assertTrue($package->isAbandoned());
        self::assertEquals('foo/bar', $package->getReplacementPackage());
    }

    public function testNotAbandoned(): void
    {
        $config = [
            'name' => 'A',
            'version' => '1.2.3.4',
        ];

        $package = $this->loader->load($config);
        self::assertFalse($package->isAbandoned());
    }

    public static function providePluginApiVersions(): array
    {
        return [
            ['1.0'],
            ['1.0.0'],
            ['1.0.0.0'],
            ['1'],
            ['=1.0.0'],
            ['==1.0'],
            ['~1.0.0'],
            ['*'],
            ['3.0.*'],
            ['@stable'],
            ['1.0.0@stable'],
            ['^5.1'],
            ['>=1.0.0 <2.5'],
            ['x'],
            ['1.0.0-dev'],
        ];
    }

    /**
     * @dataProvider providePluginApiVersions
     */
    public function testPluginApiVersionAreKeptAsDeclared(string $apiVersion): void
    {
        $links = $this->loader->parseLinks('Plugin', '9.9.9', Link::TYPE_REQUIRE, ['composer-plugin-api' => $apiVersion]);

        self::assertArrayHasKey('composer-plugin-api', $links);
        self::assertSame($apiVersion, $links['composer-plugin-api']->getConstraint()->getPrettyString());
    }

    public function testPluginApiVersionDoesSupportSelfVersion(): void
    {
        $links = $this->loader->parseLinks('Plugin', '6.6.6', Link::TYPE_REQUIRE, ['composer-plugin-api' => 'self.version']);

        self::assertArrayHasKey('composer-plugin-api', $links);
        self::assertSame('6.6.6', $links['composer-plugin-api']->getConstraint()->getPrettyString());
    }

    public function testParseLinksIntegerTarget(): void
    {
        $links = $this->loader->parseLinks('Plugin', '9.9.9', Link::TYPE_REQUIRE, ['1' => 'dev-main']);

        self::assertArrayHasKey('1', $links);
    }

    public function testParseLinksInvalidVersion(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Link constraint in Plugin requires > composer-plugin-api should be a valid version constraint, got "^^^"');

        $this->loader->parseLinks('Plugin', '9.9.9', Link::TYPE_REQUIRE, ['composer-plugin-api' => '^^^']);
    }

    public function testNoneStringVersion(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 1,
        ];

        $package = $this->loader->load($config);
        self::assertSame('1', $package->getPrettyVersion());
    }

    public function testNoneStringSourceDistReference(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-main',
            'source' => [
                'type' => 'svn',
                'url' => 'https://example.org/',
                'reference' => 2019,
            ],
            'dist' => [
                'type' => 'zip',
                'url' => 'https://example.org/',
                'reference' => 2019,
            ],
        ];

        $package = $this->loader->load($config);
        self::assertSame('2019', $package->getSourceReference());
        self::assertSame('2019', $package->getDistReference());
    }

    public function testBranchAliasIntegerIndex(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-1',
            'extra' => [
                'branch-alias' => [
                    '1' => '1.3-dev',
                ],
            ],
            'dist' => [
                'type' => 'zip',
                'url' => 'https://example.org/',
            ],
        ];

        self::assertNull($this->loader->getBranchAlias($config));
    }

    public function testPackageLinksRequire(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-1',
            'require' => [
                'foo/bar' => '1.0',
            ],
        ];

        $package = $this->loader->load($config);
        self::assertArrayHasKey('foo/bar', $package->getRequires());
        self::assertSame('1.0', $package->getRequires()['foo/bar']->getConstraint()->getPrettyString());
    }

    public function testPackageLinksRequireInvalid(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-1',
            'require' => [
                'foo/bar' => [
                    'random-string' => '1.0',
                ],
            ],
        ];

        $package = $this->loader->load($config);
        self::assertCount(0, $package->getRequires());
    }

    public function testPackageLinksReplace(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-1',
            'replace' => [
                'coyote/package' => 'self.version',
            ],
        ];

        $package = $this->loader->load($config);
        self::assertArrayHasKey('coyote/package', $package->getReplaces());
        self::assertSame('dev-1', $package->getReplaces()['coyote/package']->getConstraint()->getPrettyString());
    }

    public function testPackageLinksReplaceInvalid(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-1',
            'replace' => 'coyote/package',
        ];

        $package = $this->loader->load($config);
        self::assertCount(0, $package->getReplaces());
    }

    public function testSupportStringValue(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'dev-1',
            'support' => 'https://example.org',
        ];

        $package = $this->loader->load($config);
        self::assertSame([], $package->getSupport());
    }

    public function testInvalidVersion(): void
    {
        $config = [
            'name' => 'acme/package',
            'version' => 'AA',
        ];

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Failed to normalize version for package "acme/package": Invalid version string "AA"');
        $this->loader->load($config);
    }
}
