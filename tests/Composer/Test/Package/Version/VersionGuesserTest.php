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

namespace Composer\Test\Package\Version;

use Composer\Config;
use Composer\Package\Version\VersionGuesser;
use Composer\Semver\VersionParser;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Git as GitUtil;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;

final class VersionGuesserTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open() is not available');
        }

        $reflProp = new \ReflectionProperty(GitUtil::class, 'version');
        (\PHP_VERSION_ID < 80100) and $reflProp->setAccessible(true);
        $reflProp->setValue(null, false);
    }

    public function tearDown(): void
    {
        parent::tearDown();

        $reflProp = new \ReflectionProperty(GitUtil::class, 'version');
        (\PHP_VERSION_ID < 80100) and $reflProp->setAccessible(true);
        $reflProp->setValue(null, false);
    }

    public function testHgGuessVersionReturnsData(): void
    {
        $branch = 'default';
        $dir = self::getUniqueTmpDirectory();
        mkdir($dir.'/.hg');

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.33.0'],
            ['cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'], 'return' => 128],
            ['cmd' => ['git', 'describe', '--exact-match', '--tags'], 'return' => 128],
            ['cmd' => ['git', 'rev-list', '--no-commit-header', '--format=%H', '-n1', 'HEAD', '--no-show-signature'], 'return' => 128],
            ['cmd' => ['hg', 'branches'], 'return' => 0, 'callback' => static function (): void {
                self::assertSame('1', Platform::getEnv('HGRCSKIPREPO'));
            }],
            ['cmd' => ['hg', 'bookmarks'], 'return' => 0],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        try {
            $versionArray = $guesser->guessVersion([], $dir);
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }

        self::assertFalse(Platform::getEnv('HGRCSKIPREPO'));
        self::assertIsArray($versionArray);
        self::assertEquals("dev-".$branch, $versionArray['version']);
        self::assertEquals("dev-".$branch, $versionArray['pretty_version']);
        self::assertEmpty($versionArray['commit']);
    }

    public function testHgGuessVersionReadsNamedBranchFromParentDirectory(): void
    {
        $dir = self::getUniqueTmpDirectory();
        mkdir($dir.'/.hg');
        mkdir($dir.'/sub');
        file_put_contents($dir.'/.hg/branch', "1.5\n");

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.33.0'],
            ['cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'], 'return' => 128],
            ['cmd' => ['git', 'describe', '--exact-match', '--tags'], 'return' => 128],
            ['cmd' => ['git', 'rev-list', '--no-commit-header', '--format=%H', '-n1', 'HEAD', '--no-show-signature'], 'return' => 128],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        try {
            $versionArray = $guesser->guessVersion([], $dir.'/sub');
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }

        self::assertIsArray($versionArray);
        self::assertArrayHasKey('version', $versionArray);
        self::assertSame('1.5.9999999.9999999-dev', $versionArray['version']);
        self::assertArrayHasKey('pretty_version', $versionArray);
        self::assertSame('1.5.x-dev', $versionArray['pretty_version']);
    }

    public function testGuessVersionReturnsData(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* refs/heads/master $commitHash\n  (no branch) $anotherCommitHash\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionArray);
        self::assertEquals("dev-master", $versionArray['version']);
        self::assertEquals("dev-master", $versionArray['pretty_version']);
        self::assertArrayNotHasKey('feature_version', $versionArray);
        self::assertArrayNotHasKey('feature_pretty_version', $versionArray);
        self::assertEquals($commitHash, $versionArray['commit']);
    }

    public function testGuessVersionDoesNotSeeCustomDefaultBranchAsNonFeatureBranch(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                // Assumption here is that arbitrary would be the default branch
                'stdout' => "  refs/heads/arbitrary $commitHash\n* refs/heads/current $anotherCommitHash\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(['version' => 'self.version'], 'dummy/path');

        self::assertIsArray($versionArray);
        self::assertEquals("dev-current", $versionArray['version']);
        self::assertEquals($anotherCommitHash, $versionArray['commit']);
    }

    public function testGuessVersionReadsAndRespectsNonFeatureBranchesConfigurationForArbitraryNaming(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "  refs/heads/arbitrary $commitHash\n* refs/heads/feature $anotherCommitHash\n",
            ],
            [
                'cmd' => ['git', 'rev-list', '--count', 'arbitrary..feature'],
                'stdout' => "1\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(['version' => 'self.version', 'non-feature-branches' => ['arbitrary']], 'dummy/path');

        self::assertIsArray($versionArray);
        self::assertEquals("dev-arbitrary", $versionArray['version']);
        self::assertEquals($anotherCommitHash, $versionArray['commit']);
        self::assertArrayHasKey('feature_version', $versionArray);
        self::assertEquals("dev-feature", $versionArray['feature_version']);
        self::assertEquals("dev-feature", $versionArray['feature_pretty_version']);
    }

    public function testGuessVersionIgnoresBranchesStartingWithDash(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "  refs/heads/--foo $commitHash\n  refs/heads/arbitrary $commitHash\n* refs/heads/feature $anotherCommitHash\n",
            ],
        ]);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(['version' => 'self.version', 'non-feature-branches' => ['arbitrary', '--foo']], 'dummy/path');

        // all candidates are equally distant here, so --foo would win as the last one if it was compared
        self::assertIsArray($versionArray);
        self::assertEquals("dev-arbitrary", $versionArray['version']);
    }

    public function testGuessVersionReadsAndRespectsNonFeatureBranchesConfigurationForArbitraryNamingRegex(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "  refs/heads/latest-testing $commitHash\n* refs/heads/feature $anotherCommitHash\n",
            ],
            [
                'cmd' => ['git', 'rev-list', '--count', 'latest-testing..feature'],
                'stdout' => "1\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(['version' => 'self.version', 'non-feature-branches' => ['latest-.*']], 'dummy/path');

        self::assertIsArray($versionArray);
        self::assertEquals("dev-latest-testing", $versionArray['version']);
        self::assertEquals($anotherCommitHash, $versionArray['commit']);
        self::assertArrayHasKey('feature_version', $versionArray);
        self::assertEquals("dev-feature", $versionArray['feature_version']);
        self::assertEquals("dev-feature", $versionArray['feature_pretty_version']);
    }

    public function testGuessVersionReadsAndRespectsNonFeatureBranchesConfigurationForArbitraryNamingWhenOnNonFeatureBranch(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* refs/heads/latest-testing $commitHash\n  refs/heads/current $anotherCommitHash\n  refs/heads/master $anotherCommitHash\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(['version' => 'self.version', 'non-feature-branches' => ['latest-.*']], 'dummy/path');

        self::assertIsArray($versionArray);
        self::assertEquals("dev-latest-testing", $versionArray['version']);
        self::assertEquals($commitHash, $versionArray['commit']);
        self::assertArrayNotHasKey('feature_version', $versionArray);
        self::assertArrayNotHasKey('feature_pretty_version', $versionArray);
    }

    public function testDetachedHeadBecomesDevHash(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* (no branch) $commitHash\n",
            ],
            ['git', 'describe', '--exact-match', '--tags'],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals("dev-$commitHash", $versionData['version']);
    }

    public function testDetachedFetchHeadBecomesDevHashGit2(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* (HEAD detached at FETCH_HEAD) $commitHash\n",
            ],
            ['git', 'describe', '--exact-match', '--tags'],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals("dev-$commitHash", $versionData['version']);
    }

    public function testDetachedCommitHeadBecomesDevHashGit2(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* (HEAD detached at 03a15d220) $commitHash\n",
            ],
            ['git', 'describe', '--exact-match', '--tags'],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals("dev-$commitHash", $versionData['version']);
    }

    public function testTagBecomesVersion(): void
    {
        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* (HEAD detached at v2.0.5-alpha2) 433b98d4218c181bae01865901aac045585e8a1a\n",
            ],
            [
                'cmd' => ['git', 'describe', '--exact-match', '--tags'],
                'stdout' => "v2.0.5-alpha2",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals("2.0.5.0-alpha2", $versionData['version']);
    }

    public function testTagBecomesPrettyVersion(): void
    {
        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* (HEAD detached at 1.0.0) c006f0c12bbbf197b5c071ffb1c0e9812bb14a4d\n",
            ],
            [
                'cmd' => ['git', 'describe', '--exact-match', '--tags'],
                'stdout' => '1.0.0',
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals('1.0.0.0', $versionData['version']);
        self::assertEquals('1.0.0', $versionData['pretty_version']);
    }

    public function testInvalidTagBecomesVersion(): void
    {
        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* refs/heads/foo 03a15d220da53c52eddd5f32ffca64a7b3801bea\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals("dev-foo", $versionData['version']);
    }

    public function testNumericBranchesShowNicely(): void
    {
        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* refs/heads/1.5 03a15d220da53c52eddd5f32ffca64a7b3801bea\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion([], 'dummy/path');

        self::assertIsArray($versionData);
        self::assertEquals("1.5.x-dev", $versionData['pretty_version']);
        self::assertEquals("1.5.9999999.9999999-dev", $versionData['version']);
    }

    public function testRemoteBranchesAreSelected(): void
    {
        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* refs/heads/feature-branch 03a15d220da53c52eddd5f32ffca64a7b3801bea\n".
                        "  refs/remotes/origin/HEAD 03a15d220da53c52eddd5f32ffca64a7b3801bea\n".
                        "  refs/remotes/origin/1.5 03a15d220da53c52eddd5f32ffca64a7b3801bea\n",
            ],
            [
                'cmd' => ['git', 'rev-list', '--count', 'remotes/origin/1.5..feature-branch'],
                'stdout' => "0\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(['version' => 'self.version'], 'dummy/path');
        self::assertIsArray($versionData);
        self::assertEquals("1.5.x-dev", $versionData['pretty_version']);
        self::assertEquals("1.5.9999999.9999999-dev", $versionData['version']);
    }

    public function testGuessVersionFallsBackToVerboseBranchFormatOnOldGit(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.10.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '-v'],
                'stdout' => "* feature-branch $commitHash Commit message\n".
                        "  remotes/origin/1.5 $commitHash Commit message\n",
            ],
            [
                'cmd' => ['git', 'rev-list', '--count', 'remotes/origin/1.5..feature-branch'],
                'stdout' => "2\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(['version' => 'self.version'], 'dummy/path');
        self::assertIsArray($versionData);
        self::assertEquals('1.5.x-dev', $versionData['pretty_version']);
        self::assertEquals('1.5.9999999.9999999-dev', $versionData['version']);
        self::assertEquals($commitHash, $versionData['commit']);
    }

    public function testFeatureBranchPicksShortestCommitCount(): void
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = $this->getProcessExecutorMock();
        $process->expects([
            ['cmd' => ['git', '--version'], 'return' => 0, 'stdout' => 'git version 2.52.0'],
            [
                'cmd' => ['git', 'branch', '-a', '--no-color', '--no-abbrev', '--format=%(HEAD) %(refname) %(objectname)'],
                'stdout' => "* refs/heads/feat/my-branch $commitHash\n".
                        "  refs/heads/main $commitHash\n".
                        "  refs/heads/2.0 $commitHash\n",
            ],
            [
                'cmd' => ['git', 'rev-list', '--count', 'main..feat/my-branch'],
                'stdout' => "12\n",
            ],
            [
                'cmd' => ['git', 'rev-list', '--count', '2.0..feat/my-branch'],
                'stdout' => "3\n",
            ],
        ], true);

        $config = new Config;
        $config->merge(['repositories' => ['packagist' => false]]);
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(['version' => 'self.version'], 'dummy/path');
        self::assertIsArray($versionData);
        self::assertEquals('2.0.x-dev', $versionData['pretty_version']);
        self::assertEquals('2.0.9999999.9999999-dev', $versionData['version']);
        self::assertArrayHasKey('feature_version', $versionData);
        self::assertEquals('dev-feat/my-branch', $versionData['feature_version']);
    }

    public function testGuessVersionDoesNotFetchFromPromisorRemote(): void
    {
        $process = new ProcessExecutor();
        $gitVersion = GitUtil::getVersion($process);
        if ($gitVersion === null || version_compare($gitVersion, '2.45.0', '<')) {
            self::markTestSkipped('git 2.45+ is required');
        }

        $lazyFetch = Platform::getEnv('GIT_NO_LAZY_FETCH');
        Platform::clearEnv('GIT_NO_LAZY_FETCH');

        $dir = self::getUniqueTmpDirectory();
        try {
            $base = strtr($dir, '\\', '/');
            $marker = $base.'/marker';
            mkdir($dir.'/repo/.git/objects', 0777, true);
            mkdir($dir.'/repo/.git/refs/heads', 0777, true);
            file_put_contents($dir.'/repo/.git/HEAD', "ref: refs/heads/main\n");
            // branch pointing to an object that is missing locally
            file_put_contents($dir.'/repo/.git/refs/heads/main', str_repeat('1', 40)."\n");
            file_put_contents(
                $dir.'/repo/.git/config',
                "[core]\n\trepositoryformatversion = 1\n".
                "[extensions]\n\tpartialClone = origin\n".
                "[remote \"origin\"]\n\turl = ".$base."/missing\n\tpromisor = true\n\tuploadpack = touch ".$marker."\n"
            );

            $config = new Config;
            $config->merge(['repositories' => ['packagist' => false]]);
            $guesser = new VersionGuesser($config, $process, new VersionParser());
            $guesser->guessVersion([], $dir.'/repo');

            self::assertFileDoesNotExist($marker);
            self::assertFalse(Platform::getEnv('GIT_NO_LAZY_FETCH'));
        } finally {
            GitUtil::restoreLazyFetch($lazyFetch);
            (new Filesystem())->removeDirectory($dir);
        }
    }

    /**
     * @dataProvider rootEnvVersionsProvider
     */
    public function testGetRootVersionFromEnv(string $env, string $expectedVersion): void
    {
        Platform::putEnv('COMPOSER_ROOT_VERSION', $env);
        $guesser = new VersionGuesser(new Config, $this->getProcessExecutorMock(), new VersionParser());
        self::assertSame($expectedVersion, $guesser->getRootVersionFromEnv());
        Platform::clearEnv('COMPOSER_ROOT_VERSION');
    }

    /**
     * @return array<array{string, string}>
     */
    public function rootEnvVersionsProvider(): array
    {
        return [
            ['1.0-dev', '1.0.x-dev'],
            ['1.0.x-dev', '1.0.x-dev'],
            ['1-dev', '1.x-dev'],
            ['1.x-dev', '1.x-dev'],
            ['1.0.0', '1.0.0'],
        ];
    }
}
