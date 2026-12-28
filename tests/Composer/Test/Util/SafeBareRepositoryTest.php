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

namespace Composer\Test\Util;

use Composer\Config;
use Composer\IO\BufferIO;
use Composer\Repository\Vcs\GitDriver;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Git;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;

class SafeBareRepositoryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedGitConfigEnv = [];

    /** @var list<string> */
    private array $cleanupDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->savedGitConfigEnv as $key => $value) {
            if ($value === false) {
                Platform::clearEnv($key);
            } else {
                Platform::putEnv($key, $value);
            }
        }
        $this->savedGitConfigEnv = [];
        $fs = new Filesystem();
        foreach ($this->cleanupDirs as $dir) {
            $fs->removeDirectory($dir);
        }
        $this->cleanupDirs = [];
        parent::tearDown();
    }

    public function testAddMirrorSafeBareRepositoryConfigPrependsOption(): void
    {
        self::assertSame(
            ['git', '-c', 'safe.bareRepository=all', 'show-ref', '--tags'],
            Git::addMirrorSafeBareRepositoryConfig(['git', 'show-ref', '--tags'])
        );
        self::assertSame(
            ['git', '-c', 'safe.bareRepository=all', '-c', 'remote.origin.followRemoteHEAD=always', 'remote', 'update'],
            Git::addMirrorSafeBareRepositoryConfig(['git', '-c', 'remote.origin.followRemoteHEAD=always', 'remote', 'update'])
        );
    }

    public function testBareMirrorOperationsFailWithoutMirrorConfigWhenExplicit(): void
    {
        $this->skipIfNotExecutable('git');

        $mirrorDir = $this->createBareMirror();
        $this->setSafeBareRepositoryExplicit();

        $process = new ProcessExecutor();
        $output = '';
        $status = $process->execute(['git', 'show-ref', '--tags', '--dereference'], $output, $mirrorDir);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('safe.bareRepository', $process->getErrorOutput());
    }

    public function testGitDriverReadsTagsFromMirrorWithSafeBareRepositoryExplicit(): void
    {
        $this->skipIfNotExecutable('git');

        $home = self::getUniqueTmpDirectory();
        $config = new Config();
        $config->merge(['config' => ['home' => $home, 'cache-vcs-dir' => $home.'/cache/vcs']]);

        $mirrorDir = $this->createBareMirror();
        $url = 'https://github.com/example/acme.git';

        $this->setSafeBareRepositoryExplicit();

        $driver = new GitDriver(['url' => $url], new BufferIO(), $config, $this->getHttpDownloaderMock(), new ProcessExecutor());
        $reflection = new \ReflectionProperty(GitDriver::class, 'repoDir');
        $reflection->setAccessible(true);
        $reflection->setValue($driver, $mirrorDir);

        self::assertArrayHasKey('v1.0.0', $driver->getTags());
    }

    private function createBareMirror(): string
    {
        $home = self::getUniqueTmpDirectory();
        $workDir = $home.'/work';
        $mirrorDir = $home.'/mirror';

        $fs = new Filesystem();
        $fs->ensureDirectoryExists($workDir);

        $process = new ProcessExecutor();
        $output = '';
        $process->execute(['git', 'init'], $output, $workDir);
        $process->execute(['git', 'config', 'user.email', 'test@example.com'], $output, $workDir);
        $process->execute(['git', 'config', 'user.name', 'Test'], $output, $workDir);
        file_put_contents($workDir.'/README', 'x');
        $process->execute(['git', 'add', 'README'], $output, $workDir);
        $process->execute(['git', 'commit', '-m', 'initial'], $output, $workDir);
        $process->execute(['git', 'tag', 'v1.0.0'], $output, $workDir);
        $process->execute(['git', 'clone', '--mirror', $workDir, $mirrorDir], $output);

        $this->cleanupDirs[] = $home;

        return $mirrorDir;
    }

    private function setSafeBareRepositoryExplicit(): void
    {
        foreach (['GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0'] as $var) {
            $this->savedGitConfigEnv[$var] = Platform::getEnv($var);
        }
        Platform::putEnv('GIT_CONFIG_COUNT', '1');
        Platform::putEnv('GIT_CONFIG_KEY_0', 'safe.bareRepository');
        Platform::putEnv('GIT_CONFIG_VALUE_0', 'explicit');
    }
}