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

use Composer\Test\TestCase;
use Composer\Util\Platform;
use Symfony\Component\Process\ExecutableFinder;
use Composer\Package\Dumper\ArrayDumper;
use Composer\Repository\VcsRepository;
use Composer\Repository\Vcs\SvnDriver;
use Composer\Util\Filesystem;
use Composer\Util\ProcessExecutor;
use Composer\IO\NullIO;
use Composer\Config;

/**
 * @group slow
 */
final class VcsRepositoryTest extends TestCase
{
    /**
     * @var string
     */
    private static $composerHome;
    /**
     * @var string
     */
    private static $gitRepo;
    /**
     * @var ?string
     */
    private $skipped = null;

    protected function initialize(): void
    {
        $locator = new ExecutableFinder();
        if (!$locator->find('git')) {
            $this->skipped = 'This test needs a git binary in the PATH to be able to run';

            return;
        }

        $oldCwd = Platform::getCwd();
        self::$composerHome = self::getUniqueTmpDirectory();
        self::$gitRepo = self::getUniqueTmpDirectory();

        if (!@chdir(self::$gitRepo)) {
            $this->skipped = 'Could not move into the temp git repo '.self::$gitRepo;

            return;
        }

        // init
        $process = new ProcessExecutor;
        $exec = static function ($command) use ($process): void {
            $cwd = Platform::getCwd();
            if ($process->execute($command, $output, $cwd) !== 0) {
                throw new \RuntimeException('Failed to execute '.$command.': '.$process->getErrorOutput());
            }
        };

        $exec('git init -q');
        $exec('git checkout -b master');
        $exec('git config user.email composertest@example.org');
        $exec('git config user.name ComposerTest');
        $exec('git config commit.gpgsign false');
        touch('foo');
        $exec('git add foo');
        $exec('git commit -m init');

        // non-composed tag & branch
        $exec('git tag 0.5.0');
        $exec('git branch oldbranch');

        // add composed tag & master branch
        $composer = ['name' => 'a/b'];
        file_put_contents('composer.json', json_encode($composer));
        $exec('git add composer.json');
        $exec('git commit -m addcomposer');
        $exec('git tag 0.6.0');

        // add feature-a branch
        $exec('git checkout -b feature/a-1.0-B');
        file_put_contents('foo', 'bar feature');
        $exec('git add foo');
        $exec('git commit -m change-a');

        // add foo#bar branch which should result in dev-foo+bar
        $exec('git branch foo#bar');

        // add version to composer.json
        $exec('git checkout master');
        $composer['version'] = '1.0.0';
        // must be ignored, only Composer repositories can provide it
        $composer['published-time'] = '2020-01-01T00:00:00+00:00';
        file_put_contents('composer.json', json_encode($composer));
        $exec('git add composer.json');
        $exec('git commit -m addversion');

        // create tag with wrong version in it
        $exec('git tag 0.9.0');
        // create tag with correct version in it
        $exec('git tag 1.0.0');

        // add feature-b branch
        $exec('git checkout -b feature-b');
        file_put_contents('foo', 'baz feature');
        $exec('git add foo');
        $exec('git commit -m change-b');

        // add 1.0 branch
        $exec('git checkout master');
        $exec('git branch 1.0');

        // add 1.0.x branch
        $exec('git branch 1.1.x');

        // update master to 2.0
        $composer['version'] = '2.0.0';
        file_put_contents('composer.json', json_encode($composer));
        $exec('git add composer.json');
        $exec('git commit -m bump-version');

        chdir($oldCwd);
    }

    public function setUp(): void
    {
        if (!self::$gitRepo) {
            $this->initialize();
        }
        if ($this->skipped) {
            $this->markTestSkipped($this->skipped);
        }
    }

    public static function tearDownAfterClass(): void
    {
        $fs = new Filesystem;
        $fs->removeDirectory(self::$composerHome);
        $fs->removeDirectory(self::$gitRepo);
    }

    public function testDisabledVcsIsNotDetected(): void
    {
        $config = new Config();
        $config->merge(['config' => ['home' => self::$composerHome, 'allow-vcs' => ['git' => false]]]);

        $repo = new VcsRepository(['url' => self::$gitRepo, 'type' => 'vcs'], new NullIO, $config, $this->getHttpDownloaderMock());

        self::assertNull($repo->getDriver());

        self::expectException(\InvalidArgumentException::class);
        self::expectExceptionMessage('The use of git is disabled by the allow-vcs config option');
        $repo->getPackages();
    }

    public function testDisabledVcsCanNotBeUsedExplicitly(): void
    {
        $config = new Config();
        $config->merge(['config' => ['home' => self::$composerHome, 'allow-vcs' => ['git' => false]]]);

        $repo = new VcsRepository(['url' => self::$gitRepo, 'type' => 'git'], new NullIO, $config, $this->getHttpDownloaderMock());

        self::expectException(\RuntimeException::class);
        self::expectExceptionMessage('The use of git is disabled by the allow-vcs config option');
        $repo->getDriver();
    }

    public function testLoadVersions(): void
    {
        $expected = [
            '0.6.0' => true,
            '1.0.0' => true,
            '1.0.x-dev' => true,
            '1.1.x-dev' => true,
            'dev-feature-b' => true,
            'dev-feature/a-1.0-B' => true,
            'dev-foo+bar' => true,
            'dev-master' => true,
            '9999999-dev' => true, // alias of dev-master
        ];

        foreach ($this->assertLoadedVersions([], $expected) as $package) {
            self::assertNull($package->getPublishedDate(), 'published-time from composer.json must not be trusted for '.$package->getPrettyVersion());
        }
    }

    /**
     * @dataProvider provideOnlyBranchesFilters
     * @param list<string> $onlyBranches
     * @param array<string, true> $expected
     */
    public function testLoadVersionsWithOnlyBranchesFilter(array $onlyBranches, array $expected): void
    {
        $this->assertLoadedVersions(['only-branches' => $onlyBranches], $expected);
    }

    public static function provideOnlyBranchesFilters(): array
    {
        return [
            'patterns' => [
                ['1.1.x', 'feature/*'],
                [
                    '0.6.0' => true,
                    '1.0.0' => true,
                    '1.1.x-dev' => true,
                    'dev-feature/a-1.0-B' => true,
                    'dev-master' => true,
                    '9999999-dev' => true, // alias of dev-master
                ],
            ],
            'empty list keeps only the default branch' => [
                [],
                [
                    '0.6.0' => true,
                    '1.0.0' => true,
                    'dev-master' => true,
                    '9999999-dev' => true, // alias of dev-master
                ],
            ],
        ];
    }

    /**
     * @dataProvider provideRootRequiredBranches
     * @param array{only-branches?: list<string>, exclude-branches?: list<string>} $filters
     * @param array<string, list<string>> $rootRequiredBranches
     * @param array<string, true> $expected
     */
    public function testRootRequiredBranchesBypassOnlyBranchesFilter(array $filters, array $rootRequiredBranches, array $expected): void
    {
        $this->assertLoadedVersions($filters, $expected, $rootRequiredBranches);
    }

    public static function provideRootRequiredBranches(): array
    {
        $defaultVersions = [
            '0.6.0' => true,
            '1.0.0' => true,
            'dev-master' => true,
            '9999999-dev' => true, // alias of dev-master
        ];

        return [
            'required branches are kept' => [
                ['only-branches' => []],
                ['a/b' => ['dev-feature-b', '1.0.9999999.9999999-dev']],
                $defaultVersions + ['dev-feature-b' => true, '1.0.x-dev' => true],
            ],
            'branches required for another package are not kept' => [
                ['only-branches' => []],
                ['other/package' => ['dev-feature-b']],
                $defaultVersions,
            ],
            'branches with # in their name match their + version' => [
                ['only-branches' => []],
                ['a/b' => ['dev-foo+bar']],
                $defaultVersions + ['dev-foo+bar' => true],
            ],
            'exclude-branches still applies' => [
                ['only-branches' => [], 'exclude-branches' => ['feature-*']],
                ['a/b' => ['dev-feature-b', '1.0.9999999.9999999-dev']],
                $defaultVersions + ['1.0.x-dev' => true],
            ],
        ];
    }

    /**
     * @dataProvider provideExcludeBranchesFilters
     * @param array{only-branches?: list<string>, exclude-branches?: list<string>} $filters
     * @param array<string, true> $expected
     */
    public function testLoadVersionsWithExcludeBranchesFilter(array $filters, array $expected): void
    {
        $this->assertLoadedVersions($filters, $expected);
    }

    public static function provideExcludeBranchesFilters(): array
    {
        return [
            'patterns' => [
                ['exclude-branches' => ['1.*', 'feature/*']],
                [
                    '0.6.0' => true,
                    '1.0.0' => true,
                    'dev-feature-b' => true,
                    'dev-foo+bar' => true,
                    'dev-master' => true,
                    '9999999-dev' => true, // alias of dev-master
                ],
            ],
            'empty list loads all branches' => [
                ['exclude-branches' => []],
                [
                    '0.6.0' => true,
                    '1.0.0' => true,
                    '1.0.x-dev' => true,
                    '1.1.x-dev' => true,
                    'dev-feature-b' => true,
                    'dev-feature/a-1.0-B' => true,
                    'dev-foo+bar' => true,
                    'dev-master' => true,
                    '9999999-dev' => true, // alias of dev-master
                ],
            ],
            'default branch is always kept' => [
                ['exclude-branches' => ['*']],
                [
                    '0.6.0' => true,
                    '1.0.0' => true,
                    'dev-master' => true,
                    '9999999-dev' => true, // alias of dev-master
                ],
            ],
            'combined with only-branches' => [
                ['only-branches' => ['1.*', 'feature*'], 'exclude-branches' => ['1.1.x', 'feature-*']],
                [
                    '0.6.0' => true,
                    '1.0.0' => true,
                    '1.0.x-dev' => true,
                    'dev-feature/a-1.0-B' => true,
                    'dev-master' => true,
                    '9999999-dev' => true, // alias of dev-master
                ],
            ],
        ];
    }

    /**
     * @dataProvider provideSvnBranchFilters
     * @param array{only-branches?: list<string>, exclude-branches?: list<string>} $filters
     */
    public function testBranchFiltersKeepSvnTrunk(array $filters): void
    {
        $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
        $repo = new VcsRepository(
            ['url' => 'svn://example.org/repo', 'type' => 'svn'] + $filters,
            new NullIO,
            new Config(),
            $httpDownloader,
            null,
            null,
            ['svn' => FakeSvnDriver::class]
        );

        $versions = array_map(static function ($package): string {
            return $package->getPrettyVersion();
        }, $repo->getPackages());
        sort($versions);

        self::assertSame(['1.0.x-dev', 'dev-trunk'], $versions);
    }

    public static function provideSvnBranchFilters(): array
    {
        return [
            'only-branches' => [['only-branches' => ['1.*']]],
            'exclude-branches' => [['exclude-branches' => ['trunk', '2.*']]],
        ];
    }

    /**
     * @dataProvider provideInvalidBranchFilters
     * @param array{only-branches?: mixed, exclude-branches?: mixed} $filters
     */
    public function testInvalidBranchFilterThrows(string $key, array $filters): void
    {
        self::expectException('InvalidArgumentException');
        self::expectExceptionMessage('"'.$key.'" key for repository '.self::$gitRepo.' should be an array of strings');

        $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
        new VcsRepository(['url' => self::$gitRepo, 'type' => 'vcs'] + $filters, new NullIO, new Config(), $httpDownloader);
    }

    public static function provideInvalidBranchFilters(): array
    {
        $cases = [];
        foreach (['only-branches', 'exclude-branches'] as $key) {
            $cases[$key.' string'] = [$key, [$key => '7.4']];
            $cases[$key.' non-string item'] = [$key, [$key => ['7.4', ['8.*']]]];
        }

        return $cases;
    }

    /**
     * @param array{only-branches?: list<string>, exclude-branches?: list<string>} $repoConfig
     * @param array<string, true> $expected
     * @param array<string, list<string>> $rootRequiredBranches
     * @return array<\Composer\Package\PackageInterface>
     */
    private function assertLoadedVersions(array $repoConfig, array $expected, array $rootRequiredBranches = []): array
    {
        $config = new Config();
        $config->merge([
            'config' => [
                'home' => self::$composerHome,
            ],
        ]);
        $httpDownloader = $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock();
        $repo = new VcsRepository(['url' => self::$gitRepo, 'type' => 'vcs'] + $repoConfig, new NullIO, $config, $httpDownloader);
        $repo->setRootRequiredBranches($rootRequiredBranches);
        $packages = $repo->getPackages();
        $dumper = new ArrayDumper();

        foreach ($packages as $package) {
            if (isset($expected[$package->getPrettyVersion()])) {
                unset($expected[$package->getPrettyVersion()]);
            } else {
                $this->fail('Unexpected version '.$package->getPrettyVersion().' in '.json_encode($dumper->dump($package)));
            }
        }

        self::assertEmpty($expected, 'Missing versions: '.implode(', ', array_keys($expected)));

        return $packages;
    }
}

/**
 * Mimics the branch layout of SvnDriver without running svn
 */
class FakeSvnDriver extends SvnDriver
{
    public function initialize(): void
    {
        $this->baseUrl = $this->url;
        $this->rootIdentifier = '/trunk/@3';
        $this->branches = ['trunk' => '/trunk/@3', '1.0' => '/branches/1.0/@2', '2.0' => '/branches/2.0/@1'];
        $this->tags = [];
    }

    public function getComposerInformation(string $identifier): ?array
    {
        return ['name' => 'foo/bar'];
    }
}
