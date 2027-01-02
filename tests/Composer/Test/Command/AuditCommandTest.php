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

use Composer\Advisory\Auditor;
use Composer\Package\BasePackage;
use Composer\Package\Link;
use Composer\Policy\ListPolicyConfig;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\TestCase;
use Composer\Util\Platform;
use UnexpectedValueException;

final class AuditCommandTest extends TestCase
{
    public function testSuccessfulResponseCodeWhenNoPackagesAreRequired(): void
    {
        $this->initTempComposer();

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit']);

        $appTester->assertCommandIsSuccessful();
        self::assertEquals('No packages - skipping audit.', trim($appTester->getDisplay(true)));
    }

    public function testErrorAuditingLockFileWhenItIsMissing(): void
    {
        $this->initTempComposer();
        $this->createInstalledJson([self::getPackage()]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(
            "Valid composer.json and composer.lock files are required to run this command with --locked"
        );

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--locked' => true]);
    }

    public function testAuditPackageWithNoSecurityVulnerabilities(): void
    {
        $this->initTempComposer(['repositories' => []]);
        $packages = [self::getPackage()];
        $this->createInstalledJson($packages);
        $this->createComposerLock($packages);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--locked' => true]);

        self::assertStringContainsString(
            'No security vulnerability advisories found.',
            trim($appTester->getDisplay(true))
        );
    }

    public function testErrorAuditWithNoInstalledPackages(): void
    {
        $this->initTempComposer(['require' => ['dummy/pkg' => '1.0.0']]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit']);

        self::assertSame(Auditor::STATUS_FAILED, $appTester->getStatusCode());
        self::assertStringContainsString(
            'No installed packages found. Please run "composer install" before running "audit"',
            trim($appTester->getDisplay(true))
        );
    }

    public function testErrorAuditLockedWithNoLockedPackages(): void
    {
        $this->initTempComposer(['require' => ['dummy/pkg' => '1.0.0']]);
        $this->createComposerLock();

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--locked' => true]);

        self::assertSame(Auditor::STATUS_FAILED, $appTester->getStatusCode());
        self::assertStringContainsString('run "composer update"', trim($appTester->getDisplay(true)));
    }

    public function testSuccessfulResponseCodeWhenOnlyPlatformPackagesAreRequired(): void
    {
        $this->initTempComposer(['require' => ['php' => '*'], 'require-dev' => ['ext-json' => '*']]);
        $this->createComposerLock();

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--locked' => true]);

        $appTester->assertCommandIsSuccessful();
        self::assertEquals('No packages - skipping audit.', trim($appTester->getDisplay(true)));
    }

    public function testSuccessfulResponseCodeWhenOnlyPlatformPackagesAreInstalled(): void
    {
        $this->initTempComposer(['require' => ['php' => '*', 'ext-json' => '*']]);
        $this->createInstalledJson();

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit']);

        $appTester->assertCommandIsSuccessful();
        self::assertEquals('No packages - skipping audit.', trim($appTester->getDisplay(true)));
    }

    public function testNoDevIgnoresMissingDevRequires(): void
    {
        $this->initTempComposer(['require' => ['php' => '*'], 'require-dev' => ['dummy/pkg' => '1.0.0']]);
        $this->createInstalledJson();

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--no-dev' => true]);
        $appTester->assertCommandIsSuccessful();

        $appTester->run(['command' => 'audit']);
        self::assertSame(Auditor::STATUS_FAILED, $appTester->getStatusCode());
    }

    public function testSuccessfulResponseCodeWhenRequiresAreProvidedByRootPackage(): void
    {
        $this->initTempComposer([
            'require' => ['acme/foo' => '*', 'acme/bar' => '*'],
            'provide' => ['acme/foo' => '1.0.0'],
            'replace' => ['acme/bar' => 'self.version'],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit']);

        $appTester->assertCommandIsSuccessful();
        self::assertEquals('No packages - skipping audit.', trim($appTester->getDisplay(true)));
    }

    public function testAuditPackageWithNoDevOptionPassed(): void
    {
        $this->initTempComposer();
        $devPackage = [self::getPackage()];
        $this->createInstalledJson([], $devPackage);
        $this->createComposerLock([], $devPackage);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--no-dev' => true]);

        self::assertStringContainsString(
            'No packages - skipping audit.',
            trim($appTester->getDisplay(true))
        );
    }

    public function testAuditWithMalwareAndCustomListBothFail(): void
    {
        $packages = [
            ['name' => 'safe/pkg', 'version' => '1.0.0'],
            ['name' => 'malicious/pkg', 'version' => '1.0.0'],
            ['name' => 'banned/pkg', 'version' => '1.0.0'],
        ];
        $this->initTempComposerWithFilterLists($packages);
        $this->createComposerLockWithPackages($packages);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(['command' => 'audit', '--locked' => true]);

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Found 2 packages matching filters', $display);
        self::assertStringContainsString('malicious/pkg', $display);
        self::assertStringContainsString('banned/pkg', $display);

        self::assertSame(Auditor::STATUS_FAILED, $exitCode);
    }

    public function testAuditWithCustomListAuditReportDoesNotFail(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => $packages = [
                        ['name' => 'safe/pkg', 'version' => '1.0.0'],
                        ['name' => 'banned/pkg', 'version' => '1.0.0'],
                    ],
                    'filter' => [
                        'company-banned' => [
                            ['package' => 'banned/pkg', 'constraint' => '*', 'reason' => 'company policy'],
                        ],
                    ],
                ],
            ],
            'config' => [
                'policy' => [
                    'company-banned' => ['audit' => ListPolicyConfig::AUDIT_REPORT],
                ],
            ],
        ]);

        $this->createComposerLockWithPackages($packages);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(['command' => 'audit', '--locked' => true]);

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Found 1 package matching filters', $display);
        self::assertStringContainsString('banned/pkg', $display);
        self::assertSame(Auditor::STATUS_OK, $exitCode);
    }

    public function testAuditDoesNothingWhenPolicyIsDisabledInConfig(): void
    {
        $packages = [
            ['name' => 'malicious/pkg', 'version' => '1.0.0'],
            ['name' => 'banned/pkg', 'version' => '1.0.0'],
        ];
        $this->initTempComposerWithFilterLists($packages, ['config' => ['policy' => false]]);
        $this->createComposerLockWithPackages($packages);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(['command' => 'audit', '--locked' => true]);

        self::assertSame(
            '<warning>Dependency policies are disabled (via the "policy" config or COMPOSER_POLICY env var), so the audit does not check anything.</warning>',
            trim($appTester->getDisplay(true))
        );
        self::assertSame(Auditor::STATUS_OK, $exitCode);
    }

    public function testAuditDoesNothingWhenPolicyIsDisabledViaEnv(): void
    {
        $packages = [
            ['name' => 'malicious/pkg', 'version' => '1.0.0'],
            ['name' => 'banned/pkg', 'version' => '1.0.0'],
        ];
        $this->initTempComposerWithFilterLists($packages);
        $this->createComposerLockWithPackages($packages);

        Platform::putEnv('COMPOSER_POLICY', '0');
        try {
            $appTester = $this->getApplicationTester();
            $exitCode = $appTester->run(['command' => 'audit', '--locked' => true, '--format' => 'json']);
        } finally {
            Platform::clearEnv('COMPOSER_POLICY');
        }

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Dependency policies are disabled', $display);
        self::assertStringNotContainsString('"advisories"', $display);
        self::assertStringNotContainsString('malicious/pkg', $display);
        self::assertSame(Auditor::STATUS_OK, $exitCode);
    }

    public function testAuditIgnoresAdvisoryIdsFromEnv(): void
    {
        $packages = [['name' => 'vulnerable/pkg', 'version' => '1.0.0']];
        $advisory = [
            'affectedVersions' => '<2.0.0',
            'title' => 'Some vulnerability',
            'link' => null,
            'reportedAt' => '2026-01-01 00:00:00',
            'sources' => [],
        ];
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => $packages,
                    'security-advisories' => [
                        'vulnerable/pkg' => [
                            ['advisoryId' => 'PKSA-1', 'cve' => 'CVE-2026-0001'] + $advisory,
                            ['advisoryId' => 'PKSA-2', 'cve' => 'CVE-2026-0002'] + $advisory,
                        ],
                    ],
                ],
            ],
        ]);
        $this->createComposerLockWithPackages($packages);

        $audit = function (string $ignoredIds): array {
            Platform::putEnv('COMPOSER_POLICY_ADVISORIES_IGNORE_IDS', $ignoredIds);
            try {
                $appTester = $this->getApplicationTester();
                $exitCode = $appTester->run(['command' => 'audit', '--locked' => true]);
            } finally {
                Platform::clearEnv('COMPOSER_POLICY_ADVISORIES_IGNORE_IDS');
            }

            return [$exitCode, $appTester->getDisplay(true)];
        };

        [$exitCode, $display] = $audit('CVE-2026-0001');
        self::assertSame(Auditor::STATUS_FAILED, $exitCode);
        self::assertStringContainsString('Found 1 ignored security vulnerability advisory', $display);
        self::assertStringContainsString('Found 1 security vulnerability advisory', $display);

        [$exitCode, $display] = $audit('CVE-2026-0001,PKSA-2');
        self::assertSame(Auditor::STATUS_OK, $exitCode);
        self::assertStringContainsString('Found 2 ignored security vulnerability advisories', $display);
    }

    public function testAuditDirectSkipsTransitiveDependencies(): void
    {
        $packages = [
            ['name' => 'safe/pkg', 'version' => '1.0.0'],
            ['name' => 'malicious/pkg', 'version' => '1.0.0'],
        ];
        $this->initTempComposerWithFilterLists($packages, ['require' => ['safe/pkg' => '1.0.0']]);
        $this->createComposerLockWithPackages($packages);

        foreach ([[], ['--locked' => true]] as $options) {
            $appTester = $this->getApplicationTester();
            $exitCode = $appTester->run(['command' => 'audit', '--direct' => true] + $options);

            self::assertSame(Auditor::STATUS_OK, $exitCode);
            self::assertStringNotContainsString('malicious/pkg', $appTester->getDisplay(true));
        }

        $appTester = $this->getApplicationTester();
        self::assertSame(Auditor::STATUS_FAILED, $appTester->run(['command' => 'audit', '--locked' => true]));
    }

    public function testAuditDirectIncludesReplacingPackage(): void
    {
        $this->initTempComposerWithFilterLists([['name' => 'malicious/pkg', 'version' => '1.0.0']], ['require' => ['replaced/pkg' => '*']]);
        $package = self::getPackage('malicious/pkg', '1.0.0');
        $package->setReplaces(['replaced/pkg' => new Link('malicious/pkg', 'replaced/pkg', new MatchAllConstraint(), Link::TYPE_REPLACE, '*')]);
        $this->createInstalledJson([$package]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(['command' => 'audit', '--direct' => true]);

        self::assertSame(Auditor::STATUS_FAILED, $exitCode);
        self::assertStringContainsString('malicious/pkg', $appTester->getDisplay(true));
    }

    public function testAuditDirectWithNoDirectPackagesInstalled(): void
    {
        $this->initTempComposer(['require' => ['php' => '*']]);
        $this->createInstalledJson([self::getPackage()]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'audit', '--direct' => true]);

        $appTester->assertCommandIsSuccessful();
        self::assertEquals('No direct dependencies - skipping audit.', trim($appTester->getDisplay(true)));
    }

    /**
     * @param list<array{name: string, version: string}> $packages
     * @param array<string, mixed> $extraConfig
     */
    private function initTempComposerWithFilterLists(array $packages, array $extraConfig = []): void
    {
        $this->initTempComposer($extraConfig + [
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => $packages,
                    'filter' => [
                        'malware' => [
                            ['package' => 'malicious/pkg', 'constraint' => '*', 'reason' => 'malware sample'],
                        ],
                        'company-banned' => [
                            ['package' => 'banned/pkg', 'constraint' => '*', 'reason' => 'company policy'],
                        ],
                    ],
                ],
            ],
            'config' => [
                'policy' => [
                    'company-banned' => true,
                ],
            ],
        ]);
    }

    /**
     * @param list<array{name: string, version: string}> $packages
     */
    private function createComposerLockWithPackages(array $packages): void
    {
        $packages = array_map(function (array $package): BasePackage {
            return self::getPackage($package['name'], $package['version']);
        }, $packages);

        $this->createInstalledJson($packages);
        $this->createComposerLock($packages);
    }

    public function testAbandonedReplacementIsPrintedLiterally(): void
    {
        $this->initTempComposer(['repositories' => []]);
        $package = self::getPackage('vendor/pkg');
        $package->setAbandoned('<fg=foo>new/pkg</>');
        $this->createInstalledJson([$package]);
        $this->createComposerLock([$package]);

        foreach (['plain', 'table'] as $format) {
            $appTester = $this->getApplicationTester();
            $appTester->run(['command' => 'audit', '--locked' => true, '--format' => $format, '--abandoned' => 'report']);

            self::assertStringContainsString('<fg=foo>new/pkg</>', $appTester->getDisplay(true), $format);
        }
    }
}
