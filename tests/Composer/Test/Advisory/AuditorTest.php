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

namespace Composer\Test\Advisory;

use Composer\Advisory\CooldownAuditor;
use Composer\Advisory\PartialSecurityAdvisory;
use Composer\Advisory\SecurityAdvisory;
use Composer\FilterList\FilterListEntry;
use Composer\FilterList\FilterListProvider\FilterListProviderSet;
use Composer\IO\BufferIO;
use Composer\Package\CompleteAliasPackage;
use Composer\Package\CompletePackage;
use Composer\Package\Package;
use Composer\Package\Version\VersionParser;
use Composer\Policy\AbandonedPolicyConfig;
use Composer\Policy\CooldownPolicyConfig;
use Composer\Policy\AdvisoriesPolicyConfig;
use Composer\Policy\CustomListPolicyConfig;
use Composer\Policy\ListPolicyConfig;
use Composer\Policy\IgnoreIdRule;
use Composer\Policy\IgnorePackageRule;
use Composer\Policy\IgnoreSeverityRule;
use Composer\Policy\IgnoreUnreachable;
use Composer\Policy\MalwarePolicyConfig;
use Composer\Policy\PolicyConfig;
use Composer\Repository\ComposerRepository;
use Composer\Repository\PackageRepository;
use Composer\Repository\RepositorySet;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\TestCase;
use Composer\Advisory\Auditor;
use DateTimeImmutable;
use InvalidArgumentException;

final class AuditorTest extends TestCase
{
    public static function auditProvider()
    {
        yield 'Test no advisories returns 0' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package2', '9.0.0', '9.0.0'),
                    new Package('vendor1/package1', '9.0.0', '9.0.0'),
                    new Package('vendor3/package1', '9.0.0', '9.0.0'),
                ],
                'warningOnly' => true,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.',
        ];

        yield 'Test with advisories returns 1' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package2', '9.0.0', '9.0.0'),
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                    new Package('vendor3/package1', '9.0.0', '9.0.0'),
                ],
                'warningOnly' => true,
            ],
            'expected' => Auditor::STATUS_FAILED,
            'output' => '<warning>Found 2 security vulnerability advisories affecting 1 package:</warning>
Package: vendor1/package1
Severity: high
Advisory ID: ID4
CVE: CVE3
Title: advisory4
URL: https://advisory.example.com/advisory4
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00
--------
Package: vendor1/package1
Severity: medium
Advisory ID: ID5
CVE: '.'
Title: advisory5
URL: https://advisory.example.com/advisory5
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00',
        ];

        yield 'advisories reported only' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                ],
                'warningOnly' => true,
                'advisories' => ListPolicyConfig::AUDIT_REPORT,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => '<warning>Found 2 security vulnerability advisories affecting 1 package:</warning>
Package: vendor1/package1
Severity: high
Advisory ID: ID4
CVE: CVE3
Title: advisory4
URL: https://advisory.example.com/advisory4
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00
--------
Package: vendor1/package1
Severity: medium
Advisory ID: ID5
CVE: '.'
Title: advisory5
URL: https://advisory.example.com/advisory5
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00',
        ];

        yield 'advisories failing are shown as error' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                ],
                'warningOnly' => false,
            ],
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'Found 2 security vulnerability advisories affecting 1 package:
Package: vendor1/package1
Severity: high
Advisory ID: ID4
CVE: CVE3
Title: advisory4
URL: https://advisory.example.com/advisory4
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00
--------
Package: vendor1/package1
Severity: medium
Advisory ID: ID5
CVE: '.'
Title: advisory5
URL: https://advisory.example.com/advisory5
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00',
        ];

        yield 'advisories reported only are shown as warning even if not warningOnly' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                ],
                'warningOnly' => false,
                'advisories' => ListPolicyConfig::AUDIT_REPORT,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => '<warning>Found 2 security vulnerability advisories affecting 1 package:</warning>
Package: vendor1/package1
Severity: high
Advisory ID: ID4
CVE: CVE3
Title: advisory4
URL: https://advisory.example.com/advisory4
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00
--------
Package: vendor1/package1
Severity: medium
Advisory ID: ID5
CVE: '.'
Title: advisory5
URL: https://advisory.example.com/advisory5
Affected versions: >=8,<8.2.2|>=1,<2.5.6
Reported at: 2022-05-25T13:21:00+00:00',
        ];

        yield 'advisories ignored' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                ],
                'warningOnly' => false,
                'advisories' => ListPolicyConfig::AUDIT_IGNORE,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => '',
        ];

        yield 'advisories ignored are omitted from json' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                ],
                'warningOnly' => false,
                'advisories' => ListPolicyConfig::AUDIT_IGNORE,
                'format' => Auditor::FORMAT_JSON,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => '{
    "abandoned": [],
    "filter": [],
    "cooldown": []
}',
        ];

        yield 'advisories ignored with summary format' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                ],
                'warningOnly' => false,
                'advisories' => ListPolicyConfig::AUDIT_IGNORE,
                'format' => Auditor::FORMAT_SUMMARY,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => '',
        ];

        $abandonedWithReplacement = new CompletePackage('vendor/abandoned', '1.0.0', '1.0.0');
        $abandonedWithReplacement->setAbandoned('foo/bar');
        $abandonedNoReplacement = new CompletePackage('vendor/abandoned2', '1.0.0', '1.0.0');
        $abandonedNoReplacement->setAbandoned(true);

        yield 'abandoned packages ignored' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_IGNORE,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.',
        ];

        yield 'abandoned packages individually ignored via full vendor' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_FAIL,
                'ignore-abandoned' => ['vendor/*' => null],
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.',
        ];

        yield 'abandoned packages individually ignored via package name' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_FAIL,
                'ignore-abandoned' => [$abandonedWithReplacement->getName() => null, $abandonedNoReplacement->getName() => null],
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.',
        ];

        yield 'abandoned packages individually ignored not matching package name' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_FAIL,
                'ignore-abandoned' => ['acme/test' => 'ignoring because yolo'],
            ],
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 2 abandoned packages:
vendor/abandoned is abandoned. Use foo/bar instead.
vendor/abandoned2 is abandoned. No replacement was suggested.',
        ];

        yield 'abandoned packages reported only' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => true,
                'abandoned' => ListPolicyConfig::AUDIT_REPORT,
            ],
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.
Found 2 abandoned packages:
vendor/abandoned is abandoned. Use foo/bar instead.
vendor/abandoned2 is abandoned. No replacement was suggested.',
        ];

        yield 'abandoned packages fails' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_FAIL,
                'format' => Auditor::FORMAT_TABLE,
            ],
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 2 abandoned packages:
+-------------------+----------------------------------------------------------------------------------+
| Abandoned Package | Suggested Replacement                                                            |
+-------------------+----------------------------------------------------------------------------------+
| vendor/abandoned  | foo/bar                                                                          |
| vendor/abandoned2 | none                                                                             |
+-------------------+----------------------------------------------------------------------------------+',
        ];

        yield 'vulnerable and abandoned packages fails' => [
            'data' => [
                'packages' => [
                    new Package('vendor1/package1', '8.2.1', '8.2.1'),
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_FAIL,
                'format' => Auditor::FORMAT_TABLE,
            ],
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'Found 2 security vulnerability advisories affecting 1 package:
+-------------------+----------------------------------------------------------------------------------+
| Package           | vendor1/package1                                                                 |
| Severity          | high                                                                             |
| Advisory ID       | ID4                                                                              |
| CVE               | CVE3                                                                             |
| Title             | advisory4                                                                        |
| URL               | https://advisory.example.com/advisory4                                           |
| Affected versions | >=8,<8.2.2|>=1,<2.5.6                                                            |
| Reported at       | 2022-05-25T13:21:00+00:00                                                        |
+-------------------+----------------------------------------------------------------------------------+
+-------------------+----------------------------------------------------------------------------------+
| Package           | vendor1/package1                                                                 |
| Severity          | medium                                                                           |
| Advisory ID       | ID5                                                                              |
| CVE               |                                                                                  |
| Title             | advisory5                                                                        |
| URL               | https://advisory.example.com/advisory5                                           |
| Affected versions | >=8,<8.2.2|>=1,<2.5.6                                                            |
| Reported at       | 2022-05-25T13:21:00+00:00                                                        |
+-------------------+----------------------------------------------------------------------------------+
Found 2 abandoned packages:
+-------------------+----------------------------------------------------------------------------------+
| Abandoned Package | Suggested Replacement                                                            |
+-------------------+----------------------------------------------------------------------------------+
| vendor/abandoned  | foo/bar                                                                          |
| vendor/abandoned2 | none                                                                             |
+-------------------+----------------------------------------------------------------------------------+',
        ];

        yield 'abandoned packages fails with json format' => [
            'data' => [
                'packages' => [
                    $abandonedWithReplacement,
                    $abandonedNoReplacement,
                ],
                'warningOnly' => false,
                'abandoned' => ListPolicyConfig::AUDIT_FAIL,
                'format' => Auditor::FORMAT_JSON,
            ],
            'expected' => Auditor::STATUS_FAILED,
            'output' => '{
    "advisories": [],
    "abandoned": {
        "vendor/abandoned": "foo/bar",
        "vendor/abandoned2": null
    },
    "filter": [],
    "cooldown": []
}',
        ];
    }

    /**
     * @dataProvider auditProvider
     * @phpstan-param array<string, mixed> $data
     */
    public function testAudit(array $data, int $expected, string $output): void
    {
        if (count($data['packages']) === 0) {
            $this->expectException(InvalidArgumentException::class);
        }
        $policyConfig = $this->createPolicyConfig(
            $data['abandoned'] ?? ListPolicyConfig::AUDIT_IGNORE,
            false,
            null,
            'test-list',
            [],
            [],
            $data['ignore-abandoned'] ?? [],
            $data['advisories'] ?? ListPolicyConfig::AUDIT_FAIL
        );
        $auditor = new Auditor();
        $result = $auditor->audit($io = new BufferIO(), $this->getRepoSet(), $policyConfig, $data['packages'], $data['format'] ?? Auditor::FORMAT_PLAIN, $data['warningOnly']);
        self::assertSame($expected, $result);
        self::assertSame($output, trim(str_replace("\r", '', $io->getOutput())));
    }

    public function ignoredIdsProvider(): \Generator
    {
        yield 'ignore by CVE' => [
            [
                new Package('vendor1/package1', '3.0.0.0', '3.0.0'),
            ],
            ['CVE1' => null],
            0,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor1/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID1'],
                ['text' => 'CVE: CVE1'],
                ['text' => 'Title: advisory1'],
                ['text' => 'URL: https://advisory.example.com/advisory1'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
            ],
        ];
        yield 'ignore by CVE with reasoning' => [
            [
                new Package('vendor1/package1', '3.0.0.0', '3.0.0'),
            ],
            ['CVE1' => 'A good reason'],
            0,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor1/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID1'],
                ['text' => 'CVE: CVE1'],
                ['text' => 'Title: advisory1'],
                ['text' => 'URL: https://advisory.example.com/advisory1'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
                ['text' => 'Ignore reason: A good reason'],
            ],
        ];
        yield 'ignore by advisory id' => [
            [
                new Package('vendor1/package2', '3.0.0.0', '3.0.0'),
            ],
            ['ID2' => null],
            0,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor1/package2'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID2'],
                ['text' => 'CVE: '],
                ['text' => 'Title: advisory2'],
                ['text' => 'URL: https://advisory.example.com/advisory2'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
            ],
        ];
        yield 'ignore by remote id' => [
            [
                new Package('vendorx/packagex', '3.0.0.0', '3.0.0'),
            ],
            ['RemoteIDx' => null],
            0,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendorx/packagex'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: IDx'],
                ['text' => 'CVE: CVE5'],
                ['text' => 'Title: advisory17'],
                ['text' => 'URL: https://advisory.example.com/advisory17'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2015-05-25T13:21:00+00:00'],
            ],
        ];
        yield 'ignore by package name' => [
            [
                new Package('vendor1/package1', '3.0.0.0', '3.0.0'),
            ],
            ['vendor1/package1' => null],
            0,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor1/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID1'],
                ['text' => 'CVE: CVE1'],
                ['text' => 'Title: advisory1'],
                ['text' => 'URL: https://advisory.example.com/advisory1'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
            ],
        ];
        yield 'ignore by package name with reasoning' => [
            [
                new Package('vendor1/package1', '3.0.0.0', '3.0.0'),
            ],
            ['vendor1/package1' => 'Package has known safe usage'],
            0,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor1/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID1'],
                ['text' => 'CVE: CVE1'],
                ['text' => 'Title: advisory1'],
                ['text' => 'URL: https://advisory.example.com/advisory1'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
                ['text' => 'Ignore reason: Package has known safe usage'],
            ],
        ];
        yield '1 vulnerability, 0 ignored' => [
            [
                new Package('vendor1/package1', '3.0.0.0', '3.0.0'),
            ],
            [],
            1,
            [
                ['text' => 'Found 1 security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor1/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID1'],
                ['text' => 'CVE: CVE1'],
                ['text' => 'Title: advisory1'],
                ['text' => 'URL: https://advisory.example.com/advisory1'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
            ],
        ];
        yield '1 vulnerability, 3 ignored affecting 2 packages' => [
            [
                new Package('vendor3/package1', '3.0.0.0', '3.0.0'),
                // RemoteIDx
                new Package('vendorx/packagex', '3.0.0.0', '3.0.0'),
                // ID3, ID6
                new Package('vendor2/package1', '3.0.0.0', '3.0.0'),
            ],
            ['RemoteIDx' => null, 'ID3' => null, 'ID6' => null],
            1,
            [
                ['text' => 'Found 3 ignored security vulnerability advisories affecting 2 packages:'],
                ['text' => 'Package: vendor2/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID3'],
                ['text' => 'CVE: CVE2'],
                ['text' => 'Title: advisory3'],
                ['text' => 'URL: https://advisory.example.com/advisory3'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2022-05-25T13:21:00+00:00'],
                ['text' => 'Ignore reason: None specified'],
                ['text' => '--------'],
                ['text' => 'Package: vendor2/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID6'],
                ['text' => 'CVE: CVE4'],
                ['text' => 'Title: advisory6'],
                ['text' => 'URL: https://advisory.example.com/advisory6'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2015-05-25T13:21:00+00:00'],
                ['text' => 'Ignore reason: None specified'],
                ['text' => '--------'],
                ['text' => 'Package: vendorx/packagex'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: IDx'],
                ['text' => 'CVE: CVE5'],
                ['text' => 'Title: advisory17'],
                ['text' => 'URL: https://advisory.example.com/advisory17'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2015-05-25T13:21:00+00:00'],
                ['text' => 'Ignore reason: None specified'],
                ['text' => 'Found 1 security vulnerability advisory affecting 1 package:'],
                ['text' => 'Package: vendor3/package1'],
                ['text' => 'Severity: medium'],
                ['text' => 'Advisory ID: ID7'],
                ['text' => 'CVE: CVE5'],
                ['text' => 'Title: advisory7'],
                ['text' => 'URL: https://advisory.example.com/advisory7'],
                ['text' => 'Affected versions: >=3,<3.4.3|>=1,<2.5.6'],
                ['text' => 'Reported at: 2015-05-25T13:21:00+00:00'],
            ],
        ];
    }

    /**
     * @dataProvider ignoredIdsProvider
     * @phpstan-param array<Package> $packages
     * @phpstan-param array<string>|array<string,string> $ignoredIds
     * @phpstan-param 0|positive-int $exitCode
     * @phpstan-param list<array{text: string, verbosity?: \Composer\IO\IOInterface::*, regex?: true}|array{ask: string, reply: string}|array{auth: array{string, string, string|null}}> $expectedOutput
     */
    public function testAuditWithIgnore($packages, $ignoredIds, $exitCode, $expectedOutput): void
    {
        $policyConfig = $this->createPolicyConfig(
            ListPolicyConfig::AUDIT_IGNORE,
            false,
            null,
            'test-list',
            $ignoredIds
        );
        $auditor = new Auditor();
        $result = $auditor->audit($io = $this->getIOMock(), $this->getRepoSet(), $policyConfig, $packages, Auditor::FORMAT_PLAIN, false);
        $io->expects($expectedOutput, true);
        self::assertSame($exitCode, $result);
    }

    public function ignoreSeverityProvider(): \Generator
    {
        yield 'ignore medium' => [
            [
                new Package('vendor1/package1', '2.0.0.0', '2.0.0'),
            ],
            ['medium' => null],
            1,
            [
                ['text' => 'Found 2 ignored security vulnerability advisories affecting 1 package:'],
            ],
        ];
        yield 'ignore high' => [
            [
                new Package('vendor1/package1', '2.0.0.0', '2.0.0'),
            ],
            ['high' => null],
            1,
            [
                ['text' => 'Found 1 ignored security vulnerability advisory affecting 1 package:'],
            ],
        ];
        yield 'ignore high and medium' => [
            [
                new Package('vendor1/package1', '2.0.0.0', '2.0.0'),
            ],
            ['high' => null, 'medium' => null],
            0,
            [
                ['text' => 'Found 3 ignored security vulnerability advisories affecting 1 package:'],
            ],
        ];
    }

    public function testAuditWithIgnoreUnreachable(): void
    {
        $packages = [
            new Package('vendor1/package1', '3.0.0.0', '3.0.0'),
        ];

        $errorMessage = 'The "https://example.org/packages.json" file could not be downloaded: HTTP/1.1 404 Not Found';

        // Create a mock RepositorySet that simulates multiple repositories with the middle one being unreachable
        $repoSet = $this->getMockBuilder(RepositorySet::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMatchingSecurityAdvisories'])
            ->getMock();

        $repoSet->method('getMatchingSecurityAdvisories')
            ->willReturnCallback(static function ($packages, $allowPartialAdvisories, $ignoreUnreachable) use ($errorMessage): array {
                if (!$ignoreUnreachable) {
                    throw new \Composer\Downloader\TransportException($errorMessage, 404);
                }

                // Simulate multiple repositories with the middle one being unreachable
                // First and third repositories have advisories, middle one is unreachable
                return [
                    'advisories' => [
                        'vendor1/package1' => [
                            new SecurityAdvisory(
                                'vendor1/package1',
                                'CVE-2023-12345',
                                new Constraint('=', '3.0.0.0'),
                                'First repo advisory',
                                [['name' => 'test', 'remoteId' => '1']],
                                new DateTimeImmutable('2023-01-01', new \DateTimeZone('UTC')),
                                'CVE-2023-12345',
                                'https://example.com/advisory/1',
                                'medium'
                            ),
                            new SecurityAdvisory(
                                'vendor1/package1',
                                'CVE-2023-67890',
                                new Constraint('=', '3.0.0.0'),
                                'Third repo advisory',
                                [['name' => 'test', 'remoteId' => '3']],
                                new DateTimeImmutable('2023-01-01', new \DateTimeZone('UTC')),
                                'CVE-2023-67890',
                                'https://example.com/advisory/3',
                                'high'
                            ),
                        ],
                    ],
                    'unreachableRepos' => [$errorMessage],
                ];
            });

        $auditor = new Auditor();

        // Test without ignoreUnreachable flag
        try {
            $auditor->audit(new BufferIO(), $repoSet, $this->createPolicyConfig(), $packages, Auditor::FORMAT_PLAIN, false);
            self::fail('Expected TransportException was not thrown');
        } catch (\Composer\Downloader\TransportException $e) {
            self::assertStringContainsString('HTTP/1.1 404 Not Found', $e->getMessage());
        }

        // Test with ignoreUnreachable flag
        $io = new BufferIO();
        $result = $auditor->audit($io, $repoSet, $this->createPolicyConfig(ListPolicyConfig::AUDIT_IGNORE, true), $packages, Auditor::FORMAT_PLAIN, false);

        // Should find advisories from the reachable repositories
        self::assertSame(Auditor::STATUS_FAILED, $result);

        $output = $io->getOutput();
        self::assertStringContainsString('The following repositories were unreachable:', $output);
        self::assertStringContainsString('HTTP/1.1 404 Not Found', $output);

        // Verify that advisories from reachable repositories were found
        self::assertStringContainsString('First repo advisory', $output);
        self::assertStringContainsString('Third repo advisory', $output);
        self::assertStringContainsString('CVE-2023-12345', $output);
        self::assertStringContainsString('CVE-2023-67890', $output);

        // Test with JSON format
        $io = new BufferIO();
        $result = $auditor->audit($io, $repoSet, $this->createPolicyConfig(ListPolicyConfig::AUDIT_IGNORE, true), $packages, Auditor::FORMAT_JSON, false);
        self::assertSame(Auditor::STATUS_FAILED, $result);

        $json = json_decode($io->getOutput(), true);
        self::assertArrayHasKey('unreachable-repositories', $json);
        self::assertCount(1, $json['unreachable-repositories']);
        self::assertStringContainsString('HTTP/1.1 404 Not Found', $json['unreachable-repositories'][0]);

        // Verify that advisories from reachable repositories were included in JSON output
        self::assertArrayHasKey('advisories', $json);
        self::assertArrayHasKey('vendor1/package1', $json['advisories']);
        self::assertCount(2, $json['advisories']['vendor1/package1']);

        // Check first advisory
        self::assertSame('CVE-2023-12345', $json['advisories']['vendor1/package1'][0]['cve']);
        self::assertSame('First repo advisory', $json['advisories']['vendor1/package1'][0]['title']);

        // Check second advisory
        self::assertSame('CVE-2023-67890', $json['advisories']['vendor1/package1'][1]['cve']);
        self::assertSame('Third repo advisory', $json['advisories']['vendor1/package1'][1]['title']);
    }

    /**
     * @dataProvider ignoreSeverityProvider
     * @phpstan-param array<Package> $packages
     * @phpstan-param array<string> $ignoredSeverities
     * @phpstan-param 0|positive-int $exitCode
     * @phpstan-param list<array{text: string, verbosity?: \Composer\IO\IOInterface::*, regex?: true}|array{ask: string, reply: string}|array{auth: array{string, string, string|null}}> $expectedOutput
     */
    public function testAuditWithIgnoreSeverity($packages, $ignoredSeverities, $exitCode, $expectedOutput): void
    {
        $policyConfig = $this->createPolicyConfig(
            ListPolicyConfig::AUDIT_IGNORE,
            false,
            null,
            'test-list',
            [],
            array_keys($ignoredSeverities)
        );
        $auditor = new Auditor();
        $result = $auditor->audit($io = $this->getIOMock(), $this->getRepoSet(), $policyConfig, $packages, Auditor::FORMAT_PLAIN, false);
        $io->expects($expectedOutput, true);
        self::assertSame($exitCode, $result);
    }

    public static function filteredProvider(): \Generator
    {
        $matchingEntry = new FilterListEntry(
            'vendor/package',
            new Constraint('>=', '8.0.0.0'),
            'test-list',
            null,
            'internal',
            'ID-test-1'
        );
        $matchingEntryWithDetails = new FilterListEntry(
            'vendor/package',
            new Constraint('>=', '8.0.0.0'),
            'test-list',
            'https://example.com/filtered',
            'internal',
            'ID-test-1'
        );
        $nonMatchingEntry = new FilterListEntry(
            'vendor/package',
            new Constraint('>=', '10.0.0.0'),
            'test-list',
            null,
            'internal',
            'ID-test-1'
        );
        $matchingEntryWithSource = new FilterListEntry(
            'vendor/package',
            new Constraint('>=', '8.0.0.0'),
            'test-list',
            'https://example.com/filtered',
            'internal',
            'ID-test-1',
            'aikido'
        );

        yield 'AUDIT_IGNORE skips filter processing' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$matchingEntry]],
            'filtered' => ListPolicyConfig::AUDIT_IGNORE,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.',
        ];

        yield 'AUDIT_FAIL with no matching entry returns STATUS_OK' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$nonMatchingEntry]],
            'filtered' => ListPolicyConfig::AUDIT_FAIL,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.',
        ];

        yield 'AUDIT_FAIL with matching entry returns STATUS_FAILED (plain)' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$matchingEntry]],
            'filtered' => ListPolicyConfig::AUDIT_FAIL,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 1 package matching filters:
vendor/package matched dependency policy "test-list". Reason: internal.',
        ];

        yield 'AUDIT_FAIL with matching entry shows url and reason (plain)' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$matchingEntryWithDetails]],
            'filtered' => ListPolicyConfig::AUDIT_FAIL,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 1 package matching filters:
vendor/package matched dependency policy "test-list". Reason: internal. URL: https://example.com/filtered.',
        ];

        yield 'AUDIT_FAIL with matching entry shows source (plain)' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$matchingEntryWithSource]],
            'filtered' => ListPolicyConfig::AUDIT_FAIL,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 1 package matching filters:
vendor/package matched dependency policy "test-list". Reason: internal. URL: https://example.com/filtered. Source: aikido.',
        ];

        yield 'AUDIT_REPORT with matching entry returns STATUS_OK' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$matchingEntry]],
            'filtered' => ListPolicyConfig::AUDIT_REPORT,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_OK,
            'output' => 'No security vulnerability advisories found.
<warning>Found 1 package matching filters:</warning>
vendor/package matched dependency policy "test-list". Reason: internal.',
        ];

        yield 'AUDIT_FAIL with matching entry shows summary line only (summary format)' => [
            'packages' => [new Package('vendor/package', '9.0.0', '9.0.0')],
            'filterEntriesByList' => ['test-list' => [$matchingEntry]],
            'filtered' => ListPolicyConfig::AUDIT_FAIL,
            'format' => Auditor::FORMAT_SUMMARY,
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 1 package matching filters.',
        ];

        yield 'AUDIT_FAIL with multiple matching packages shows plural form' => [
            'packages' => [
                new Package('vendor/package', '9.0.0.0', '9.0.0'),
                new Package('vendor/other', '1.0.0.0', '10.0.0'),
            ],
            'filterEntriesByList' => [
                'test-list' => [
                    $matchingEntry,
                    new FilterListEntry('vendor/other', new Constraint('>=', '1.0.0.0'), 'test-list', null, 'internal', 'ID-TEST'),
                ],
            ],
            'filtered' => ListPolicyConfig::AUDIT_FAIL,
            'format' => Auditor::FORMAT_PLAIN,
            'expected' => Auditor::STATUS_FAILED,
            'output' => 'No security vulnerability advisories found.
Found 2 packages matching filters:
vendor/package matched dependency policy "test-list". Reason: internal.
vendor/other matched dependency policy "test-list". Reason: internal.',
        ];
    }

    /**
     * @dataProvider filteredProvider
     * @param array<Package> $packages
     * @param array<string, list<FilterListEntry>> $filterEntriesByList
     * @param ListPolicyConfig::AUDIT_* $filtered
     * @param 'json'|'plain'|'summary'|'table' $format
     */
    public function testAuditWithFilter(array $packages, array $filterEntriesByList, string $filtered, string $format, int $expected, string $output): void
    {
        $providerSet = $this->getMockBuilder(FilterListProviderSet::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMatchingFilterLists'])
            ->getMock();

        $providerSet
            ->method('getMatchingFilterLists')
            ->willReturn(['filter' => $filterEntriesByList, 'unreachableRepos' => []]);

        $policyConfig = $this->createPolicyConfig(ListPolicyConfig::AUDIT_IGNORE, false, $filtered);

        $auditor = new Auditor();
        $result = $auditor->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $policyConfig,
            $packages,
            $format,
            true,
            $providerSet
        );

        self::assertSame($expected, $result);
        self::assertSame($output, trim(str_replace("\r", '', $io->getOutput())));
    }

    public function testAuditWithFilterJson(): void
    {
        $matchingEntry = new FilterListEntry(
            'vendor/package',
            new Constraint('>=', '8.0.0.0'),
            'test-list',
            'https://example.com/filtered',
            'Some reason',
            'ID-test'
        );

        $providerSet = $this->getMockBuilder(FilterListProviderSet::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMatchingFilterLists'])
            ->getMock();

        $providerSet->expects($this->once())
            ->method('getMatchingFilterLists')
            ->willReturn(['filter' => ['test-list' => [$matchingEntry]], 'unreachableRepos' => []]);

        $policyConfig = $this->createPolicyConfig(ListPolicyConfig::AUDIT_IGNORE, false, ListPolicyConfig::AUDIT_FAIL);

        $auditor = new Auditor();
        $result = $auditor->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $policyConfig,
            [new Package('vendor/package', '9.0.0', '9.0.0')],
            Auditor::FORMAT_JSON,
            true,
            $providerSet
        );

        self::assertSame(Auditor::STATUS_FAILED, $result);

        $json = json_decode($io->getOutput(), true);
        self::assertIsArray($json);
        self::assertArrayHasKey('filter', $json);
        self::assertArrayHasKey('vendor/package', $json['filter']);
        self::assertCount(1, $json['filter']['vendor/package']);

        $entry = $json['filter']['vendor/package'][0];
        self::assertArrayHasKey('packageName', $entry);
        self::assertSame('vendor/package', $entry['packageName']);
        self::assertArrayHasKey('listName', $entry);
        self::assertSame('test-list', $entry['listName']);
        self::assertArrayHasKey('url', $entry);
        self::assertSame('https://example.com/filtered', $entry['url']);
        self::assertArrayHasKey('reason', $entry);
        self::assertSame('Some reason', $entry['reason']);
        self::assertIsString($entry['constraint']);
    }

    public function testAuditWithFilterReportsAliasedPackageOnce(): void
    {
        $matchingEntry = new FilterListEntry(
            'vendor/package',
            new MatchAllConstraint(),
            'test-list',
            'https://example.com/filtered',
            'Some reason',
            'ID-test'
        );

        $providerSet = $this->getMockBuilder(FilterListProviderSet::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMatchingFilterLists'])
            ->getMock();

        $providerSet->method('getMatchingFilterLists')
            ->willReturn(['filter' => ['test-list' => [$matchingEntry]], 'unreachableRepos' => []]);

        $package = new CompletePackage('vendor/package', 'dev-main', 'dev-main');
        $branchAlias = new CompleteAliasPackage($package, '9.1.9999999.9999999-dev', '9.1.x-dev');

        $auditor = new Auditor();
        $auditor->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $this->createPolicyConfig(ListPolicyConfig::AUDIT_IGNORE, false, ListPolicyConfig::AUDIT_FAIL),
            [$package, $branchAlias],
            Auditor::FORMAT_JSON,
            true,
            $providerSet
        );

        $json = json_decode($io->getOutput(), true);
        self::assertCount(1, $json['filter']['vendor/package']);
    }

    public function testAuditWithFilterAndVulnerabilities(): void
    {
        $matchingEntry = new FilterListEntry(
            'vendor1/package2',
            new Constraint('>=', '8.0.0.0'),
            'test-list',
            null,
            'internal',
            'ID-test'
        );

        $providerSet = $this->getMockBuilder(FilterListProviderSet::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMatchingFilterLists'])
            ->getMock();

        $providerSet->expects($this->once())
            ->method('getMatchingFilterLists')
            ->willReturn(['filter' => ['test-list' => [$matchingEntry]], 'unreachableRepos' => []]);

        $policyConfig = $this->createPolicyConfig(ListPolicyConfig::AUDIT_IGNORE, false, ListPolicyConfig::AUDIT_FAIL);

        $auditor = new Auditor();
        // vendor1/package1 at 8.2.1 is vulnerable; vendor1/package2 at 9.0.0 matches the filter
        $result = $auditor->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $policyConfig,
            [
                new Package('vendor1/package1', '8.2.1', '8.2.1'),
                new Package('vendor1/package2', '9.0.0', '9.0.0'),
            ],
            Auditor::FORMAT_PLAIN,
            false,
            $providerSet
        );

        self::assertSame(Auditor::STATUS_FAILED, $result);
        $output = trim(str_replace("\r", '', $io->getOutput()));
        self::assertStringContainsString('Found 2 security vulnerability advisories affecting 1 package:', $output);
        self::assertStringContainsString('Found 1 package matching filters:', $output);
        self::assertStringContainsString('vendor1/package2 matched dependency policy "test-list". Reason: internal', $output);
    }

    public function testCooldownAuditWiring(): void
    {
        $now = new DateTimeImmutable('2026-01-15 12:00:00');
        $recent = new Package('vendor/recent', '2.0.0.0', '2.0.0');
        $recent->setReleaseDate(new DateTimeImmutable('2026-01-14 12:00:00')); // 1 day old, within a 7-day cooldown
        $packages = [$recent];

        // fail -> non-zero exit, JSON carries the cooldown entry
        $result = (new Auditor(new CooldownAuditor($now)))->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $this->policyConfigWithCooldown(ListPolicyConfig::AUDIT_FAIL),
            $packages,
            Auditor::FORMAT_JSON,
            false
        );
        self::assertSame(Auditor::STATUS_FAILED, $result);
        self::assertStringContainsString('"cooldown"', $io->getOutput());
        self::assertStringContainsString('vendor/recent', $io->getOutput());

        // report -> listed but does not fail the audit
        $result = (new Auditor(new CooldownAuditor($now)))->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $this->policyConfigWithCooldown(ListPolicyConfig::AUDIT_REPORT),
            $packages,
            Auditor::FORMAT_PLAIN,
            false
        );
        self::assertSame(Auditor::STATUS_OK, $result);
        self::assertStringContainsString('still in the cooldown period', $io->getOutput());

        // ignore -> not evaluated at all
        $result = (new Auditor(new CooldownAuditor($now)))->audit(
            $io = new BufferIO(),
            $this->getRepoSet(),
            $this->policyConfigWithCooldown(ListPolicyConfig::AUDIT_IGNORE),
            $packages,
            Auditor::FORMAT_PLAIN,
            false
        );
        self::assertSame(Auditor::STATUS_OK, $result);
        self::assertStringNotContainsString('still in the cooldown period', $io->getOutput());
    }

    /**
     * @param ListPolicyConfig::AUDIT_* $audit
     */
    private function policyConfigWithCooldown(string $audit): PolicyConfig
    {
        return new PolicyConfig(
            true,
            AdvisoriesPolicyConfig::disabled(),
            MalwarePolicyConfig::disabled(),
            AbandonedPolicyConfig::disabled(),
            new CooldownPolicyConfig(true, $audit, [], 7 * 24 * 3600),
            [],
            IgnoreUnreachable::default()
        );
    }

    public function testAuditSkipsDevBranchesButMatchesTheirBranchAliases(): void
    {
        $advisory = static function (string $packageName, string $id, string $affectedVersions): array {
            return [
                'advisoryId' => $id,
                'packageName' => $packageName,
                'remoteId' => $id,
                'title' => 'advisory',
                'link' => null,
                'cve' => null,
                'affectedVersions' => $affectedVersions,
                'source' => 'test',
                'reportedAt' => '2024-04-31 12:37:47',
                'composerRepository' => 'Package Repository',
                'severity' => 'high',
                'sources' => [['name' => 'test', 'remoteId' => $id]],
            ];
        };
        $repoSet = new RepositorySet();
        $repoSet->addRepository(new PackageRepository([
            'package' => [],
            'security-advisories' => [
                'acme/dev-only' => [$advisory('acme/dev-only', 'ID-DEV', '*')],
                'acme/aliased' => [$advisory('acme/aliased', 'ID-ALIAS', '<3.5')],
            ],
        ]));

        $devOnly = new CompletePackage('acme/dev-only', 'dev-main', 'dev-main');
        $aliased = new CompletePackage('acme/aliased', 'dev-main', 'dev-main');
        $aliased->setAbandoned(true);
        $branchAlias = new CompleteAliasPackage($aliased, '3.3.9999999.9999999-dev', '3.3.x-dev');

        $auditor = new Auditor();
        $result = $auditor->audit($io = new BufferIO(), $repoSet, $this->createPolicyConfig(ListPolicyConfig::AUDIT_FAIL), [$devOnly, $aliased, $branchAlias], Auditor::FORMAT_JSON, false);

        self::assertSame(Auditor::STATUS_FAILED, $result);
        $json = json_decode($io->getOutput(), true);
        self::assertSame(['acme/aliased'], array_keys($json['advisories']));
        self::assertSame('ID-ALIAS', $json['advisories']['acme/aliased'][0]['advisoryId']);
        self::assertArrayHasKey('abandoned', $json);
        self::assertSame(['acme/aliased' => null], $json['abandoned']);

        $auditor->audit($io = new BufferIO(), $repoSet, $this->createPolicyConfig(ListPolicyConfig::AUDIT_FAIL), [$devOnly, $aliased, $branchAlias], Auditor::FORMAT_PLAIN, false);
        self::assertStringContainsString('Found 1 abandoned package:', $io->getOutput());
    }

    public function testAuditOutputsPartialAdvisories(): void
    {
        $repoSet = new RepositorySet();
        $repoSet->addRepository(new PackageRepository([
            'package' => [],
            'security-advisories' => [
                'acme/lib' => [['advisoryId' => 'ACME-2026-001', 'affectedVersions' => '<1.0.1']],
            ],
        ]));

        $auditor = new Auditor();
        $result = $auditor->audit($io = new BufferIO(), $repoSet, $this->createPolicyConfig(), [new Package('acme/lib', '1.0.0.0', '1.0.0')], Auditor::FORMAT_PLAIN, false);

        self::assertSame(Auditor::STATUS_FAILED, $result);
        self::assertSame('Found 1 security vulnerability advisory affecting 1 package:
Package: acme/lib
Advisory ID: ACME-2026-001
Affected versions: <1.0.1', trim(str_replace("\r", '', $io->getOutput())));
    }

    /**
     * @param Auditor::ABANDONED_* $abandoned
     * @param ListPolicyConfig::AUDIT_*|null $filteredAudit
     * @param array<string, string|null> $ignoreAdvisories Mixed flat map of advisory IDs and package names => reason.
     * @param list<string> $ignoreSeverities
     * @param array<string, string|null> $ignoreAbandoned Package name => reason; package name may be a wildcard pattern.
     * @param ListPolicyConfig::AUDIT_* $advisoriesAudit
     */
    private function createPolicyConfig(
        string $abandoned = ListPolicyConfig::AUDIT_IGNORE,
        bool $ignoreUnreachableAudit = false,
        ?string $filteredAudit = null,
        string $filteredListName = 'test-list',
        array $ignoreAdvisories = [],
        array $ignoreSeverities = [],
        array $ignoreAbandoned = [],
        string $advisoriesAudit = ListPolicyConfig::AUDIT_FAIL
    ): PolicyConfig {
        $customLists = [];
        if ($filteredAudit !== null) {
            $customLists[$filteredListName] = new CustomListPolicyConfig($filteredListName, false, $filteredAudit, ListPolicyConfig::BLOCK_SCOPE_UPDATE, [], []);
        }

        $packageRules = [];
        $idRules = [];
        foreach ($ignoreAdvisories as $key => $reason) {
            if (strpos($key, '/') !== false) {
                $packageRules[$key][] = new IgnorePackageRule($key, new \Composer\Semver\Constraint\MatchAllConstraint(), $reason);
            } else {
                $idRules[$key] = new IgnoreIdRule($key, $reason);
            }
        }
        $severityRules = [];
        foreach ($ignoreSeverities as $severity) {
            $severityRules[$severity] = new IgnoreSeverityRule($severity);
        }
        $advisories = new AdvisoriesPolicyConfig(false, $advisoriesAudit, $packageRules, $idRules, $severityRules, ListPolicyConfig::AUDIT_REPORT);

        $abandonedIgnore = [];
        foreach ($ignoreAbandoned as $packageName => $reason) {
            $abandonedIgnore[$packageName][] = new IgnorePackageRule($packageName, new \Composer\Semver\Constraint\MatchAllConstraint(), $reason);
        }

        return new PolicyConfig(
            true,
            $advisories,
            MalwarePolicyConfig::disabled(),
            new AbandonedPolicyConfig(false, $abandoned, $abandonedIgnore),
            CooldownPolicyConfig::disabled(),
            $customLists,
            $ignoreUnreachableAudit ? IgnoreUnreachable::all() : IgnoreUnreachable::default()
        );
    }

    private function getRepoSet(): RepositorySet
    {
        $repo = $this
            ->getMockBuilder(ComposerRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasSecurityAdvisories', 'getSecurityAdvisories'])
            ->getMock();

        $repoSet = new RepositorySet();
        $repoSet->addRepository($repo);

        $repo
            ->method('hasSecurityAdvisories')
            ->willReturn(true);

        $repo
            ->method('getSecurityAdvisories')
            ->willReturnCallback(static function (array $packageConstraintMap, bool $allowPartialAdvisories): array {
                $advisories = [];

                $parser = new VersionParser();
                /**
                 * @param array<mixed> $data
                 * @param string $name
                 * @return ($allowPartialAdvisories is false ? SecurityAdvisory|null : PartialSecurityAdvisory|SecurityAdvisory|null)
                 */
                $create = static function (array $data, string $name) use ($parser, $allowPartialAdvisories, $packageConstraintMap): ?PartialSecurityAdvisory {
                    $advisory = PartialSecurityAdvisory::create($name, $data, $parser);
                    if (!$allowPartialAdvisories && !$advisory instanceof SecurityAdvisory) {
                        throw new \RuntimeException('Advisory for '.$name.' could not be loaded as a full advisory from test repo');
                    }
                    if (!$advisory->affectedVersions->matches($packageConstraintMap[$name])) {
                        return null;
                    }

                    return $advisory;
                };

                foreach (self::getMockAdvisories() as $package => $list) {
                    if (!isset($packageConstraintMap[$package])) {
                        continue;
                    }
                    $advisories[$package] = array_filter(array_map(
                        static function ($data) use ($package, $create) {
                            return $create($data, $package);
                        },
                        $list
                    ));
                }

                return ['namesFound' => array_keys($packageConstraintMap), 'advisories' => array_filter($advisories)];
            });

        return $repoSet;
    }

    /**
     * @return array<mixed>
     */
    public static function getMockAdvisories(): array
    {
        $advisories = [
            'vendor1/package1' => [
                [
                    'advisoryId' => 'ID1',
                    'packageName' => 'vendor1/package1',
                    'title' => 'advisory1',
                    'link' => 'https://advisory.example.com/advisory1',
                    'cve' => 'CVE1',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source1',
                            'remoteId' => 'RemoteID1',
                        ],
                    ],
                    'reportedAt' => '2022-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
                [
                    'advisoryId' => 'ID4',
                    'packageName' => 'vendor1/package1',
                    'title' => 'advisory4',
                    'link' => 'https://advisory.example.com/advisory4',
                    'cve' => 'CVE3',
                    'affectedVersions' => '>=8,<8.2.2|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source2',
                            'remoteId' => 'RemoteID4',
                        ],
                    ],
                    'reportedAt' => '2022-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'high',
                ],
                [
                    'advisoryId' => 'ID5',
                    'packageName' => 'vendor1/package1',
                    'title' => 'advisory5',
                    'link' => 'https://advisory.example.com/advisory5',
                    'cve' => '',
                    'affectedVersions' => '>=8,<8.2.2|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source1',
                            'remoteId' => 'RemoteID3',
                        ],
                    ],
                    'reportedAt' => '2022-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
            ],
            'vendor1/package2' => [
                [
                    'advisoryId' => 'ID2',
                    'packageName' => 'vendor1/package2',
                    'title' => 'advisory2',
                    'link' => 'https://advisory.example.com/advisory2',
                    'cve' => '',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source1',
                            'remoteId' => 'RemoteID2',
                        ],
                    ],
                    'reportedAt' => '2022-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
            ],
            'vendorx/packagex' => [
                [
                    'advisoryId' => 'IDx',
                    'packageName' => 'vendorx/packagex',
                    'title' => 'advisory17',
                    'link' => 'https://advisory.example.com/advisory17',
                    'cve' => 'CVE5',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source2',
                            'remoteId' => 'RemoteIDx',
                        ],
                    ],
                    'reportedAt' => '2015-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
            ],
            'vendor2/package1' => [
                [
                    'advisoryId' => 'ID3',
                    'packageName' => 'vendor2/package1',
                    'title' => 'advisory3',
                    'link' => 'https://advisory.example.com/advisory3',
                    'cve' => 'CVE2',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source2',
                            'remoteId' => 'RemoteID1',
                        ],
                    ],
                    'reportedAt' => '2022-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
                [
                    'advisoryId' => 'ID6',
                    'packageName' => 'vendor2/package1',
                    'title' => 'advisory6',
                    'link' => 'https://advisory.example.com/advisory6',
                    'cve' => 'CVE4',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source2',
                            'remoteId' => 'RemoteID3',
                        ],
                    ],
                    'reportedAt' => '2015-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
            ],
            'vendory/packagey' => [
                [
                    'advisoryId' => 'IDy',
                    'packageName' => 'vendory/packagey',
                    'title' => 'advisory7',
                    'link' => 'https://advisory.example.com/advisory7',
                    'cve' => 'CVE5',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source2',
                            'remoteId' => 'RemoteID4',
                        ],
                    ],
                    'reportedAt' => '2015-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
            ],
            'vendor3/package1' => [
                [
                    'advisoryId' => 'ID7',
                    'packageName' => 'vendor3/package1',
                    'title' => 'advisory7',
                    'link' => 'https://advisory.example.com/advisory7',
                    'cve' => 'CVE5',
                    'affectedVersions' => '>=3,<3.4.3|>=1,<2.5.6',
                    'sources' => [
                        [
                            'name' => 'source2',
                            'remoteId' => 'RemoteID4',
                        ],
                    ],
                    'reportedAt' => '2015-05-25 13:21:00',
                    'composerRepository' => 'https://packagist.org',
                    'severity' => 'medium',
                ],
            ],
        ];

        return $advisories;
    }

    /**
     * @dataProvider needsCompleteLoadProvider
     * @param array<string, array<SecurityAdvisory|PartialSecurityAdvisory>> $advisories
     * @param array<string> $ignoreList
     * @param array<string, string|null> $ignoredSeverities
     */
    public function testNeedsCompleteAdvisoryLoad(array $advisories, array $ignoreList, bool $expected, array $ignoredSeverities = []): void
    {
        $auditor = new Auditor();
        self::assertSame($expected, $auditor->needsCompleteAdvisoryLoad($advisories, $ignoreList, $ignoredSeverities));
    }

    /**
     * @return array<array{0: array<string, array<SecurityAdvisory|PartialSecurityAdvisory>>, 1: array<string, string|null>, 2: bool, 3?: array<string, string|null>}>
     */
    public static function needsCompleteLoadProvider(): array
    {
        return [
            'no filter or advisories' => [[], [], false],
            'packagist filters are IDs so work fine with partial advisories' => [[], ['PKSA-foo-bar' => null], false],
            'packagist filters are IDs so work fine with partial advisories/2' => [
                ['vendor1/package1' => [
                    new SecurityAdvisory('foo/bar', '123', new Constraint('=', '1.0.0.0'), 'test', [['name' => 'foo', 'remoteId' => 'remoteID']], new DateTimeImmutable()),
                    new PartialSecurityAdvisory('foo/bar', '1234', new Constraint('=', '1.0.0.0')),
                ]],
                ['PKSA-foo-bar' => 'this is fine 🔥'],
                false,
            ],
            'no advisories no need to load any further' => [[], ['CVE-2025-1234' => null], false],
            'no advisories no need to load any further/2' => [['vendor1/package1' => []], ['CVE-2025-1234' => null], false],
            'CVE filter or other non-packagist ones might need to fully load for safety if partial advisories are present' => [
                ['vendor1/package1' => [
                    new SecurityAdvisory('foo/bar', '123', new Constraint('=', '1.0.0.0'), 'test', [['name' => 'foo', 'remoteId' => 'remoteID']], new DateTimeImmutable()),
                    new PartialSecurityAdvisory('foo/bar', '1234', new Constraint('=', '1.0.0.0')),
                ]],
                ['CVE-2025-1234' => null],
                true,
            ],
            'filter does not trigger load if all advisories are fully loaded' => [
                [
                    'vendor1/package1' => [
                        new SecurityAdvisory('foo/bar', '123', new Constraint('=', '1.0.0.0'), 'test', [['name' => 'foo', 'remoteId' => 'remoteID']], new DateTimeImmutable()),
                    ],
                    'vendor1/package2' => [
                        new SecurityAdvisory('foo/bar', '1234', new Constraint('=', '1.0.0.0'), 'test', [['name' => 'foo', 'remoteId' => 'remoteID']], new DateTimeImmutable()),
                    ],
                ],
                ['CVE-2025-1234' => null],
                false,
            ],
            'severity filter needs to fully load if partial advisories are present' => [
                ['vendor1/package1' => [
                    new PartialSecurityAdvisory('foo/bar', '1234', new Constraint('=', '1.0.0.0')),
                ]],
                [],
                true,
                ['low' => null],
            ],
        ];
    }

    public function testAuditReportsPinnedNumberedBranch(): void
    {
        $result = (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet(['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']]), $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT), [$this->jwtPinned()], Auditor::FORMAT_JSON, false, null, ['lcobucci/jwt' => '482760068e']);

        self::assertSame(Auditor::STATUS_OK, $result);
        $json = json_decode($io->getOutput(), true);
        self::assertSame([], $json['advisories']);
        self::assertSame(['lcobucci/jwt' => ['version' => '5.6.x-dev', 'reference' => '482760068e', 'advisories' => ['PKSA-1']]], $json['pinned-dev-versions']);
    }

    public function testAuditReportsPinnedBranchAliasOnce(): void
    {
        $package = new CompletePackage('drupal/name', 'dev-1.x', 'dev-1.x');
        $package->setSourceReference('ae5b791');
        $alias = new CompleteAliasPackage($package, '1.9999999.9999999.9999999-dev', '1.x-dev');

        (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet(['drupal/name' => ['SA-1' => '<1.6.0']]), $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT), [$package, $alias], Auditor::FORMAT_JSON, false, null, ['drupal/name' => 'ae5b791']);

        $json = json_decode($io->getOutput(), true);
        self::assertSame(['drupal/name' => ['version' => '1.x-dev', 'reference' => 'ae5b791', 'advisories' => ['SA-1']]], $json['pinned-dev-versions']);
    }

    public function testAuditPinnedShortBranchAlias(): void
    {
        $package = new CompletePackage('acme/lib', 'dev-master', 'dev-master');
        $package->setSourceReference('abc1234');
        $alias = new CompleteAliasPackage($package, '4.0.9999999.9999999-dev', '4.0-dev');

        $json = $this->auditPinned([$package, $alias], ['acme/lib' => ['ID-1' => '>=4.0.0,<4.0.4']], ['acme/lib' => 'abc1234']);

        self::assertSame(['ID-1'], $json['pinned-dev-versions']['acme/lib']['advisories']);
    }

    public function testAuditIgnoresUnpinnedDevBranches(): void
    {
        $json = $this->auditPinned([$this->jwtPinned()], ['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']], []);

        self::assertArrayNotHasKey('pinned-dev-versions', $json);
    }

    public function testAuditPinnedBranchSkipsAdvisoryFixedInFirstRelease(): void
    {
        $json = $this->auditPinned([$this->jwtPinned()], ['lcobucci/jwt' => ['PKSA-1' => '<5.6.0']], ['lcobucci/jwt' => '482760068e']);

        self::assertArrayNotHasKey('pinned-dev-versions', $json);
    }

    public function testAuditPinnedBranchSkipsPreReleaseOnlyAdvisory(): void
    {
        // known gap: commits before the first stable release of a branch are not covered
        $json = $this->auditPinned([$this->jwtPinned()], ['lcobucci/jwt' => ['PKSA-1' => '>=5.6.0-beta1,<5.6.0-beta3']], ['lcobucci/jwt' => '482760068e']);

        self::assertArrayNotHasKey('pinned-dev-versions', $json);
    }

    public function testAuditPinnedBranchMatchedByPointIsNotListed(): void
    {
        $package = new CompletePackage('lcobucci/jwt', '5.5.9999999.9999999-dev', '5.5.x-dev');
        $package->setSourceReference('c98179c75e');

        $json = $this->auditPinned([$package], ['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']], ['lcobucci/jwt' => 'c98179c75e']);

        self::assertSame('PKSA-1', $json['advisories']['lcobucci/jwt'][0]['advisoryId']);
        self::assertArrayNotHasKey('pinned-dev-versions', $json);
    }

    public function testAuditPinnedDevWithoutNumericAliasIsSkipped(): void
    {
        $package = new CompletePackage('phpmailer/phpmailer', 'dev-master', 'dev-master');
        $package->setSourceReference('abc1234');
        $alias = new CompleteAliasPackage($package, VersionParser::DEFAULT_BRANCH_ALIAS, VersionParser::DEFAULT_BRANCH_ALIAS);

        $result = (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet(['phpmailer/phpmailer' => ['ID-1' => '*']]), $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_FAIL), [$package, $alias], Auditor::FORMAT_JSON, false, null, ['phpmailer/phpmailer' => 'abc1234']);

        self::assertSame(Auditor::STATUS_OK, $result);
        self::assertArrayNotHasKey('pinned-dev-versions', json_decode($io->getOutput(), true));
    }

    public function testAuditPinnedReferenceMismatchIsSkipped(): void
    {
        $json = $this->auditPinned([$this->jwtPinned('def5678abc')], ['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']], ['lcobucci/jwt' => 'abc1234']);

        self::assertArrayNotHasKey('pinned-dev-versions', $json);
    }

    public function testAuditPinnedIgnoreSettingKeepsOutput(): void
    {
        $repoSet = $this->pinnedRepoSet(['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']]);
        (new Auditor())->audit($ignored = new BufferIO(), $repoSet, $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_IGNORE), [$this->jwtPinned()], Auditor::FORMAT_JSON, false, null, ['lcobucci/jwt' => '482760068e']);
        (new Auditor())->audit($unpinned = new BufferIO(), $repoSet, $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT), [$this->jwtPinned()], Auditor::FORMAT_JSON, false, null, []);

        self::assertSame($unpinned->getOutput(), $ignored->getOutput());
    }

    public function testAuditPinnedOffWhenAdvisoriesIgnored(): void
    {
        $json = $this->auditPinned([$this->jwtPinned()], ['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']], ['lcobucci/jwt' => '482760068e'], ListPolicyConfig::AUDIT_REPORT, ListPolicyConfig::AUDIT_IGNORE);

        self::assertArrayNotHasKey('pinned-dev-versions', $json);
    }

    /**
     * @return iterable<string, array{0: array<string, list<IgnorePackageRule>>, 1: array<string, IgnoreIdRule>, 2: array<string, IgnoreSeverityRule>}>
     */
    public static function pinnedIgnoreProvider(): iterable
    {
        yield 'ignore-id' => [[], ['PKSA-1' => new IgnoreIdRule('PKSA-1')], []];
        yield 'ignore package' => [['lcobucci/jwt' => [new IgnorePackageRule('lcobucci/jwt', new MatchAllConstraint())]], [], []];
        yield 'ignore-severity' => [[], [], ['high' => new IgnoreSeverityRule('high')]];
    }

    /**
     * @dataProvider pinnedIgnoreProvider
     * @param array<string, list<IgnorePackageRule>> $ignore
     * @param array<string, IgnoreIdRule> $ignoreId
     * @param array<string, IgnoreSeverityRule> $ignoreSeverity
     */
    public function testAuditPinnedRespectsIgnores(array $ignore, array $ignoreId, array $ignoreSeverity): void
    {
        $policy = $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT, ListPolicyConfig::AUDIT_FAIL, $ignore, $ignoreId, $ignoreSeverity);
        (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet(['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']]), $policy, [$this->jwtPinned()], Auditor::FORMAT_JSON, false, null, ['lcobucci/jwt' => '482760068e']);

        $json = json_decode($io->getOutput(), true);
        self::assertArrayNotHasKey('pinned-dev-versions', $json);
        self::assertArrayNotHasKey('ignored-advisories', $json);
    }

    public function testAuditPinnedPlainOutput(): void
    {
        $advisories = [];
        for ($i = 1; $i <= 5; $i++) {
            $advisories['ID-'.$i] = '<=5.6.1';
        }
        (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet(['lcobucci/jwt' => $advisories]), $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT), [$this->jwtPinned()], Auditor::FORMAT_PLAIN, false, null, ['lcobucci/jwt' => '482760068e']);

        $output = $io->getOutput();
        self::assertStringContainsString('No security vulnerability advisories found.', $output);
        self::assertStringContainsString('Could not verify 1 pinned dev package against security advisories:', $output);
        self::assertStringContainsString('  - lcobucci/jwt 5.6.x-dev#482760068e: 5 advisories (ID-1, ID-2, ID-3, ...)', $output);
        self::assertStringContainsString("\nPin a tagged release, or ignore these advisories with policy.advisories.ignore-id once reviewed.", $output);
        self::assertStringNotContainsString('ID-4', $output);
    }

    public function testAuditPinnedSummaryOutput(): void
    {
        (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet(['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']]), $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT), [$this->jwtPinned()], Auditor::FORMAT_SUMMARY, false, null, ['lcobucci/jwt' => '482760068e']);

        $output = $io->getOutput();
        self::assertStringContainsString('Could not verify 1 pinned dev package against security advisories.', $output);
        self::assertStringContainsString('Run "composer audit" for details.', $output);
        self::assertStringNotContainsString('  - lcobucci/jwt', $output);
    }

    public function testAuditPinnedFailPolicy(): void
    {
        $repoSet = $this->pinnedRepoSet(['lcobucci/jwt' => ['PKSA-1' => '<=5.6.1']]);

        $failed = (new Auditor())->audit($failIo = new BufferIO(), $repoSet, $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_FAIL), [$this->jwtPinned()], Auditor::FORMAT_PLAIN, false, null, ['lcobucci/jwt' => '482760068e']);
        $reported = (new Auditor())->audit($reportIo = new BufferIO(), $repoSet, $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT), [$this->jwtPinned()], Auditor::FORMAT_PLAIN, false, null, ['lcobucci/jwt' => '482760068e']);

        self::assertSame(Auditor::STATUS_FAILED, $failed);
        self::assertSame(Auditor::STATUS_OK, $reported);
        self::assertSame(strip_tags($reportIo->getOutput()), strip_tags($failIo->getOutput()));
    }

    public function testAuditPinnedSummaryReloadsFullAdvisoriesForSeverity(): void
    {
        $repo = $this
            ->getMockBuilder(ComposerRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasSecurityAdvisories', 'getSecurityAdvisories'])
            ->getMock();
        $repo->method('hasSecurityAdvisories')->willReturn(true);
        $repo->method('getSecurityAdvisories')->willReturnCallback(static function (array $packageConstraintMap, bool $allowPartialAdvisories): array {
            $data = ['advisoryId' => 'PKSA-1', 'affectedVersions' => '<=5.6.1'];
            if (!$allowPartialAdvisories) {
                $data += ['title' => 'advisory', 'sources' => [['name' => 'test', 'remoteId' => 'PKSA-1']], 'reportedAt' => '2026-11-19 19:49:13', 'severity' => 'high'];
            }
            $advisory = PartialSecurityAdvisory::create('lcobucci/jwt', $data, new VersionParser());

            return ['namesFound' => ['lcobucci/jwt'], 'advisories' => $advisory->affectedVersions->matches($packageConstraintMap['lcobucci/jwt']) ? ['lcobucci/jwt' => [$advisory]] : []];
        });
        $repoSet = new RepositorySet();
        $repoSet->addRepository($repo);

        $policy = $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT, ListPolicyConfig::AUDIT_FAIL, [], [], ['high' => new IgnoreSeverityRule('high')]);
        (new Auditor())->audit($io = new BufferIO(), $repoSet, $policy, [$this->jwtPinned()], Auditor::FORMAT_SUMMARY, false, null, ['lcobucci/jwt' => '482760068e']);

        self::assertStringNotContainsString('Could not verify', $io->getOutput());
    }

    public function testAuditPinnedSummaryOnlyReloadsForOverlappingAdvisories(): void
    {
        $fullLoads = 0;
        $repo = $this
            ->getMockBuilder(ComposerRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasSecurityAdvisories', 'getSecurityAdvisories'])
            ->getMock();
        $repo->method('hasSecurityAdvisories')->willReturn(true);
        $repo->method('getSecurityAdvisories')->willReturnCallback(static function (array $packageConstraintMap, bool $allowPartialAdvisories) use (&$fullLoads): array {
            if (!$allowPartialAdvisories) {
                $fullLoads++;
            }
            $advisory = PartialSecurityAdvisory::create('lcobucci/jwt', ['advisoryId' => 'PKSA-old', 'affectedVersions' => '<5.0.0'], new VersionParser());

            return ['namesFound' => ['lcobucci/jwt'], 'advisories' => $advisory->affectedVersions->matches($packageConstraintMap['lcobucci/jwt']) ? ['lcobucci/jwt' => [$advisory]] : []];
        });
        $repoSet = new RepositorySet();
        $repoSet->addRepository($repo);

        $policy = $this->pinnedPolicyConfig(ListPolicyConfig::AUDIT_REPORT, ListPolicyConfig::AUDIT_FAIL, [], [], ['high' => new IgnoreSeverityRule('high')]);
        (new Auditor())->audit(new BufferIO(), $repoSet, $policy, [$this->jwtPinned()], Auditor::FORMAT_SUMMARY, false, null, ['lcobucci/jwt' => '482760068e']);

        self::assertSame(0, $fullLoads);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function pinnedAliasOrderProvider(): iterable
    {
        yield 'package first' => [false];
        yield 'alias first' => [true];
    }

    /**
     * @dataProvider pinnedAliasOrderProvider
     */
    public function testAuditPinnedNumberedBranchWinsOverNarrowerAlias(bool $aliasFirst): void
    {
        $package = new CompletePackage('acme/lib', '1.9999999.9999999.9999999-dev', '1.x-dev');
        $package->setSourceReference('abc1234');
        $alias = new CompleteAliasPackage($package, '1.5.9999999.9999999-dev', '1.5.x-dev');

        $json = $this->auditPinned($aliasFirst ? [$alias, $package] : [$package, $alias], ['acme/lib' => ['PKSA-old' => '<1.4.0']], ['acme/lib' => 'abc1234']);

        self::assertSame(['acme/lib' => ['version' => '1.x-dev', 'reference' => 'abc1234', 'advisories' => ['PKSA-old']]], $json['pinned-dev-versions'] ?? null);
    }

    private function jwtPinned(string $reference = '482760068e'): CompletePackage
    {
        $package = new CompletePackage('lcobucci/jwt', '5.6.9999999.9999999-dev', '5.6.x-dev');
        $package->setSourceReference($reference);

        return $package;
    }

    /**
     * @param array<string, array<string, string>> $advisories package name => advisory id => affected versions
     */
    private function pinnedRepoSet(array $advisories): RepositorySet
    {
        $data = [];
        foreach ($advisories as $packageName => $ids) {
            foreach ($ids as $id => $affectedVersions) {
                $data[$packageName][] = [
                    'advisoryId' => $id,
                    'packageName' => $packageName,
                    'remoteId' => $id,
                    'title' => 'advisory',
                    'link' => null,
                    'cve' => null,
                    'affectedVersions' => $affectedVersions,
                    'source' => 'test',
                    'reportedAt' => '2026-11-19 19:49:13',
                    'composerRepository' => 'Package Repository',
                    'severity' => 'high',
                    'sources' => [['name' => 'test', 'remoteId' => $id]],
                ];
            }
        }
        $repoSet = new RepositorySet();
        $repoSet->addRepository(new PackageRepository(['package' => [], 'security-advisories' => $data]));

        return $repoSet;
    }

    /**
     * @param ListPolicyConfig::AUDIT_* $pinned
     * @param ListPolicyConfig::AUDIT_* $advisoriesAudit
     * @param array<string, list<IgnorePackageRule>> $ignore
     * @param array<string, IgnoreIdRule> $ignoreId
     * @param array<string, IgnoreSeverityRule> $ignoreSeverity
     */
    private function pinnedPolicyConfig(string $pinned, string $advisoriesAudit = ListPolicyConfig::AUDIT_FAIL, array $ignore = [], array $ignoreId = [], array $ignoreSeverity = []): PolicyConfig
    {
        return new PolicyConfig(
            true,
            new AdvisoriesPolicyConfig(false, $advisoriesAudit, $ignore, $ignoreId, $ignoreSeverity, $pinned),
            MalwarePolicyConfig::disabled(),
            AbandonedPolicyConfig::disabled(),
            CooldownPolicyConfig::disabled(),
            [],
            IgnoreUnreachable::default()
        );
    }

    /**
     * @param list<\Composer\Package\PackageInterface> $packages
     * @param array<string, array<string, string>> $advisories
     * @param array<string, string> $rootReferences
     * @param ListPolicyConfig::AUDIT_* $pinned
     * @param ListPolicyConfig::AUDIT_* $advisoriesAudit
     * @return array<string, mixed>
     */
    private function auditPinned(array $packages, array $advisories, array $rootReferences, string $pinned = ListPolicyConfig::AUDIT_REPORT, string $advisoriesAudit = ListPolicyConfig::AUDIT_FAIL): array
    {
        (new Auditor())->audit($io = new BufferIO(), $this->pinnedRepoSet($advisories), $this->pinnedPolicyConfig($pinned, $advisoriesAudit), $packages, Auditor::FORMAT_JSON, false, null, $rootReferences);

        return json_decode($io->getOutput(), true);
    }
}
