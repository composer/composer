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

namespace Composer\Test\Util;

use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Pcre\Preg;
use Composer\Util\Filesystem;
use Composer\Util\Git;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;
use Composer\Test\Mock\ProcessExecutorMock;
use Composer\Test\TestCase;

class GitTest extends TestCase
{
    /** @var Git */
    private $git;
    /** @var IOInterface&\PHPUnit\Framework\MockObject\MockObject */
    private $io;
    /** @var Config&\PHPUnit\Framework\MockObject\MockObject */
    private $config;
    /** @var ProcessExecutorMock */
    private $process;
    /** @var Filesystem&\PHPUnit\Framework\MockObject\MockObject */
    private $fs;

    protected function setUp()
    {
        $this->io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
        $this->config = $this->getMockBuilder('Composer\Config')->disableOriginalConstructor()->getMock();
        $this->process = new ProcessExecutorMock;
        $this->fs = $this->getMockBuilder('Composer\Util\Filesystem')->disableOriginalConstructor()->getMock();
        $this->git = new Git($this->io, $this->config, $this->process, $this->fs);
    }

    /**
     * @dataProvider publicGithubNoCredentialsProvider
     *
     * @param string $protocol
     * @param string $expectedUrl
     */
    public function testRunCommandPublicGitHubRepositoryNotInitialClone($protocol, $expectedUrl)
    {
        $that = $this;
        $commandCallable = function ($url) use ($that, $expectedUrl) {
            $that->assertSame($expectedUrl, $url);

            return 'git command';
        };

        $this->mockConfig($protocol);

        $this->process->expects(array('git command'), true);

        $this->git->runCommand($commandCallable, 'https://github.com/acme/repo', null, true);

        $this->process->assertComplete($this);
    }

    public function publicGithubNoCredentialsProvider()
    {
        return array(
            array('ssh', 'git@github.com:acme/repo'),
            array('https', 'https://github.com/acme/repo'),
        );
    }

    public function testRunCommandPrivateGitHubRepositoryNotInitialCloneNotInteractiveWithoutAuthentication()
    {
        $this->setExpectedException('RuntimeException');

        $that = $this;
        $commandCallable = function ($url) use ($that) {
            $that->assertSame('https://github.com/acme/repo', $url);

            return 'git command';
        };

        $this->mockConfig('https');

        $this->process->expects(array(
            array('cmd' => 'git command', 'return' => 1),
            array('cmd' => 'git --version', 'return' => 0),
        ), true);

        $this->git->runCommand($commandCallable, 'https://github.com/acme/repo', null, true);

        $this->process->assertComplete($this);
    }

    /**
     * @dataProvider privateGithubWithCredentialsProvider
     *
     * @param string $gitUrl
     * @param string $protocol
     * @param string $gitHubToken
     * @param string $expectedUrl
     * @param int    $expectedFailuresBeforeSuccess
     */
    public function testRunCommandPrivateGitHubRepositoryNotInitialCloneNotInteractiveWithAuthentication($gitUrl, $protocol, $gitHubToken, $expectedUrl, $expectedFailuresBeforeSuccess)
    {
        $commandCallable = function ($url) use ($expectedUrl) {
            if ($url !== $expectedUrl) {
                return 'git command failing';
            }

            return 'git command ok';
        };

        $this->mockConfig($protocol);

        $expectedCalls = array_fill(0, $expectedFailuresBeforeSuccess, array('cmd' => 'git command failing', 'return' => 1));
        $expectedCalls[] = array('cmd' => 'git command ok', 'return' => 0);

        $this->process->expects($expectedCalls, true);

        $this->io
            ->method('isInteractive')
            ->willReturn(false);

        $this->io
            ->expects($this->atLeastOnce())
            ->method('hasAuthentication')
            ->with($this->equalTo('github.com'))
            ->willReturn(true);

        $this->io
            ->expects($this->atLeastOnce())
            ->method('getAuthentication')
            ->with($this->equalTo('github.com'))
            ->willReturn(array('username' => 'token', 'password' => $gitHubToken));

        $this->git->runCommand($commandCallable, $gitUrl, null, true);

        $this->process->assertComplete($this);
    }

    public function privateGithubWithCredentialsProvider()
    {
        return array(
            array('git@github.com:acme/repo.git', 'ssh', 'MY_GITHUB_TOKEN', 'https://token:MY_GITHUB_TOKEN@github.com/acme/repo.git', 1),
            array('https://github.com/acme/repo', 'https', 'MY_GITHUB_TOKEN', 'https://token:MY_GITHUB_TOKEN@github.com/acme/repo.git', 2),
        );
    }

    public function testSyncMirrorSanitizesUrlAfterInitialClone()
    {
        $dir = sys_get_temp_dir().'/composer-test-nonexistent-'.uniqid();

        $this->mockConfig('https');

        $this->process->expects(array(
            'git clone --mirror -- '.ProcessExecutor::escape('https://user:secret@example.com/repo.git').' '.ProcessExecutor::escape($dir),
            'git remote set-url origin -- '.ProcessExecutor::escape('https://example.com/repo.git'),
        ), true);

        $this->assertTrue($this->git->syncMirror('https://user:secret@example.com/repo.git', $dir));

        $this->process->assertComplete($this);
    }

    /**
     * @dataProvider syncMirrorUpdateProvider
     *
     * @param int  $updateReturn
     * @param int  $sanitizeReturn
     * @param bool $expected
     */
    public function testSyncMirrorSanitizesUrlAfterUpdate($updateReturn, $sanitizeReturn, $expected)
    {
        $this->mockConfig('https');

        $calls = array(
            array('cmd' => 'git rev-parse --git-dir', 'stdout' => ".\n"),
            'git remote -v',
            array('cmd' => 'git remote set-url origin -- '.ProcessExecutor::escape('https://user:secret@example.com/repo.git').' && git remote update --prune origin && git gc --auto', 'return' => $updateReturn),
        );
        if (0 !== $updateReturn) {
            $calls[] = 'git --version';
        }
        $calls[] = array('cmd' => 'git remote set-url origin -- '.ProcessExecutor::escape('https://example.com/repo.git'), 'return' => $sanitizeReturn);
        $this->process->expects($calls, true);

        $this->assertSame($expected, $this->git->syncMirror('https://user:secret@example.com/repo.git', sys_get_temp_dir()));

        $this->process->assertComplete($this);
    }

    public function syncMirrorUpdateProvider()
    {
        return array(
            'successful update' => array(0, 0, true),
            'failed update' => array(1, 0, false),
            'failed sanitization' => array(0, 1, false),
        );
    }

    public function testCleanEnvDisablesRepositoryFsmonitor()
    {
        $process = new ProcessExecutor();
        if (0 !== $process->execute('git --version', $output) || !Preg::isMatch('/^git version (\d+(?:\.\d+)+)/m', $output, $match) || version_compare($match[1], '2.31.0', '<')) {
            $this->markTestSkipped('git 2.31+ is required');
        }

        $envBackup = array();
        foreach (array('GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0', 'GIT_ASKPASS', 'LANGUAGE', 'GIT_DIR', 'GIT_WORK_TREE') as $var) {
            $envBackup[$var] = Platform::getEnv($var);
        }
        Platform::clearEnv('GIT_CONFIG_COUNT');

        $dir = self::getUniqueTmpDirectory();
        $marker = strtr($dir, '\\', '/').'/marker';
        mkdir($dir.'/repo');
        file_put_contents($dir.'/repo/file', 'a');
        $init = 0 === $process->execute('git init -q', $output, $dir.'/repo')
            && 0 === $process->execute('git add file', $output, $dir.'/repo')
            && 0 === $process->execute('git config core.fsmonitor '.ProcessExecutor::escape('touch '.$marker), $output, $dir.'/repo');

        Git::cleanEnv();
        Git::cleanEnv();
        $count = Platform::getEnv('GIT_CONFIG_COUNT');
        $status = $process->execute('git status --porcelain', $output, $dir.'/repo');
        $markerExists = file_exists($marker);

        foreach ($envBackup as $var => $value) {
            if ($value === false) {
                Platform::clearEnv($var);
            } else {
                Platform::putEnv($var, $value);
            }
        }
        $fs = new Filesystem();
        $fs->removeDirectory($dir);

        $this->assertTrue($init);
        $this->assertSame('1', $count);
        $this->assertSame(0, $status);
        $this->assertFalse($markerExists);
    }

    /**
     * @param string $protocol
     *
     * @return void
     */
    private function mockConfig($protocol)
    {
        $this->config
            ->method('get')
            ->willReturnMap(array(
                array('github-domains', 0, array('github.com')),
                array('gitlab-domains', 0, array('gitlab.com')),
                array('github-protocols', 0, array($protocol)),
            ));
    }
}
