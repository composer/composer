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
use Composer\Package\BasePackage;
use Composer\Package\Link;
use Composer\Package\Locker;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Test\TestCase;

class UpdateCommandTest extends TestCase
{
    public function testUpdateLockRepairsConflictedContentHash(): void
    {
        $dir = $this->initTempComposer(['name' => 'vendor/test', 'repositories' => []]);
        copy(__DIR__.'/../Json/Fixtures/composer-lock-merge-conflict-simple.txt', $dir.'/composer.lock');

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(['command' => 'update', '--lock' => true, '--no-audit' => true]);

        self::assertSame(0, $exitCode, $appTester->getDisplay(true));
        $expectedHash = Locker::getContentHash((string) file_get_contents($dir.'/composer.json'));
        self::assertSame($expectedHash, (new JsonFile($dir.'/composer.lock'))->read()['content-hash']);
    }

    /**
     * @dataProvider provideUpdates
     * @param array<mixed>   $composerJson
     * @param array<mixed>   $command
     * @param ?array<string> $createLockPackages
     */
    public function testUpdate(array $composerJson, array $command, string $expected, ?array $createLockPackages = null): void
    {
        $this->initTempComposer($composerJson);

        if ($createLockPackages !== null) {
            $this->createComposerLock(array_map(
                static function (string $packages): BasePackage {
                    return self::getPackage($packages);
                },
                $createLockPackages
            ));
        }

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true], $command));

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));
    }

    public static function provideUpdates(): \Generator
    {
        $rootDepAndTransitiveDep = [
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0', 'require' => ['dep/pkg' => '^1']],
                        ['name' => 'dep/pkg', 'version' => '1.0.0', 'replace' => ['replaced/pkg' => '1.0.0']],
                        ['name' => 'dep/pkg', 'version' => '1.0.1', 'replace' => ['replaced/pkg' => '1.0.1']],
                        ['name' => 'dep/pkg', 'version' => '1.0.2', 'replace' => ['replaced/pkg' => '1.0.2']],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
            ],
        ];

        yield 'simple update' => [
            $rootDepAndTransitiveDep,
            [],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
  - Locking dep/pkg (1.0.2)
  - Locking root/req (1.0.0)
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
  - Installing dep/pkg (1.0.2)
  - Installing root/req (1.0.0)
OUTPUT
        ];

        yield 'simple update with very verbose output' => [
            $rootDepAndTransitiveDep,
            ['-vv' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Dependency resolution completed in %f seconds
Analyzed %d packages to resolve dependencies
Analyzed %d rules to resolve dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
Installs: dep/pkg:1.0.2, root/req:1.0.0
  - Locking dep/pkg (1.0.2) from package repo (defining 4 packages)
  - Locking root/req (1.0.0) from package repo (defining 4 packages)
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
Installs: dep/pkg:1.0.2, root/req:1.0.0
  - Installing dep/pkg (1.0.2)
  - Installing root/req (1.0.0)
OUTPUT
        ];

        yield 'update with temporary constraint + --no-install' => [
            $rootDepAndTransitiveDep,
            ['--with' => ['dep/pkg:1.0.0'], '--no-install' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
  - Locking dep/pkg (1.0.0)
  - Locking root/req (1.0.0)
OUTPUT
        ];

        yield 'update with temporary constraint failing resolution' => [
            $rootDepAndTransitiveDep,
            ['--with' => ['dep/pkg:^2']],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires root/req 1.* -> satisfiable by root/req[1.0.0].
    - root/req 1.0.0 requires dep/pkg ^1 -> found dep/pkg[1.0.0, 1.0.1, 1.0.2] but it conflicts with your temporary update constraint (dep/pkg:^2).
OUTPUT
        ];

        yield 'update with temporary constraint failing resolution on root package' => [
            $rootDepAndTransitiveDep,
            ['--with' => ['root/req:^2']],
            <<<OUTPUT
The temporary constraint "^2" for "root/req" must be a subset of the constraint in your composer.json (1.*)
Run `composer require root/req` or `composer require root/req:^2` instead to replace the constraint
OUTPUT
        ];

        yield 'update & bump' => [
            $rootDepAndTransitiveDep,
            ['--bump-after-update' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
  - Locking dep/pkg (1.0.2)
  - Locking root/req (1.0.0)
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
  - Installing dep/pkg (1.0.2)
  - Installing root/req (1.0.0)
Bumping dependencies
<warning>Warning: Bumping dependency constraints is not recommended for libraries as it will narrow down your dependencies and may cause problems for your users.</warning>
<warning>If your package is not a library, you can explicitly specify the "type" by using "composer config type project".</warning>
<warning>Alternatively you can use --bump-after-update=dev to only bump dependencies within "require-dev".</warning>
No requirements to update in ./composer.json.
OUTPUT
            ,
            [],
        ];

        yield 'update & bump with lock' => [
            $rootDepAndTransitiveDep,
            ['--bump-after-update' => true, '--lock' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Nothing to modify in lock file
Installing dependencies from lock file (including require-dev)
Nothing to install, update or remove
OUTPUT
            ,
            [],
        ];

        yield 'update & bump dev only' => [
            $rootDepAndTransitiveDep,
            ['--bump-after-update' => 'dev'],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 2 installs, 0 updates, 0 removals
  - Locking dep/pkg (1.0.2)
  - Locking root/req (1.0.0)
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
  - Installing dep/pkg (1.0.2)
  - Installing root/req (1.0.0)
Bumping dependencies
No requirements to update in ./composer.json.
OUTPUT
            ,
            [],
        ];

        yield 'update & bump with failing update' => [
            $rootDepAndTransitiveDep,
            ['--with' => ['dep/pkg:^2'], '--bump-after-update' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires root/req 1.* -> satisfiable by root/req[1.0.0].
    - root/req 1.0.0 requires dep/pkg ^1 -> found dep/pkg[1.0.0, 1.0.1, 1.0.2] but it conflicts with your temporary update constraint (dep/pkg:^2).
OUTPUT
        ];

        yield 'update with replaced name filter fails to resolve' => [
            $rootDepAndTransitiveDep,
            ['--with' => ['replaced/pkg:^2']],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires root/req 1.* -> satisfiable by root/req[1.0.0].
    - root/req 1.0.0 requires dep/pkg ^1 -> found dep/pkg[1.0.0, 1.0.1, 1.0.2] but it conflicts with your temporary update constraint (replaced/pkg:^2).
OUTPUT
        ];

        $twoDepsThatMustBeUpdatedTogether = [
            'type' => 'project',
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'acme/foo', 'version' => '1.0.0'],
                        ['name' => 'acme/foo', 'version' => '1.2.0'],
                        ['name' => 'acme/bar', 'version' => '1.0.0', 'require' => ['acme/foo' => '^1.0.0']],
                        ['name' => 'acme/bar', 'version' => '1.2.0', 'require' => ['acme/foo' => '^1.2.0']],
                    ],
                ],
            ],
            'require' => [
                'acme/foo' => '^1.0.0',
                'acme/bar' => '^1.0.0',
            ],
        ];

        yield 'update & bump without specifying package' => [
            $twoDepsThatMustBeUpdatedTogether,
            ['--bump-after-update' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 0 installs, 2 updates, 0 removals
  - Upgrading acme/bar (1.0.0 => 1.2.0)
  - Upgrading acme/foo (1.0.0 => 1.2.0)
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
  - Installing acme/foo (1.2.0)
  - Installing acme/bar (1.2.0)
Bumping dependencies
./composer.json would be updated with:
 - require.acme/foo: ^1.2.0
 - require.acme/bar: ^1.2.0
OUTPUT
            ,
            ['acme/foo', 'acme/bar'],
        ];

        yield 'update & bump of single dependency without "--with-all-dependencies"' => [
            $twoDepsThatMustBeUpdatedTogether,
            ['packages' => ['acme/bar:^1.2'], '--bump-after-update' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires acme/bar ^1.0.0 -> satisfiable by acme/bar[1.2.0].
    - acme/bar 1.2.0 requires acme/foo ^1.2.0 -> found acme/foo[1.2.0] but the package is fixed to 1.0.0 (lock file version) by a partial update and that version does not match. Make sure you list it as an argument for the update command.

Use the option --with-all-dependencies (-W) to allow upgrades, downgrades and removals for packages currently locked to specific versions.
OUTPUT
            ,
            ['acme/foo', 'acme/bar'],
        ];

        yield 'update & bump of single dependency with "--with-all-dependencies"' => [
            $twoDepsThatMustBeUpdatedTogether,
            ['packages' => ['acme/bar:^1.2'], '--bump-after-update' => true, '--with-all-dependencies' => true],
            <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 0 installs, 2 updates, 0 removals
  - Upgrading acme/bar (1.0.0 => 1.2.0)
  - Upgrading acme/foo (1.0.0 => 1.2.0)
Installing dependencies from lock file (including require-dev)
Package operations: 2 installs, 0 updates, 0 removals
  - Installing acme/foo (1.2.0)
  - Installing acme/bar (1.2.0)
Bumping dependencies
./composer.json would be updated with:
 - require.acme/foo: ^1.2.0
 - require.acme/bar: ^1.2.0
OUTPUT
            ,
            ['acme/foo', 'acme/bar'],
        ];
    }

    public function testUpdateWithPatchOnly(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0'],
                        ['name' => 'root/req', 'version' => '1.0.1'],
                        ['name' => 'root/req', 'version' => '1.1.0'],
                        ['name' => 'root/req2', 'version' => '1.0.0'],
                        ['name' => 'root/req2', 'version' => '1.0.1'],
                        ['name' => 'root/req2', 'version' => '1.1.0'],
                        ['name' => 'root/req3', 'version' => '1.0.0'],
                        ['name' => 'root/req3', 'version' => '1.0.1'],
                        ['name' => 'root/req3', 'version' => '1.1.0'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
                'root/req2' => '1.*',
                'root/req3' => '1.*',
            ],
        ]);

        $package = self::getPackage('root/req', '1.0.0');
        $package2 = self::getPackage('root/req2', '1.0.0');
        $package3 = self::getPackage('root/req3', '1.0.0');
        $this->createComposerLock([$package, $package2, $package3]);

        $appTester = $this->getApplicationTester();
        // root/req fails because of incompatible --with requirement
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--patch-only' => true, '--with' => ['root/req:^1.1']]));

        $expected = <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Your requirements could not be resolved to an installable set of packages.

  Problem 1
    - Root composer.json requires root/req 1.*, found root/req[1.0.0, 1.0.1, 1.1.0] but it conflicts with your temporary update constraint (root/req:[[>= 1.1.0.0-dev < 2.0.0.0-dev] [>= 1.0.0.0-dev < 1.1.0.0-dev]]).
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));

        $appTester = $this->getApplicationTester();
        // root/req upgrades to 1.0.1 as that is compatible with the --with requirement now
        // root/req2 upgrades to 1.0.1 only due to --patch-only
        // root/req3 does not update as it is not in the allowlist
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--patch-only' => true, '--with' => ['root/req:^1.0.1'], 'packages' => ['root/req', 'root/req2']]));

        $expected = <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 0 installs, 2 updates, 0 removals
  - Upgrading root/req (1.0.0 => 1.0.1)
  - Upgrading root/req2 (1.0.0 => 1.0.1)
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));
    }

    public function testInteractiveModeThrowsIfNoPackageToUpdate(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
            ],
        ]);
        $this->createComposerLock([self::getPackage('root/req', '1.0.0')]);
        self::expectExceptionMessage('Could not find any package with new versions available');

        $appTester = $this->getApplicationTester();
        $appTester->setInputs(['']);
        $appTester->run(['command' => 'update', '--interactive' => true]);
    }

    public function testInteractiveModeThrowsIfNoPackageEntered(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0'],
                        ['name' => 'root/req', 'version' => '1.0.1'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
            ],
        ]);
        $this->createComposerLock([self::getPackage('root/req', '1.0.0')]);
        self::expectExceptionMessage('No package named "" is installed.');

        $appTester = $this->getApplicationTester();
        $appTester->setInputs(['']);
        $appTester->run(['command' => 'update', '--interactive' => true]);
    }

    /**
     * @dataProvider provideInteractiveUpdates
     * @param array<mixed> $packageNames
     */
    public function testInteractiveTmp(array $packageNames, string $expected): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0', 'require' => ['dep/pkg' => '^1']],
                        ['name' => 'dep/pkg', 'version' => '1.0.0'],
                        ['name' => 'dep/pkg', 'version' => '1.0.1'],
                        ['name' => 'dep/pkg', 'version' => '1.0.2'],
                        ['name' => 'another-dep/pkg', 'version' => '1.0.2'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
            ],
        ]);

        $rootPackage = self::getPackage('root/req');
        $packages = [$rootPackage];

        foreach ($packageNames as $pkg => $ver) {
            $currentPkg = self::getPackage($pkg, $ver);
            array_push($packages, $currentPkg);
        }

        $rootPackage->setRequires([
            'dep/pkg' => new Link(
                'root/req',
                'dep/pkg',
                new MatchAllConstraint(),
                Link::TYPE_REQUIRE,
                '^1'
            ),
            'another-dep/pkg' => new Link(
                'root/req',
                'another-dep/pkg',
                new MatchAllConstraint(),
                Link::TYPE_REQUIRE,
                '^1'
            ),
        ]);

        $this->createComposerLock($packages);
        $this->createInstalledJson($packages);

        $appTester = $this->getApplicationTester();
        $appTester->setInputs(array_merge(array_keys($packageNames), ['', 'yes']));
        $appTester->run([
            'command' => 'update', '--interactive' => true,
            '--no-audit' => true,
            '--dry-run' => true,
        ]);

        self::assertStringEndsWith(
            trim($expected),
            trim($appTester->getDisplay(true))
        );
    }

    public function provideInteractiveUpdates(): \Generator
    {
        yield [
            ['dep/pkg' => '1.0.1'],
            <<<OUTPUT
Lock file operations: 1 install, 1 update, 0 removals
  - Locking another-dep/pkg (1.0.2)
  - Upgrading dep/pkg (1.0.1 => 1.0.2)
Installing dependencies from lock file (including require-dev)
Package operations: 1 install, 1 update, 0 removals
  - Upgrading dep/pkg (1.0.1 => 1.0.2)
  - Installing another-dep/pkg (1.0.2)
OUTPUT
        ];

        yield [
            ['dep/pkg' => '1.0.1', 'another-dep/pkg' => '1.0.2'],
            <<<OUTPUT
Lock file operations: 0 installs, 1 update, 0 removals
  - Upgrading dep/pkg (1.0.1 => 1.0.2)
Installing dependencies from lock file (including require-dev)
Package operations: 0 installs, 1 update, 0 removals
  - Upgrading dep/pkg (1.0.1 => 1.0.2)
OUTPUT
        ];
    }

    public function testNoSecurityBlockingAllowsInsecurePackages(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vulnerable/pkg', 'version' => '1.0.0'],
                        ['name' => 'vulnerable/pkg', 'version' => '1.1.0'],
                    ],
                    'security-advisories' => [
                        'vulnerable/pkg' => [
                            [
                                'advisoryId' => 'PKSA-test-001',
                                'packageName' => 'vulnerable/pkg',
                                'remoteId' => 'CVE-2024-1234',
                                'title' => 'Test Security Vulnerability',
                                'link' => 'https://example.com/advisory',
                                'cve' => 'CVE-2024-1234',
                                'affectedVersions' => '>=1.1.0,<2.0.0',
                                'source' => 'test',
                                'reportedAt' => '2024-01-01 00:00:00',
                                'composerRepository' => 'Package Repository',
                                'severity' => 'high',
                                'sources' => [
                                    [
                                        'name' => 'test',
                                        'remoteId' => 'CVE-2024-1234',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'require' => [
                'vulnerable/pkg' => '^1.0',
            ],
        ]);

        // Test 1: Without --no-security-blocking, the vulnerable version 1.1.0 should be filtered out
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true]);

        $display = $appTester->getDisplay(true);
        // Should lock the secure version 1.0.0, not the vulnerable 1.1.0
        self::assertStringContainsString('Locking vulnerable/pkg (1.0.0)', $display);
        self::assertStringNotContainsString('Locking vulnerable/pkg (1.1.0)', $display);

        // Test 2: With --no-security-blocking, the vulnerable version 1.1.0 should be allowed
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--no-security-blocking' => true]);

        $display = $appTester->getDisplay(true);
        // Should lock the latest version 1.1.0 even though it's vulnerable
        self::assertStringContainsString('Locking vulnerable/pkg (1.1.0)', $display);
        self::assertStringNotContainsString('Locking vulnerable/pkg (1.0.0)', $display);
    }

    public function testNoBlockingAllowsMalwareFlaggedPackages(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'malicious/pkg', 'version' => '1.0.0'],
                        ['name' => 'malicious/pkg', 'version' => '1.1.0'],
                    ],
                    'filter' => [
                        'malware' => [
                            [
                                'package' => 'malicious/pkg',
                                'constraint' => '>=1.1.0',
                                'reason' => 'malware',
                            ],
                        ],
                    ],
                ],
            ],
            'require' => [
                'malicious/pkg' => '^1.0',
            ],
        ]);

        // Without --no-blocking, the malware-flagged 1.1.0 must be filtered out.
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true]);

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Locking malicious/pkg (1.0.0)', $display);
        self::assertStringNotContainsString('Locking malicious/pkg (1.1.0)', $display);

        // With --no-blocking, the malware-flagged 1.1.0 must come through.
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--no-blocking' => true]);

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Locking malicious/pkg (1.1.0)', $display);
        self::assertStringNotContainsString('Locking malicious/pkg (1.0.0)', $display);
    }

    public function testNoCooldownOnlyDisablesCooldownBlocking(): void
    {
        $recent = gmdate('Y-m-d H:i:s', time() - 3600);
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'fresh/pkg', 'version' => '1.0.0', 'time' => '2020-01-01 00:00:00'],
                        ['name' => 'fresh/pkg', 'version' => '1.1.0', 'time' => $recent],
                        ['name' => 'malicious/pkg', 'version' => '1.0.0', 'time' => '2020-01-01 00:00:00'],
                        ['name' => 'malicious/pkg', 'version' => '1.1.0', 'time' => '2020-01-01 00:00:00'],
                    ],
                    'filter' => [
                        'malware' => [
                            [
                                'package' => 'malicious/pkg',
                                'constraint' => '>=1.1.0',
                                'reason' => 'malware',
                            ],
                        ],
                    ],
                ],
            ],
            'require' => [
                'fresh/pkg' => '^1.0',
                'malicious/pkg' => '^1.0',
            ],
            'config' => ['policy' => ['cooldown' => ['period' => '7 days']]],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true]);

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Locking fresh/pkg (1.0.0)', $display);
        self::assertStringContainsString('Locking malicious/pkg (1.0.0)', $display);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--no-cooldown' => true]);

        $display = $appTester->getDisplay(true);
        self::assertStringContainsString('Locking fresh/pkg (1.1.0)', $display);
        self::assertStringContainsString('Locking malicious/pkg (1.0.0)', $display);
    }

    public function testBumpAfterUpdateWithoutLockfile(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/a', 'version' => '1.0.0'],
                        ['name' => 'root/a', 'version' => '1.1.0'],
                    ],
                ],
            ],
            'require-dev' => [
                'root/a' => '^1.0.0',
            ],
            'config' => [
                'lock' => false,
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true,  '--no-audit' => true, '--bump-after-update' => 'dev']));

        $expected = <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Package operations: 1 install, 0 updates, 0 removals
  - Installing root/a (1.1.0)
Bumping dependencies
./composer.json would be updated with:
 - require-dev.root/a: ^1.1.0
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));
    }

    public function testUpdateWithTemporaryConstraintUsingWildcard(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/a', 'version' => '1.0.0'],
                        ['name' => 'root/a', 'version' => '2.0.0'],
                        ['name' => 'root/ab', 'version' => '1.0.0'],
                        ['name' => 'root/ab', 'version' => '2.0.0'],
                        ['name' => 'root/abc', 'version' => '1.0.0'],
                        ['name' => 'root/abc', 'version' => '2.0.0'],
                    ],
                ],
            ],
            'require' => [
                'root/a' => '^1 || ^2',
                'root/ab' => '^1 || ^2',
                'root/abc' => '^1 || ^2',
            ],
        ]);

        $package = self::getPackage('root/a', '2.0.0');
        $package2 = self::getPackage('root/ab', '2.0.0');
        $package3 = self::getPackage('root/abc', '2.0.0');
        $this->createComposerLock([$package, $package2, $package3]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--with' => ['root/*:^1']]));

        $expected = <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 0 installs, 3 updates, 0 removals
  - Downgrading root/a (2.0.0 => 1.0.0)
  - Downgrading root/ab (2.0.0 => 1.0.0)
  - Downgrading root/abc (2.0.0 => 1.0.0)
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--with' => ['root/ab*:^1']]));

        $expected = <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Lock file operations: 0 installs, 2 updates, 0 removals
  - Downgrading root/ab (2.0.0 => 1.0.0)
  - Downgrading root/abc (2.0.0 => 1.0.0)
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));
    }

    public function testUpdateWithTemporaryConstraintWildcardFailsIntersection(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/a', 'version' => '1.0.0'],
                        ['name' => 'root/a', 'version' => '2.0.0'],
                        ['name' => 'root/ab', 'version' => '1.0.0'],
                        ['name' => 'root/ab', 'version' => '2.0.0'],
                    ],
                ],
            ],
            'require' => [
                'root/a' => '^1',
                'root/ab' => '^1',
            ],
        ]);

        $package = self::getPackage('root/a', '1.0.0');
        $package2 = self::getPackage('root/ab', '1.0.0');
        $this->createComposerLock([$package, $package2]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--with' => ['root/*:^2']]));

        $expected = <<<OUTPUT
The temporary constraint "^2" for "root/*" matching "root/a" must be a subset of the constraint in your composer.json (^1)
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));
    }

    public function testUpdateWithTemporaryConstraintWildcardMatchingNothing(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/a', 'version' => '1.0.0'],
                        ['name' => 'root/a', 'version' => '2.0.0'],
                    ],
                ],
            ],
            'require' => [
                'root/a' => '^1 || ^2',
            ],
        ]);

        $package = self::getPackage('root/a', '2.0.0');
        $this->createComposerLock([$package]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--with' => ['other/*:^1']]));

        $expected = <<<OUTPUT
Loading composer repositories with package information
Updating dependencies
Nothing to modify in lock file
OUTPUT;

        self::assertStringMatchesFormat(trim($expected), trim($appTester->getDisplay(true)));
    }

    public function testJsonFormatReportsInstallsOnStdout(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0', 'require' => ['dep/pkg' => '^1']],
                        ['name' => 'dep/pkg', 'version' => '1.0.2'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(
            ['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(0, $exitCode);
        self::assertSame([
            'operations' => [
                [
                    'name' => 'dep/pkg',
                    'type' => 'install',
                    'direct' => false,
                    'to' => ['version' => '1.0.2', 'reference' => null],
                ],
                [
                    'name' => 'root/req',
                    'type' => 'install',
                    'direct' => true,
                    'to' => ['version' => '1.0.0', 'reference' => null],
                ],
            ],
        ], json_decode($appTester->getDisplay(true), true));

        $errorOutput = $appTester->getErrorOutput(true);
        self::assertStringContainsString('Lock file operations: 2 installs, 0 updates, 0 removals', $errorOutput);
        self::assertStringContainsString('  - Locking dep/pkg (1.0.2)', $errorOutput);
        self::assertStringNotContainsString('"operations"', $errorOutput);
    }

    public function testJsonFormatReportsUpdatesAndUninstalls(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'acme/foo', 'version' => '1.0.0'],
                        ['name' => 'acme/foo', 'version' => '1.2.0'],
                    ],
                ],
            ],
            'require' => [
                'acme/foo' => '^1.0',
            ],
        ]);

        $this->createComposerLock([
            self::getPackage('acme/foo', '1.0.0'),
            self::getPackage('old/pkg', '2.0.0'),
        ]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(
            ['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(0, $exitCode);
        $report = json_decode($appTester->getDisplay(true), true);
        self::assertIsArray($report);
        $operations = $report['operations'];
        usort($operations, static function (array $a, array $b): int {
            return strcmp($a['name'], $b['name']);
        });

        self::assertSame([
            [
                'name' => 'acme/foo',
                'type' => 'update',
                'direct' => true,
                'from' => ['version' => '1.0.0', 'reference' => null],
                'to' => ['version' => '1.2.0', 'reference' => null],
            ],
            [
                'name' => 'old/pkg',
                'type' => 'uninstall',
                'direct' => false,
                'from' => ['version' => '2.0.0', 'reference' => null],
            ],
        ], $operations);

        $errorOutput = $appTester->getErrorOutput(true);
        self::assertStringContainsString('Upgrading acme/foo (1.0.0 => 1.2.0)', $errorOutput);
        self::assertStringContainsString('Removing old/pkg (2.0.0)', $errorOutput);
    }

    public function testJsonFormatTreatsDevRequiresAsDirect(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'dev/tool', 'version' => '3.1.0'],
                    ],
                ],
            ],
            'require-dev' => [
                'dev/tool' => '^3',
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(
            ['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame([
            'operations' => [
                [
                    'name' => 'dev/tool',
                    'type' => 'install',
                    'direct' => true,
                    'to' => ['version' => '3.1.0', 'reference' => null],
                ],
            ],
        ], json_decode($appTester->getDisplay(true), true));
    }

    public function testJsonFormatPrefersSourceReferenceAndFallsBackToDistReference(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        [
                            'name' => 'with/source',
                            'version' => '1.0.0',
                            'source' => ['type' => 'git', 'url' => 'https://example.org/with-source.git', 'reference' => 'sourceref'],
                            'dist' => ['type' => 'zip', 'url' => 'https://example.org/with-source.zip', 'reference' => 'distref1'],
                        ],
                        [
                            'name' => 'dist/only',
                            'version' => '1.0.0',
                            'dist' => ['type' => 'zip', 'url' => 'https://example.org/dist-only.zip', 'reference' => 'distref2'],
                        ],
                    ],
                ],
            ],
            'require' => [
                'with/source' => '^1',
                'dist/only' => '^1',
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(
            ['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        $report = json_decode($appTester->getDisplay(true), true);
        self::assertIsArray($report);
        $references = [];
        foreach ($report['operations'] as $operation) {
            $references[$operation['name']] = $operation['to']['reference'];
        }
        ksort($references);

        self::assertSame(['dist/only' => 'distref2', 'with/source' => 'sourceref'], $references);
    }

    public function testJsonFormatSkipsMirrorOnlyUpdates(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        [
                            'name' => 'acme/foo',
                            'version' => '1.0.0',
                            'dist' => ['type' => 'zip', 'url' => 'https://example.org/new-mirror.zip', 'reference' => 'newref'],
                        ],
                    ],
                ],
            ],
            'require' => [
                'acme/foo' => '^1.0',
            ],
        ]);

        $locked = self::getPackage('acme/foo', '1.0.0');
        $locked->setDistType('zip');
        $locked->setDistUrl('https://example.org/old-mirror.zip');
        $locked->setDistReference('oldref');
        $this->createComposerLock([$locked]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(
            ['command' => 'update', '--lock' => true, '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(0, $exitCode);
        self::assertSame(['operations' => []], json_decode($appTester->getDisplay(true), true));
    }

    public function testJsonFormatOutputsNothingOnStdoutWhenResolutionFails(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '^2',
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(
            ['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertNotSame(0, $exitCode);
        self::assertSame('', $appTester->getDisplay(true));
        self::assertStringContainsString('Your requirements could not be resolved', $appTester->getErrorOutput(true));
    }

    public function testTextFormatDoesNotWriteJsonToStdout(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packages' => [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'root/req', 'version' => '1.0.0'],
                    ],
                ],
            ],
            'require' => [
                'root/req' => '1.*',
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(
            ['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--no-install' => true, '--format' => 'text'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(0, $exitCode);
        self::assertSame('', $appTester->getDisplay(true));
        self::assertStringContainsString('  - Locking root/req (1.0.0)', $appTester->getErrorOutput(true));
    }

    public function testUnsupportedFormatFails(): void
    {
        $this->initTempComposer(['require' => []]);

        $appTester = $this->getApplicationTester();
        $exitCode = $appTester->run(['command' => 'update', '--dry-run' => true, '--no-audit' => true, '--format' => 'xml']);

        self::assertSame(1, $exitCode);
        self::assertSame('Unsupported format "xml". See help for supported formats.', trim($appTester->getDisplay(true)));
    }
}
