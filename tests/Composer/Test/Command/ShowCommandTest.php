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

namespace Composer\Test\Command;

use Composer\Json\JsonFile;
use Composer\Package\Link;
use Composer\Pcre\Preg;
use Composer\Pcre\Regex;
use Composer\Repository\PlatformRepository;
use Composer\Test\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;

class ShowCommandTest extends TestCase
{
    public function testShowLicensedPackageAsJson(): void
    {
        $this->initTempComposer();
        $package = self::getPackage('vendor/package', '1.0.0');
        $package->setLicense(['MIT']);
        $this->createInstalledJson([$package]);
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/package', '--format' => 'json']);

        $appTester->assertCommandIsSuccessful();
        $json = JsonFile::parseJson($appTester->getDisplay(true));
        self::assertSame([
            ['name' => 'MIT License', 'osi' => 'MIT', 'url' => 'https://spdx.org/licenses/MIT.html#licenseText'],
        ], $json['licenses']);
    }

    /**
     * @dataProvider provideShow
     * @param array<mixed> $command
     * @param array<string, string> $requires
     */
    public function testShow(array $command, string $expected, array $requires = []): void
    {
        $this->initTempComposer([
            'name' => 'root/pkg',
            'version' => '1.2.3',
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => 'v1.0.0'],

                        ['name' => 'outdated/major', 'description' => 'outdated/major v1.0.0 description', 'version' => 'v1.0.0'],
                        ['name' => 'outdated/major', 'description' => 'outdated/major v1.0.1 description', 'version' => 'v1.0.1'],
                        ['name' => 'outdated/major', 'description' => 'outdated/major v1.1.0 description', 'version' => 'v1.1.0'],
                        ['name' => 'outdated/major', 'description' => 'outdated/major v1.1.1 description', 'version' => 'v1.1.1'],
                        ['name' => 'outdated/major', 'description' => 'outdated/major v2.0.0 description', 'version' => 'v2.0.0'],

                        ['name' => 'outdated/minor', 'description' => 'outdated/minor v1.0.0 description', 'version' => '1.0.0'],
                        ['name' => 'outdated/minor', 'description' => 'outdated/minor v1.0.1 description', 'version' => '1.0.1'],
                        ['name' => 'outdated/minor', 'description' => 'outdated/minor v1.1.0 description', 'version' => '1.1.0'],
                        ['name' => 'outdated/minor', 'description' => 'outdated/minor v1.1.1 description', 'version' => '1.1.1'],

                        ['name' => 'outdated/patch', 'description' => 'outdated/patch v1.0.0 description', 'version' => '1.0.0'],
                        ['name' => 'outdated/patch', 'description' => 'outdated/patch v1.0.1 description', 'version' => '1.0.1'],
                    ],
                ],
            ],
            'require' => $requires === [] ? new \stdClass : $requires,
        ]);

        $pkg = self::getPackage('vendor/package', 'v1.0.0');
        $pkg->setDescription('description of installed package');
        $major = self::getPackage('outdated/major', 'v1.0.0');
        $major->setReleaseDate(new DateTimeImmutable());
        $minor = self::getPackage('outdated/minor', '1.0.0');
        $minor->setReleaseDate(new DateTimeImmutable('-2 years'));
        $patch = self::getPackage('outdated/patch', '1.0.0');
        $patch->setReleaseDate(new DateTimeImmutable('-2 weeks'));

        $this->createInstalledJson([$pkg, $major, $minor, $patch]);

        $pkg = self::getPackage('vendor/locked', '3.0.0');
        $pkg->setDescription('description of locked package');
        $this->createComposerLock([
            $pkg,
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'show'], $command));
        self::assertSame(trim($expected), trim($appTester->getDisplay(true)));
    }

    public static function provideShow(): \Generator
    {
        yield 'default shows installed with version and description' => [
            [],
'outdated/major 1.0.0
outdated/minor 1.0.0
outdated/patch 1.0.0
vendor/package 1.0.0 description of installed package',
        ];

        yield 'with -s and --installed shows list of installed + self package' => [
            ['--installed' => true, '--self' => true],
'outdated/major 1.0.0
outdated/minor 1.0.0
outdated/patch 1.0.0
root/pkg       1.2.3
vendor/package 1.0.0 description of installed package',
        ];

        yield 'with -s and --locked shows list of installed + self package' => [
            ['--locked' => true, '--self' => true],
'root/pkg      1.2.3
vendor/locked 3.0.0 description of locked package',
        ];

        yield 'with -a show available packages with description but no version' => [
            ['-a' => true],
'outdated/major outdated/major v2.0.0 description
outdated/minor outdated/minor v1.1.1 description
outdated/patch outdated/patch v1.0.1 description
vendor/package generic description',
        ];

        yield 'show with --direct shows nothing if no deps' => [
            ['--direct' => true],
            '',
        ];

        yield 'show with --direct shows only root deps' => [
            ['--direct' => true],
            'outdated/major 1.0.0',
            ['outdated/major' => '*'],
        ];

        yield 'outdated deps' => [
            ['command' => 'outdated'],
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
outdated/major 1.0.0 ~ 2.0.0
outdated/minor 1.0.0 <highlight>! 1.1.1</highlight>
outdated/patch 1.0.0 <highlight>! 1.0.1</highlight>',
        ];

        yield 'outdated deps sorting by age' => [
            ['command' => 'outdated', '--sort-by-age' => true],
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
outdated/minor 1.0.0 <highlight>! 1.1.1</highlight> 2 years old
outdated/patch 1.0.0 <highlight>! 1.0.1</highlight> 2 weeks old
outdated/major 1.0.0 ~ 2.0.0 from today',
        ];

        yield 'outdated deps with --direct only show direct deps with updated' => [
            ['command' => 'outdated', '--direct' => true],
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible
outdated/major 1.0.0 ~ 2.0.0',
            [
                'vendor/package' => '*',
                'outdated/major' => '*',
            ],
        ];

        yield 'outdated deps with --direct show msg if all up to date' => [
            ['command' => 'outdated', '--direct' => true],
            'All your direct dependencies are up to date',
            [
                'vendor/package' => '*',
            ],
        ];

        yield 'outdated deps with --major-only only shows major updates' => [
            ['command' => 'outdated', '--major-only' => true],
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
outdated/major 1.0.0 ~ 2.0.0',
        ];

        yield 'outdated deps with --minor-only only shows minor updates' => [
            ['command' => 'outdated', '--minor-only' => true],
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
outdated/minor 1.0.0 <highlight>! 1.1.1</highlight>

Transitive dependencies not required in composer.json:
outdated/major 1.0.0 <highlight>! 1.1.1</highlight>
outdated/patch 1.0.0 <highlight>! 1.0.1</highlight>',
            ['outdated/minor' => '*'],
        ];

        yield 'outdated deps with --patch-only only shows patch updates' => [
            ['command' => 'outdated', '--patch-only' => true],
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
outdated/major 1.0.0 <highlight>! 1.0.1</highlight>
outdated/minor 1.0.0 <highlight>! 1.0.1</highlight>
outdated/patch 1.0.0 <highlight>! 1.0.1</highlight>',
        ];
    }

    public function testOutdatedFiltersAccordingToPlatformReqsAndWarns(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.0', 'require' => ['ext-missing' => '3']],
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.2.0', 'require' => ['ext-missing' => '3']],
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.3.0', 'require' => ['ext-missing' => '3']],
                    ],
                ],
            ],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/package', '1.1.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated']);
        self::assertSame("<warning>Cannot use vendor/package 1.1.0 as it requires ext-missing 3 which is missing from your platform.
Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
vendor/package 1.1.0 ~ 1.0.0", trim($appTester->getDisplay(true)));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--verbose' => true]);
        self::assertSame("<warning>Cannot use vendor/package's latest version 1.3.0 as it requires ext-missing 3 which is missing from your platform.
<warning>Cannot use vendor/package 1.2.0 as it requires ext-missing 3 which is missing from your platform.
<warning>Cannot use vendor/package 1.1.0 as it requires ext-missing 3 which is missing from your platform.
Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
vendor/package 1.1.0 ~ 1.0.0", trim($appTester->getDisplay(true)));
    }

    public function testOutdatedFiltersAccordingToPlatformReqsWithoutWarningForHigherVersions(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.0'],
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.2.0'],
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.3.0', 'require' => ['php' => '^99']],
                    ],
                ],
            ],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/package', '1.1.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated']);
        self::assertSame("Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
vendor/package 1.1.0 <highlight>! 1.2.0</highlight>", trim($appTester->getDisplay(true)));
    }

    public function testOutdatedStrictIgnoresPackagesWithoutAnInstallableVersion(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/needs-ext', 'version' => '1.0.0', 'require' => ['ext-missing' => '*']],
                    ],
                ],
            ],
            'require' => ['vendor/needs-ext' => '^1.0'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/needs-ext', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertSame("<warning>Cannot use vendor/needs-ext's latest version 1.0.0 as it requires ext-missing * which is missing from your platform.

Direct dependencies required in composer.json:
Everything up to date

Transitive dependencies not required in composer.json:
Everything up to date", trim($appTester->getDisplay(true)));

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--all' => true, '--strict' => true]));
        self::assertStringContainsString('vendor/needs-ext 1.0.0 = 1.0.0', $appTester->getDisplay(true));
    }

    public function testOutdatedShowsTheNewestReleaseTheAdvisoriesPolicyBlocksNextToTheInstallableOne(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => self::getVulnerableRepository([
                    ['name' => 'vulnerable/pkg', 'version' => '1.0.0'],
                    ['name' => 'vulnerable/pkg', 'version' => '1.1.0'],
                    ['name' => 'vulnerable/pkg', 'version' => '2.0.0'],
                ]),
            ],
            'require' => ['vulnerable/pkg' => '*'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vulnerable/pkg', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertStringContainsString('vulnerable/pkg 1.0.0 <highlight>! 1.1.0 (2.0.0 blocked by advisories)</highlight>', $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--format' => 'json']);
        $installed = JsonFile::parseJson($appTester->getDisplay(true))['installed'];
        self::assertSame('1.1.0', $installed[0]['latest']);
        self::assertSame('2.0.0', $installed[0]['blocked-latest']);
        self::assertSame(['advisories'], $installed[0]['blocked-by']);
    }

    public function testOutdatedListsButDoesNotCountReleasesThePoliciesBlock(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => self::getVulnerableRepository([
                    ['name' => 'vulnerable/pkg', 'version' => '1.0.0'],
                    ['name' => 'vulnerable/pkg', 'version' => '2.0.0'],
                ]),
            ],
            'require' => ['vulnerable/pkg' => '*'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vulnerable/pkg', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertStringContainsString('vulnerable/pkg 1.0.0 = 1.0.0 (2.0.0 blocked by advisories)', $appTester->getDisplay(true));
    }

    public function testOutdatedDoesNotReportABlockedReleaseAsWaitingForTheCooldownPeriod(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => self::getVulnerableRepository([
                    ['name' => 'vulnerable/pkg', 'version' => '1.0.0', 'published-time' => '2020-01-01T00:00:00+00:00'],
                    ['name' => 'vulnerable/pkg', 'version' => '2.0.0', 'published-time' => '2999-01-01T00:00:00+00:00'],
                ]),
            ],
            'require' => ['vulnerable/pkg' => '*'],
            'config' => ['policy' => ['cooldown' => ['period' => '1 week']]],
        ]);

        $this->createInstalledJson([
            self::getPackage('vulnerable/pkg', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertStringContainsString('vulnerable/pkg 1.0.0 = 1.0.0 (2.0.0 blocked by advisories)', $appTester->getDisplay(true));
        self::assertStringNotContainsString(' left)', $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--format' => 'json']);
        $installed = JsonFile::parseJson($appTester->getDisplay(true))['installed'];
        self::assertSame('up-to-date', $installed[0]['latest-status']);
        self::assertArrayNotHasKey('cooldown-available-in', $installed[0]);
    }

    public function testOutdatedNamesEveryPolicyBlockingARelease(): void
    {
        $repository = self::getVulnerableRepository([
            ['name' => 'vulnerable/pkg', 'version' => '1.0.0'],
            ['name' => 'vulnerable/pkg', 'version' => '2.0.0'],
        ]);
        $repository['filter'] = ['malware' => [['package' => 'vulnerable/pkg', 'constraint' => '2.0.0', 'reason' => 'malware sample']]];
        $this->initTempComposer([
            'repositories' => ['packages' => $repository],
            'require' => ['vulnerable/pkg' => '*'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vulnerable/pkg', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--all' => true]);
        self::assertStringContainsString('vulnerable/pkg 1.0.0 = 1.0.0 (2.0.0 blocked by advisories, malware)', $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--all' => true, '--format' => 'json']);
        $installed = JsonFile::parseJson($appTester->getDisplay(true))['installed'];
        self::assertSame(['advisories', 'malware'], $installed[0]['blocked-by']);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vulnerable/pkg', '--latest' => true]);
        self::assertMatchesRegularExpression('{^blocked  : 2\.0\.0 \(affected by security advisories \("PKSA-test-001"\), flagged as malware reason: malware sample\)$}m', $appTester->getDisplay(true));
    }

    public function testShowLatestDoesNotOfferADowngradeWhenTheInstalledVersionIsBlocked(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => self::getVulnerableRepository([
                    ['name' => 'vulnerable/pkg', 'version' => '1.0.0'],
                    ['name' => 'vulnerable/pkg', 'version' => '2.0.0'],
                ]),
            ],
            'require' => ['vulnerable/pkg' => '*'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vulnerable/pkg', '2.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true, '--all' => true]));
        self::assertStringContainsString('vulnerable/pkg 2.0.0 = 2.0.0', $appTester->getDisplay(true));
    }

    /**
     * A package repository with an advisory affecting vulnerable/pkg 2.x
     *
     * @param list<array<string, mixed>> $packages
     * @return array<string, mixed>
     */
    private static function getVulnerableRepository(array $packages): array
    {
        return [
            'type' => 'package',
            'package' => $packages,
            'security-advisories' => [
                'vulnerable/pkg' => [
                    [
                        'advisoryId' => 'PKSA-test-001',
                        'packageName' => 'vulnerable/pkg',
                        'remoteId' => 'CVE-2024-1234',
                        'title' => 'Test Security Vulnerability',
                        'link' => 'https://example.com/advisory',
                        'cve' => 'CVE-2024-1234',
                        'affectedVersions' => '>=2.0.0,<3.0.0',
                        'source' => 'test',
                        'reportedAt' => '2024-01-01 00:00:00',
                        'composerRepository' => 'Package Repository',
                        'severity' => 'high',
                        'sources' => [
                            ['name' => 'test', 'remoteId' => 'CVE-2024-1234'],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function testOutdatedStrictFailsForPackagesMissingFromAllRepositories(): void
    {
        $this->initTempComposer([
            'repositories' => [],
            'require' => ['vendor/removed' => '^1.0'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/removed', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertStringContainsString('vendor/removed 1.0.0 = [none matched]', $appTester->getDisplay(true));
    }

    public function testOutdatedStrictFailsForAnOutdatedPackageNextToOneWithoutAnInstallableVersion(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/needs-ext', 'version' => '1.0.0', 'require' => ['ext-missing' => '*']],
                        ['name' => 'vendor/outdated', 'version' => '1.0.0'],
                        ['name' => 'vendor/outdated', 'version' => '1.1.0'],
                    ],
                ],
            ],
            'require' => ['vendor/needs-ext' => '^1.0', 'vendor/outdated' => '^1.0'],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/needs-ext', '1.0.0'),
            self::getPackage('vendor/outdated', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertSame("<warning>Cannot use vendor/needs-ext's latest version 1.0.0 as it requires ext-missing * which is missing from your platform.
Legend:
! patch or minor release available - update recommended
~ major release available - update possible

Direct dependencies required in composer.json:
vendor/outdated 1.0.0 <highlight>! 1.1.0</highlight>

Transitive dependencies not required in composer.json:
Everything up to date", trim($appTester->getDisplay(true)));
    }

    public function testShowDirectWithNameDoesNotShowTransientDependencies(): void
    {
        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('Package "vendor/package" is installed but not a direct dependent of the root package.');

        $this->initTempComposer([
            'repositories' => [],
            'require' => [
                'direct/dependent' => '*',
            ],
        ]);

        $this->createInstalledJson([
            $direct = self::getPackage('direct/dependent', '1.0.0'),
            self::getPackage('vendor/package', '1.0.0'),
        ]);

        self::configureLinks($direct, ['require' => ['vendor/package' => '*']]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--direct' => true, 'package' => 'vendor/package']);
    }

    public function testShowDirectWithNameOnlyShowsDirectDependents(): void
    {
        $this->initTempComposer([
            'repositories' => [],
            'require' => [
                'direct/dependent' => '*',
            ],
            'require-dev' => [
                'direct/dependent2' => '*',
            ],
        ]);

        $this->createInstalledJson([
            self::getPackage('direct/dependent', '1.0.0'),
            self::getPackage('direct/dependent2', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--direct' => true, 'package' => 'direct/dependent']);
        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('name     : direct/dependent' . "\n", $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--direct' => true, 'package' => 'direct/dependent2']);
        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('name     : direct/dependent2' . "\n", $appTester->getDisplay(true));
    }

    public function testShowPlatformOnlyShowsPlatformPackages(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.0.0'],
                    ],
                ],
            ],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/package', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '-p' => true]);
        $output = trim($appTester->getDisplay(true));
        foreach (Regex::matchAll('{^(\w+)}m', $output)->matches as $m) {
            self::assertTrue(PlatformRepository::isPlatformPackage((string) $m[1]));
        }
    }

    public function testShowPlatformWorksWithoutComposerJson(): void
    {
        $this->initTempComposer([]);
        unlink('./composer.json');
        unlink('./auth.json');

        // listing packages
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '-p' => true]);
        $output = trim($appTester->getDisplay(true));
        foreach (Regex::matchAll('{^(\w+)}m', $output)->matches as $m) {
            self::assertTrue(PlatformRepository::isPlatformPackage((string) $m[1]));
        }

        // getting a single package
        $appTester->run(['command' => 'show', '-p' => true, 'package' => 'php']);
        $appTester->assertCommandIsSuccessful();
        $appTester->run(['command' => 'show', '-p' => true, '-f' => 'json', 'package' => 'php']);
        $appTester->assertCommandIsSuccessful();
    }

    public function testOutdatedWithZeroMajor(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'zerozero/major', 'description' => 'generic description', 'version' => '0.0.1'],
                        ['name' => 'zerozero/major', 'description' => 'generic description', 'version' => '0.0.2'],
                        ['name' => 'zero/major', 'description' => 'generic description', 'version' => '0.1.0'],
                        ['name' => 'zero/major', 'description' => 'generic description', 'version' => '0.2.0'],
                        ['name' => 'zero/minor', 'description' => 'generic description', 'version' => '0.1.0'],
                        ['name' => 'zero/minor', 'description' => 'generic description', 'version' => '0.1.2'],
                        ['name' => 'zero/patch', 'description' => 'generic description', 'version' => '0.1.2'],
                        ['name' => 'zero/patch', 'description' => 'generic description', 'version' => '0.1.2.1'],
                    ],
                ],
            ],
            'require' => [
                'zerozero/major' => '^0.0.1',
                'zero/major' => '^0.1',
                'zero/minor' => '^0.1',
                'zero/patch' => '^0.1',
            ],
        ]);

        $this->createInstalledJson([
            self::getPackage('zerozero/major', '0.0.1'),
            self::getPackage('zero/major', '0.1.0'),
            self::getPackage('zero/minor', '0.1.0'),
            self::getPackage('zero/patch', '0.1.2'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--direct' => true, '--patch-only' => true]);
        self::assertSame(
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible
zero/patch 0.1.2 <highlight>! 0.1.2.1</highlight>', trim($appTester->getDisplay(true)));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--direct' => true, '--minor-only' => true]);
        self::assertSame(
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible
zero/minor 0.1.0 <highlight>! 0.1.2  </highlight>
zero/patch 0.1.2 <highlight>! 0.1.2.1</highlight>', trim($appTester->getDisplay(true)));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--direct' => true, '--major-only' => true]);
        self::assertSame(
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible
zero/major     0.1.0 ~ 0.2.0
zerozero/major 0.0.1 ~ 0.0.2', trim($appTester->getDisplay(true)));
    }

    public function testShowAllShowsAllSections(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/available', 'description' => 'generic description', 'version' => '1.0.0'],
                    ],
                ],
            ],
        ]);

        $pkg = self::getPackage('vendor/installed', '2.0.0');
        $pkg->setDescription('description of installed package');
        $this->createInstalledJson([
            $pkg,
        ]);

        $pkg = self::getPackage('vendor/locked', '3.0.0');
        $pkg->setDescription('description of locked package');
        $this->createComposerLock([
            $pkg,
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--all' => true]);
        $output = trim($appTester->getDisplay(true));
        $output = Preg::replace('{platform:(\n  .*)+}', 'platform: wiped', $output);

        self::assertSame(
            'platform: wiped

locked:
  vendor/locked 3.0.0 description of locked package

available:
  vendor/available generic description

installed:
  vendor/installed 2.0.0 description of installed package',
            $output
        );
    }

    public function testLockedRequiresValidLockFile(): void
    {
        $this->initTempComposer();
        $this->expectExceptionMessage(
            "A valid composer.json and composer.lock files is required to run this command with --locked"
        );
        $this->getApplicationTester()->run(['command' => 'show', '--locked' => true]);
    }

    public function testLockedShowsAllLocked(): void
    {
        $this->initTempComposer();

        $pkg = static::getPackage('vendor/locked', '3.0.0');
        $pkg->setDescription('description of locked package');
        $this->createComposerLock([
            $pkg,
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--locked' => true]);
        $output = trim($appTester->getDisplay(true));

        self::assertSame(
            'vendor/locked 3.0.0 description of locked package',
            $output
        );

        $pkg2 = static::getPackage('vendor/locked2', '2.0.0');
        $pkg2->setDescription('description of locked2 package');
        $this->createComposerLock([
            $pkg,
            $pkg2,
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--locked' => true]);
        $output = trim($appTester->getDisplay(true));
        $shouldBe = <<<OUTPUT
vendor/locked  3.0.0 description of locked package
vendor/locked2 2.0.0 description of locked2 package
OUTPUT;

        self::assertSame(
            $shouldBe,
            $output
        );
    }

    public function testInvalidOptionCombinations(): void
    {
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--direct' => true, '--all' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--direct' => true, '--available' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--direct' => true, '--platform' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--tree' => true, '--all' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--tree' => true, '--available' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--tree' => true, '--latest' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--tree' => true, '--path' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--patch-only' => true, '--minor-only' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--patch-only' => true, '--major-only' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--minor-only' => true, '--major-only' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--minor-only' => true, '--major-only' => true, '--patch-only' => true]);
        self::assertSame(1, $appTester->getStatusCode());

        $appTester->run(['command' => 'show', '--format' => 'test']);
        self::assertSame(1, $appTester->getStatusCode());
    }

    public function testIgnoredOptionCombinations(): void
    {
        $this->initTempComposer();

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--installed' => true]);
        self::assertStringContainsString(
            'You are using the deprecated option "installed".',
            $appTester->getDisplay(true)
        );

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--ignore' => ['vendor/package']]);
        self::assertStringContainsString('You are using the option "ignore"', $appTester->getDisplay(true));
    }

    public function testSelfAndNameOnly(): void
    {
        $this->initTempComposer(['name' => 'vendor/package', 'version' => '1.2.3']);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--self' => true, '--name-only' => true]);
        self::assertSame('vendor/package', trim($appTester->getDisplay(true)));
    }

    public function testSelfAndPackageCombination(): void
    {
        $this->initTempComposer(['name' => 'vendor/package']);

        $appTester = $this->getApplicationTester();
        $this->expectException(InvalidArgumentException::class);
        $appTester->run(['command' => 'show', '--self' => true, 'package' => 'vendor/package']);
    }

    public function testSelf(): void
    {
        $this->initTempComposer(['name' => 'vendor/package', 'version' => '1.2.3', 'time' => date('Y-m-d')]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--self' => true]);
        $expected = [
            'name' => 'vendor/package',
            'descrip.' => '',
            'keywords' => '',
            'versions' => '* 1.2.3',
            'released' => date('Y-m-d'). ', today',
            'type' => 'library',
            'homepage' => '',
            'source' => '[]  ',
            'dist' => '[]  ',
            'path' => '',
            'names' => 'vendor/package',
        ];
        $expectedString = implode(
            "\n",
            array_map(
                static function ($k, $v) {
                    return sprintf('%-8s : %s', $k, $v);
                },
                array_keys($expected),
                $expected
            )
        ) . "\n";

        self::assertSame($expectedString, $appTester->getDisplay(true));
    }

    public function testNotInstalledError(): void
    {
        $this->initTempComposer([
            'require' => [
                'vendor/package' => '1.0.0',
            ],
            'require-dev' => [
                'vendor/package-dev' => '1.0.0',
            ],
        ]);
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show']);
        $output = trim($appTester->getDisplay(true));
        self::assertStringContainsString(
            'No dependencies installed. Try running composer install or update.',
            $output,
            'Should show error message when no dependencies are installed'
        );
    }

    public function testNoDevOption(): void
    {
        $this->initTempComposer([
            'require' => [
                'vendor/package' => '1.0.0',
            ],
            'require-dev' => [
                'vendor/package-dev' => '1.0.0',
            ],
        ]);
        $this->createInstalledJson([
            static::getPackage('vendor/package', '1.0.0'),
            static::getPackage('vendor/package-dev', '1.0.0'),
        ]);
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--no-dev' => true]);
        $output = trim($appTester->getDisplay(true));
        self::assertSame(
            'vendor/package 1.0.0',
            $output
        );
    }

    public function testPackageFilter(): void
    {
        $this->initTempComposer([
            'require' => [
                'vendor/package' => '1.0.0',
                'vendor/other-package' => '1.0.0',
                'company/package' => '1.0.0',
                'company/other-package' => '1.0.0',
            ],
        ]);
        $this->createInstalledJson([
            static::getPackage('vendor/package', '1.0.0'),
            static::getPackage('vendor/other-package', '1.0.0'),
            static::getPackage('company/package', '1.0.0'),
            static::getPackage('company/other-package', '1.0.0'),
        ]);
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/package']);
        $output = trim($appTester->getDisplay(true));
        self::assertStringContainsString('vendor/package', $output);
        self::assertStringNotContainsString('vendor/other-package', $output);
        self::assertStringNotContainsString('company/package', $output);
        self::assertStringNotContainsString('company/other-package', $output);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'company/*', '--name-only' => true]);
        $output = trim($appTester->getDisplay(true));
        self::assertStringNotContainsString('vendor/package', $output);
        self::assertStringNotContainsString('vendor/other-package', $output);
        self::assertStringContainsString('company/package', $output);
        self::assertStringContainsString('company/other-package', $output);
    }

    /**
     * @dataProvider provideNotExistingPackage
     * @param array<string, mixed> $options
     */
    public function testNotExistingPackage(string $package, array $options, string $expected): void
    {
        $dir = $this->initTempComposer([
            'repositories' => [],
            'require' => [
                'vendor/package' => '1.0.0',
            ],
        ]);
        $pkg = static::getPackage('vendor/package', '1.0.0');
        $this->createInstalledJson([$pkg]);
        $this->createComposerLock([$pkg]);
        if (isset($options['--working-dir'])) {
            $options['--working-dir'] = $dir;
        }
        $this->expectExceptionMessageMatches("/^" . preg_quote($expected, '/') . "/");
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => $package] + $options);
    }

    public function provideNotExistingPackage(): \Generator
    {
        yield 'package with no options' => [
            'not/existing',
            [],
            'Package "not/existing" not found, try using --available (-a) to show all available packages.',
        ];
        yield 'package with --all option' => [
            'not/existing',
            ['--all' => true],
            'Package "not/existing" not found.',
        ];
        yield 'package with --locked option' => [
            'not/existing',
            ['--locked' => true],
            'Package "not/existing" not found in lock file, try using --available (-a) to show all available packages.',
        ];
        yield 'platform with --platform' => [
            'ext-nonexisting',
            ['--platform' => true],
            'Package "ext-nonexisting" not found, try using --available (-a) to show all available packages.',
        ];
        yield 'platform without --platform' => [
            'ext-nonexisting',
            [],
            'Package "ext-nonexisting" not found, try using --platform (-p) to show platform packages, try using --available (-a) to show all available packages.',
        ];
    }

    public function testNotExistingPackageWithWorkingDir(): void
    {
        $dir = $this->initTempComposer([
            'require' => [
                'vendor/package' => '1.0.0',
            ],
        ]);
        $pkg = static::getPackage('vendor/package', '1.0.0');
        $this->createInstalledJson([$pkg]);

        $this->expectExceptionMessageMatches("/^" . preg_quote("Package \"not/existing\" not found in {$dir}/composer.json, try using --available (-a) to show all available packages.", '/') . "/");
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'not/existing', '--working-dir' => $dir]);
    }

    /**
     * @dataProvider providePackageAndTree
     * @param array<string, mixed> $options
     */
    public function testSpecificPackageAndTree(callable $callable, array $options, string $expected): void
    {
        $this->initTempComposer([
            'require' => [
                'vendor/package' => '1.0.0',
            ],
        ]);

        $this->createInstalledJson($callable());

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/package', '--tree' => true] + $options);
        self::assertSame($expected, trim($appTester->getDisplay(true)));
    }

    public function providePackageAndTree(): \Generator
    {
        yield 'just package' => [
            static function () {
                $pgk = static::getPackage('vendor/package', '1.0.0');

                return [$pgk];
            },
            [],
            'vendor/package 1.0.0',
        ];
        yield 'package with one package requirement' => [
            static function () {
                $pgk = static::getPackage('vendor/package', '1.0.0');
                $pgk->setRequires(['vendor/required-package' => new Link(
                    'vendor/package',
                    'vendor/required-package',
                    static::getVersionConstraint('=', '1.0.0'),
                    Link::TYPE_REQUIRE,
                    '1.0.0'
                )]);

                return [$pgk];
            },
            [],
            'vendor/package 1.0.0
`--vendor/required-package 1.0.0',
        ];
        yield 'package with platform requirement' => [
            static function () {
                $pgk = static::getPackage('vendor/package', '1.0.0');
                $pgk->setRequires(['php' => new Link(
                    'vendor/package',
                    'php',
                    static::getVersionConstraint('=', '8.2.0'),
                    Link::TYPE_REQUIRE,
                    '8.2.0'
                )]);

                return [$pgk];
            },
            [],
            'vendor/package 1.0.0
`--php 8.2.0',
        ];
        yield 'package with json format' => [
            static function () {
                $pgk = static::getPackage('vendor/package', '1.0.0');

                return [$pgk];
            },
            ['--format' => 'json'],
            '{
    "installed": [
        {
            "name": "vendor/package",
            "version": "1.0.0",
            "description": null
        }
    ]
}',
        ];
        yield 'package with json format includes installed version of requirements' => [
            static function () {
                $pgk = static::getPackage('vendor/package', '1.0.0');
                $pgk->setRequires(['vendor/required-package' => new Link(
                    'vendor/package',
                    'vendor/required-package',
                    static::getVersionConstraint('>=', '1.0.0'),
                    Link::TYPE_REQUIRE,
                    '^1.0'
                )]);

                $required = static::getPackage('vendor/required-package', '1.2.0');
                $required->setRequires(['vendor/sub-dependency' => new Link(
                    'vendor/required-package',
                    'vendor/sub-dependency',
                    static::getVersionConstraint('>=', '2.0.0'),
                    Link::TYPE_REQUIRE,
                    '^2.0'
                )]);

                $subDependency = static::getPackage('vendor/sub-dependency', '2.5.0');

                return [$pgk, $required, $subDependency];
            },
            ['--format' => 'json'],
            '{
    "installed": [
        {
            "name": "vendor/package",
            "version": "1.0.0",
            "description": null,
            "requires": [
                {
                    "name": "vendor/required-package",
                    "version": "^1.0",
                    "installed": "1.2.0",
                    "requires": [
                        {
                            "name": "vendor/sub-dependency",
                            "version": "^2.0",
                            "installed": "2.5.0"
                        }
                    ]
                }
            ]
        }
    ]
}',
        ];
        yield 'package with json format reports installed version of a provided requirement' => [
            static function () {
                $pgk = static::getPackage('vendor/package', '1.0.0');
                $pgk->setRequires(['vendor/virtual' => new Link(
                    'vendor/package',
                    'vendor/virtual',
                    static::getVersionConstraint('>=', '1.0.0'),
                    Link::TYPE_REQUIRE,
                    '^1.0'
                )]);

                $provider = static::getPackage('vendor/provider', '3.0.0');
                static::configureLinks($provider, ['provide' => ['vendor/virtual' => '^1.0']]);

                return [$pgk, $provider];
            },
            ['--format' => 'json'],
            '{
    "installed": [
        {
            "name": "vendor/package",
            "version": "1.0.0",
            "description": null,
            "requires": [
                {
                    "name": "vendor/virtual",
                    "version": "^1.0",
                    "installed": "3.0.0"
                }
            ]
        }
    ]
}',
        ];
    }

    public function testNameOnlyPrintsNoTrailingWhitespace(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        // CAUTION: package names matter - output is sorted, and we want shorter before longer ones
                        ['name' => 'vendor/apackage', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'vendor/apackage', 'description' => 'generic description', 'version' => '1.1.0'],
                        ['name' => 'vendor/longpackagename', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'vendor/longpackagename', 'description' => 'generic description', 'version' => '1.1.0'],
                        ['name' => 'vendor/somepackage', 'description' => 'generic description', 'version' => '1.0.0'],
                    ],
                ],
            ],
        ]);

        $this->createInstalledJson([
            self::getPackage('vendor/apackage', '1.0.0'),
            self::getPackage('vendor/longpackagename', '1.0.0'),
            self::getPackage('vendor/somepackage', '1.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '-N' => true]);
        self::assertSame(
'vendor/apackage
vendor/longpackagename
vendor/somepackage', trim($appTester->getDisplay(true))); // trim() is fine here, but see CAUTION above

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--outdated' => true, '-N' => true]);
        self::assertSame(
'Legend:
! patch or minor release available - update recommended
~ major release available - update possible
vendor/apackage
vendor/longpackagename', trim($appTester->getDisplay(true))); // trim() is fine here, but see CAUTION above
    }

    public function testOutdatedShowsTheInstallableUpdateAlongsideAReleaseStillInTheCooldownPeriod(): void
    {
        $this->initProjectWithCooldownPeriod('1.0.0');

        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'outdated', '--strict' => true]));
        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('c newer release still in the cooldown period - not installable yet', $display);
        self::assertMatchesRegularExpression('{^vendor/package 1\.0\.0 <highlight>! 1\.1\.0 \(2\.0\.0 in \d+d(?: \d+h)?\)</highlight>}m', $display);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--format' => 'json']);
        $json = json_decode($appTester->getDisplay(true), true);
        self::assertSame('1.1.0', $json['installed'][0]['latest']);
        self::assertSame('semver-safe-update', $json['installed'][0]['latest-status']);
        self::assertSame('2.0.0', $json['installed'][0]['cooldown-latest']);
        self::assertArrayHasKey('cooldown-available-in', $json['installed'][0]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/package', '--latest' => true]);
        $display = $appTester->getDisplay(true);
        self::assertMatchesRegularExpression('{^latest   : <highlight>1\.1\.0</highlight>$}m', $display);
        self::assertMatchesRegularExpression('{^cooldown : 2\.0\.0 \(still in the cooldown period, \d+ days?(?: \d+ hours?)? left\)$}m', $display);
    }

    public function testOutdatedIgnoresWithheldReleasesOlderThanTheInstallableUpdate(): void
    {
        $this->initProjectWithCooldownPeriod('1.0.0', [
            '1.0.0' => '2020-01-01T00:00:00+00:00',
            '1.0.1' => '2999-01-01T00:00:00+00:00',
            '1.1.0' => '2020-02-01T00:00:00+00:00',
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated']);
        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('vendor/package 1.0.0 <highlight>! 1.1.0</highlight>', $display);
        self::assertStringNotContainsString('1.0.1', $display);
    }

    public function testOutdatedShowsAReleaseStillInTheCooldownPeriodOnceOnTheNewestInstallableVersion(): void
    {
        $this->initProjectWithCooldownPeriod('1.1.0');

        // listed with the time left, but not counted as outdated since it cannot be installed yet
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true]));
        self::assertMatchesRegularExpression('{^vendor/package 1\.1\.0 c 2\.0\.0 \(\d+d(?: \d+h)? left\)}m', $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--format' => 'json']);
        $json = json_decode($appTester->getDisplay(true), true);
        self::assertSame('2.0.0', $json['installed'][0]['latest']);
        self::assertSame('cooldown', $json['installed'][0]['latest-status']);
        // the release date stays the package-supplied one, which this fixture does not set
        self::assertSame('', $json['installed'][0]['latest-release-date']);
        self::assertArrayHasKey('cooldown-available-in', $json['installed'][0]);

        // overriding the period shows the newest release regardless of the policy
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'outdated', '--cooldown-period' => '0']);
        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('vendor/package 1.1.0 ~ 2.0.0', $display);
        self::assertStringNotContainsString('cooldown period', $display);
    }

    public function testOutdatedIgnoresWithheldBackportsOlderThanTheInstalledVersion(): void
    {
        $this->initProjectWithCooldownPeriod('2.0.0', [
            '1.9.5' => '2999-01-01T00:00:00+00:00',
            '2.0.0' => '2020-01-01T00:00:00+00:00',
            '2.0.1' => '2999-06-01T00:00:00+00:00',
        ]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true]));
        // the backport clears first but is older than what is installed, so the newer release is the one shown
        self::assertMatchesRegularExpression('{^vendor/package 2\.0\.0 c 2\.0\.1 \(\d+d(?: \d+h)? left\)}m', $appTester->getDisplay(true));
    }

    public function testOutdatedTreatsAnInstalledVersionStillInTheCooldownPeriodAsUpToDate(): void
    {
        $this->initProjectWithCooldownPeriod('1.1.0', [
            '1.0.0' => '2020-01-01T00:00:00+00:00',
            '1.1.0' => '2999-01-01T00:00:00+00:00',
        ]);

        // the selector cannot offer 1.1.0, but falling back to 1.0.0 would be a downgrade, not an update
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true]));
        $display = $appTester->getDisplay(true);
        self::assertStringNotContainsString('1.0.0', $display);
        self::assertStringNotContainsString('[none matched]', $display);
    }

    /**
     * @dataProvider provideRangeOnlyOptions
     */
    public function testOutdatedRangeOnlyDoesNotOfferTheDevBranchWhenTheInstalledVersionIsStillInTheCooldownPeriod(string $option): void
    {
        $this->initProjectWithDevBranchAndCooldownPeriod([
            ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.0.0', 'published-time' => '2020-01-01T00:00:00+00:00'],
            ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.0', 'published-time' => '2999-01-01T00:00:00+00:00'],
            ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.1', 'published-time' => '2999-02-01T00:00:00+00:00'],
            ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.x-dev'],
        ]);
        $this->createInstalledJson([self::getPackage('vendor/package', '1.1.0')]);

        // no stable release in range is installable yet, so prefer-stable falls back to 1.1.x-dev, which is no update
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'outdated', '--strict' => true, $option => true]));
        $display = $appTester->getDisplay(true);
        self::assertStringNotContainsString('1.1.x-dev', $display);
        self::assertMatchesRegularExpression('{^vendor/package 1\.1\.0 c 1\.1\.1 \(\d+d(?: \d+h)? left\)}m', $display);
    }

    /**
     * @dataProvider provideRangeOnlyOptions
     */
    public function testOutdatedRangeOnlyOffersTheDevBranchWhenTheInstalledVersionIsGone(string $option): void
    {
        $this->initProjectWithDevBranchAndCooldownPeriod([
            ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.1', 'published-time' => '2999-02-01T00:00:00+00:00'],
            ['name' => 'vendor/package', 'description' => 'generic description', 'version' => '1.1.x-dev'],
        ]);
        $this->createInstalledJson([self::getPackage('vendor/package', '1.1.0')]);

        // update would move to 1.1.x-dev, and the withheld 1.1.1 is older than it so it is not mentioned
        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'outdated', '--strict' => true, $option => true]));
        self::assertStringContainsString('vendor/package 1.1.0 <highlight>! 1.1.x-dev</highlight>'."\n", $appTester->getDisplay(true));
    }

    public static function provideRangeOnlyOptions(): array
    {
        return [
            'minor-only' => ['--minor-only'],
            'patch-only' => ['--patch-only'],
        ];
    }

    /**
     * @param list<array<string, string>> $versions
     */
    private function initProjectWithDevBranchAndCooldownPeriod(array $versions): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => $versions,
                ],
            ],
            'require' => ['vendor/package' => '^1.0'],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => ['policy' => ['cooldown' => ['period' => '1 week']]],
        ]);
    }

    public function testShowingASinglePackageMentionsAReleaseStillInTheCooldownPeriod(): void
    {
        $this->initProjectWithCooldownPeriod('1.1.0');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/package', '--latest' => true]);
        self::assertMatchesRegularExpression('{^latest   : 2\.0\.0 \(still in the cooldown period, \d+ days?(?: \d+ hours?)? left\)$}m', $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/package', '--latest' => true, '--format' => 'json']);
        $json = json_decode($appTester->getDisplay(true), true);
        self::assertSame('2.0.0', $json['latest']);
        self::assertSame('cooldown', $json['latest-status']);
        self::assertArrayHasKey('cooldown-available-in', $json);
    }

    /**
     * @param array<string, string> $versions version => published-time
     */
    private function initProjectWithCooldownPeriod(string $installedVersion, array $versions = ['1.0.0' => '2020-01-01T00:00:00+00:00', '1.1.0' => '2020-02-01T00:00:00+00:00', '2.0.0' => '2999-01-01T00:00:00+00:00']): void
    {
        $packages = [];
        foreach ($versions as $version => $publishedTime) {
            $packages[] = ['name' => 'vendor/package', 'description' => 'generic description', 'version' => $version, 'published-time' => $publishedTime];
        }

        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => $packages,
                ],
            ],
            'require' => ['vendor/package' => '*'],
            'config' => ['policy' => ['cooldown' => ['period' => '1 week']]],
        ]);

        $this->createInstalledJson([self::getPackage('vendor/package', $installedVersion)]);
    }

    public function testVersionIsPrintedLiterally(): void
    {
        $this->initTempComposer([
            'repositories' => [],
            'require' => ['vendor/pkg' => '*'],
        ]);
        $this->createInstalledJson([self::getPackage('vendor/pkg', 'dev-<fg=foo>x</>')]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/pkg']);
        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('versions : * dev-<fg=foo>x</>', $appTester->getDisplay(true));
    }

    public function testPackageMetadataIsPrintedLiterally(): void
    {
        $this->initTempComposer([
            'repositories' => [],
            'require' => ['vendor/pkg' => '*'],
        ]);
        $package = self::getPackage('vendor/pkg', '1.0.0');
        $package->setDescription('A <fg=foo>description</>');
        $package->setKeywords(['<href=https://example.org>keyword</>']);
        $package->setHomepage('<fg=foo>https://example.org</>');
        $package->setSupport(['issues' => '<error>https://example.org</error>']);
        $package->setSuggests(['other/pkg' => '<fg=foo>reason</>']);
        $package->setLicense(['<fg=foo>MIT</>']);
        $package->setAbandoned('<fg=foo>new/pkg</>');
        $this->createInstalledJson([$package]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', 'package' => 'vendor/pkg']);
        $appTester->assertCommandIsSuccessful();
        $output = $appTester->getDisplay(true);
        self::assertStringContainsString('descrip. : A <fg=foo>description</>', $output);
        self::assertStringContainsString('keywords : <href=https://example.org>keyword</>', $output);
        self::assertStringContainsString('homepage : <fg=foo>https://example.org</>', $output);
        self::assertStringContainsString('issues : <error>https://example.org</error>', $output);
        self::assertStringContainsString('other/pkg <fg=foo>reason</>', $output);
        self::assertStringContainsString('license  : <fg=foo>MIT</>', $output);
        self::assertStringContainsString('The author suggests using the <fg=foo>new/pkg</> package instead.', $output);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show']);
        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('A <fg=foo>description</>', $appTester->getDisplay(true));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'show', '--tree' => true]);
        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('vendor/pkg 1.0.0 A <fg=foo>description</>', $appTester->getDisplay(true));
    }
}
