<?php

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
use Composer\Test\Mock\ProcessExecutorMock;

class VersionGuesserTest extends TestCase
{
    public function setUp()
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open() is not available');
        }
    }

    public function testHgGuessVersionReturnsData()
    {
        $branch = 'default';
        $dir = self::getUniqueTmpDirectory();
        mkdir($dir.'/.hg');

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array('cmd' => 'git branch -a --no-color --no-abbrev -v', 'return' => 128),
            array('cmd' => 'git describe --exact-match --tags', 'return' => 128),
            array('cmd' => 'git log --pretty="%H" -n1 HEAD'.GitUtil::getNoShowSignatureFlag($process), 'return' => 128),
            array('cmd' => 'hg branches', 'return' => 0),
            array('cmd' => 'hg bookmarks', 'return' => 0),
        ), true);

        GitUtil::getVersion(new ProcessExecutor);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array(), $dir);
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        $this->assertFalse(Platform::getEnv('HGRCSKIPREPO'));
        $this->assertEquals("dev-".$branch, $versionArray['version']);
        $this->assertEquals("dev-".$branch, $versionArray['pretty_version']);
        $this->assertEmpty($versionArray['commit']);

        $process->assertComplete($this);
    }

    public function testHgGuessVersionReadsNamedBranchFromParentDirectory()
    {
        $dir = self::getUniqueTmpDirectory();
        mkdir($dir.'/.hg');
        mkdir($dir.'/sub');
        file_put_contents($dir.'/.hg/branch', "1.5\n");

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array('cmd' => 'git branch -a --no-color --no-abbrev -v', 'return' => 128),
            array('cmd' => 'git describe --exact-match --tags', 'return' => 128),
            array('cmd' => 'git log --pretty="%H" -n1 HEAD'.GitUtil::getNoShowSignatureFlag($process), 'return' => 128),
        ), true);

        GitUtil::getVersion(new ProcessExecutor);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array(), $dir.'/sub');
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        $this->assertSame(array('version' => '1.5.9999999.9999999-dev', 'commit' => null, 'pretty_version' => '1.5.x-dev'), $versionArray);

        $process->assertComplete($this);
    }

    public function testGuessVersionReturnsData()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* master $commitHash Commit message\n(no branch) $anotherCommitHash Commit message\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("dev-master", $versionArray['version']);
        $this->assertEquals("dev-master", $versionArray['pretty_version']);
        $this->assertArrayNotHasKey('feature_version', $versionArray);
        $this->assertArrayNotHasKey('feature_pretty_version', $versionArray);
        $this->assertEquals($commitHash, $versionArray['commit']);

        $process->assertComplete($this);
    }

    public function testGuessVersionDoesNotSeeCustomDefaultBranchAsNonFeatureBranch()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                // Assumption here is that arbitrary would be the default branch
                'stdout' => "  arbitrary $commitHash Commit message\n* current $anotherCommitHash Another message\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array('version' => 'self.version'), 'dummy/path');

        $this->assertEquals("dev-current", $versionArray['version']);
        $this->assertEquals($anotherCommitHash, $versionArray['commit']);

        $process->assertComplete($this);
    }

    public function testGuessVersionReadsAndRespectsNonFeatureBranchesConfigurationForArbitraryNaming()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "  arbitrary $commitHash Commit message\n* feature $anotherCommitHash Another message\n",
            ),
            array(
                'cmd' => 'git rev-list arbitrary..feature',
                'stdout' => "$anotherCommitHash\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array('version' => 'self.version', 'non-feature-branches' => array('arbitrary')), 'dummy/path');

        $this->assertEquals("dev-arbitrary", $versionArray['version']);
        $this->assertEquals($anotherCommitHash, $versionArray['commit']);
        $this->assertEquals("dev-feature", $versionArray['feature_version']);
        $this->assertEquals("dev-feature", $versionArray['feature_pretty_version']);

        $process->assertComplete($this);
    }

    public function testGuessVersionIgnoresBranchesStartingWithDash()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "  --foo $commitHash Commit message\n  arbitrary $commitHash Commit message\n* feature $anotherCommitHash Another message\n",
            ),
            array(
                'cmd' => 'git rev-list arbitrary..feature',
                'stdout' => "$anotherCommitHash\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array('version' => 'self.version', 'non-feature-branches' => array('arbitrary', '--foo')), 'dummy/path');

        $this->assertSame('dev-arbitrary', $versionArray !== null ? $versionArray['version'] : null);

        $process->assertComplete($this);
    }

    public function testGuessVersionReadsAndRespectsNonFeatureBranchesConfigurationForArbitraryNamingRegex()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "  latest-testing $commitHash Commit message\n* feature $anotherCommitHash Another message\n",
            ),
            array(
                'cmd' => 'git rev-list latest-testing..feature',
                'stdout' => "$anotherCommitHash\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array('version' => 'self.version', 'non-feature-branches' => array('latest-.*')), 'dummy/path');

        $this->assertEquals("dev-latest-testing", $versionArray['version']);
        $this->assertEquals($anotherCommitHash, $versionArray['commit']);
        $this->assertEquals("dev-feature", $versionArray['feature_version']);
        $this->assertEquals("dev-feature", $versionArray['feature_pretty_version']);

        $process->assertComplete($this);
    }

    public function testGuessVersionReadsAndRespectsNonFeatureBranchesConfigurationForArbitraryNamingWhenOnNonFeatureBranch()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';
        $anotherCommitHash = '13a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* latest-testing $commitHash Commit message\n  current $anotherCommitHash Another message\n  master $anotherCommitHash Another message\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionArray = $guesser->guessVersion(array('version' => 'self.version', 'non-feature-branches' => array('latest-.*')), 'dummy/path');

        $this->assertEquals("dev-latest-testing", $versionArray['version']);
        $this->assertEquals($commitHash, $versionArray['commit']);
        $this->assertArrayNotHasKey('feature_version', $versionArray);
        $this->assertArrayNotHasKey('feature_pretty_version', $versionArray);

        $process->assertComplete($this);
    }

    public function testDetachedHeadBecomesDevHash()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* (no branch) $commitHash Commit message\n",
            ),
            'git describe --exact-match --tags',
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("dev-$commitHash", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testDetachedFetchHeadBecomesDevHashGit2()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* (HEAD detached at FETCH_HEAD) $commitHash Commit message\n",
            ),
            'git describe --exact-match --tags',
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("dev-$commitHash", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testDetachedCommitHeadBecomesDevHashGit2()
    {
        $commitHash = '03a15d220da53c52eddd5f32ffca64a7b3801bea';

        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* (HEAD detached at 03a15d220) $commitHash Commit message\n",
            ),
            'git describe --exact-match --tags',
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("dev-$commitHash", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testTagBecomesVersion()
    {
        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* (HEAD detached at v2.0.5-alpha2) 433b98d4218c181bae01865901aac045585e8a1a Commit message\n",
            ),
            array(
                'cmd' => 'git describe --exact-match --tags',
                'stdout' => "v2.0.5-alpha2",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("2.0.5.0-alpha2", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testTagBecomesPrettyVersion()
    {
        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* (HEAD detached at 1.0.0) c006f0c12bbbf197b5c071ffb1c0e9812bb14a4d Commit message\n",
            ),
            array(
                'cmd' => 'git describe --exact-match --tags',
                'stdout' => '1.0.0',
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals('1.0.0.0', $versionData['version']);
        $this->assertEquals('1.0.0', $versionData['pretty_version']);

        $process->assertComplete($this);
    }

    public function testInvalidTagBecomesVersion()
    {
        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* foo 03a15d220da53c52eddd5f32ffca64a7b3801bea Commit message\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("dev-foo", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testNumericBranchesShowNicely()
    {
        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* 1.5 03a15d220da53c52eddd5f32ffca64a7b3801bea Commit message\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array(), 'dummy/path');

        $this->assertEquals("1.5.x-dev", $versionData['pretty_version']);
        $this->assertEquals("1.5.9999999.9999999-dev", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testBranchesCheckedOutInOtherWorktreesAreCandidates()
    {
        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* feature-branch 03a15d220da53c52eddd5f32ffca64a7b3801bea Commit message\n".
                        "+ 1.5 03a15d220da53c52eddd5f32ffca64a7b3801bea Commit message\n",
            ),
            array(
                'cmd' => 'git rev-list 1.5..feature-branch',
                'stdout' => "\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array('version' => 'self.version'), 'dummy/path');
        $this->assertNotNull($versionData);
        $this->assertEquals("1.5.x-dev", $versionData['pretty_version']);
        $this->assertEquals("1.5.9999999.9999999-dev", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testRemoteBranchesAreSelected()
    {
        $process = new ProcessExecutorMock;
        $process->expects(array(
            array(
                'cmd' => 'git branch -a --no-color --no-abbrev -v',
                'stdout' => "* feature-branch 03a15d220da53c52eddd5f32ffca64a7b3801bea Commit message\n".
                        "remotes/origin/1.5 03a15d220da53c52eddd5f32ffca64a7b3801bea Commit message\n",
            ),
            array(
                'cmd' => 'git rev-list remotes/origin/1.5..feature-branch',
                'stdout' => "\n",
            ),
        ), true);

        $config = new Config;
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $versionData = $guesser->guessVersion(array('version' => 'self.version'), 'dummy/path');
        $this->assertEquals("1.5.x-dev", $versionData['pretty_version']);
        $this->assertEquals("1.5.9999999.9999999-dev", $versionData['version']);

        $process->assertComplete($this);
    }

    public function testGuessVersionDoesNotFetchFromPromisorRemote()
    {
        $process = new ProcessExecutor();
        // drop the version cached by tests using a mocked process
        $reflProp = new \ReflectionProperty('Composer\Util\Git', 'version');
        $reflProp->setAccessible(true);
        $cachedVersion = $reflProp->getValue();
        $reflProp->setValue(null, false);
        $gitVersion = GitUtil::getVersion($process);
        $reflProp->setValue(null, $cachedVersion);
        if ($gitVersion === null || version_compare($gitVersion, '2.45.0', '<')) {
            $this->markTestSkipped('git 2.45+ is required');
        }

        $lazyFetch = Platform::getEnv('GIT_NO_LAZY_FETCH');
        Platform::clearEnv('GIT_NO_LAZY_FETCH');

        $dir = self::getUniqueTmpDirectory();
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
        $config->merge(array('repositories' => array('packagist' => false)));
        $guesser = new VersionGuesser($config, $process, new VersionParser());
        $guesser->guessVersion(array(), $dir.'/repo');

        $markerExists = file_exists($marker);
        $envAfter = Platform::getEnv('GIT_NO_LAZY_FETCH');
        GitUtil::restoreLazyFetch($lazyFetch);
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        $this->assertFalse($markerExists);
        $this->assertFalse($envAfter);
    }
}
