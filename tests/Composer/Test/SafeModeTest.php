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

namespace Composer\Test;

use Composer\Config;
use Composer\Factory;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Util\Platform;
use Composer\Util\VcsAccess;

class SafeModeTest extends TestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
        Platform::clearEnv('COMPOSER_SAFE_MODE');
    }

    public function testOptionEnablesSafeModeForTheRunOnly(): void
    {
        $this->initTempComposer(['scripts' => ['post-autoload-dump' => 'touch script-ran']]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--safe' => true]);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());
        self::assertFileDoesNotExist('script-ran');
        self::assertFalse(Platform::isSafeMode());
    }

    public function testScriptsRunWithoutSafeMode(): void
    {
        $this->initTempComposer(['scripts' => ['post-autoload-dump' => 'touch script-ran']]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install']);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());
        self::assertFileExists('script-ran');
    }

    public function testEnvVarDisablesScripts(): void
    {
        $this->initTempComposer(['scripts' => ['post-autoload-dump' => 'touch script-ran']]);
        Platform::putEnv('COMPOSER_SAFE_MODE', '1');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install']);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());
        self::assertFileDoesNotExist('script-ran');
        self::assertTrue(Platform::isSafeMode());
    }

    /**
     * @dataProvider provideRefusedCommands
     * @param array<string, mixed> $command
     */
    public function testCommandsExecutingProjectCodeAreRefused(array $command, string $expectedMessage): void
    {
        $this->initTempComposer(['scripts' => ['custom' => 'touch script-ran']]);

        $appTester = $this->getApplicationTester();
        try {
            $appTester->run($command + ['--safe' => true]);
            self::fail('Expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($expectedMessage, $e->getMessage());
        }

        self::assertFileDoesNotExist('script-ran');
    }

    public static function provideRefusedCommands(): \Generator
    {
        yield 'run-script' => [['command' => 'run-script', 'script' => 'custom'], 'The run-script command can not be used in safe mode'];
        yield 'script as command' => [['command' => 'custom'], 'Scripts can not be used in safe mode'];
        yield 'exec' => [['command' => 'exec', 'binary' => 'custom'], 'The exec command can not be used in safe mode'];
    }

    /**
     * @dataProvider provideOutsideDirectories
     * @param array<string, string> $config
     */
    public function testDirectoriesOutsideOfTheProjectAreRefused(array $config, string $expectedMessage): void
    {
        $dir = $this->initTempComposer(['config' => $config]);
        if (isset($config['vendor-dir']) && 'link' === $config['vendor-dir']) {
            if (Platform::isWindows()) {
                self::markTestSkipped('Symlinks can not be created reliably on Windows');
            }
            symlink(dirname($dir), $dir.'/link');
        }
        Platform::putEnv('COMPOSER_SAFE_MODE', '1');

        self::expectException(\RuntimeException::class);
        self::expectExceptionMessage($expectedMessage);
        Factory::create(new NullIO(), $dir.'/composer.json');
    }

    public static function provideOutsideDirectories(): \Generator
    {
        yield 'vendor-dir' => [['vendor-dir' => '../outside'], 'The vendor-dir config option points outside of the project directory'];
        yield 'bin-dir' => [['bin-dir' => '../outside/bin'], 'The bin-dir config option points outside of the project directory'];
        yield 'symlinked vendor-dir' => [['vendor-dir' => 'link'], 'The vendor-dir config option points outside of the project directory'];
    }

    public function testDirectoriesInsideOfTheProjectAreAllowed(): void
    {
        $dir = $this->initTempComposer(['config' => ['vendor-dir' => 'deps', 'bin-dir' => 'tools/bin']]);
        Platform::putEnv('COMPOSER_SAFE_MODE', '1');

        self::assertStringEndsWith('/deps', strtr(Factory::create(new NullIO(), $dir.'/composer.json')->getConfig()->get('vendor-dir'), '\\', '/'));
    }

    public function testLaxModeKeepsScriptsEnabled(): void
    {
        $this->initTempComposer(['scripts' => ['post-autoload-dump' => 'touch script-ran']]);
        Platform::putEnv('COMPOSER_SAFE_MODE', 'lax');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install']);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());
        self::assertFileExists('script-ran');
        self::assertTrue(Platform::isSafeMode());
        self::assertFalse(Platform::isStrictSafeMode());
        self::assertFalse(VcsAccess::isAllowed(new Config(false), 'git'));
    }

    public function testOptionTakesOverLaxMode(): void
    {
        $this->initTempComposer(['scripts' => ['post-autoload-dump' => 'touch script-ran']]);
        Platform::putEnv('COMPOSER_SAFE_MODE', 'lax');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--safe' => true]);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());
        self::assertFileDoesNotExist('script-ran');
        self::assertSame('lax', Platform::getEnv('COMPOSER_SAFE_MODE'));
    }

    public function testProjectConfigIsRestricted(): void
    {
        $dir = $this->initTempComposer(['config' => ['secure-http' => false, 'github-domains' => ['example.org'], 'sort-packages' => true]]);
        file_put_contents($dir.'/auth.json', '{"http-basic": {"example.org": {"username": "foo", "password": "bar"}}}');
        Platform::putEnv('COMPOSER_SAFE_MODE', 'lax');

        $io = new BufferIO();
        $config = Factory::create($io, $dir.'/composer.json')->getConfig();

        self::assertTrue($config->get('secure-http'));
        self::assertNotContains('example.org', $config->get('github-domains'));
        self::assertTrue($config->get('sort-packages'));
        self::assertArrayNotHasKey('example.org', $config->get('http-basic'));
        self::assertStringContainsString('Ignoring the "secure-http", "github-domains" config', $io->getOutput());
        self::assertStringContainsString('auth.json due to safe mode', $io->getOutput());
    }

    public function testProjectConfigIsNotRestrictedWithoutSafeMode(): void
    {
        $dir = $this->initTempComposer(['config' => ['secure-http' => false]]);

        self::assertFalse(Factory::create(new NullIO(), $dir.'/composer.json')->getConfig()->get('secure-http'));
    }

    /**
     * @dataProvider provideLocalRepositories
     * @param array<string, string> $repository
     */
    public function testLocalRepositoriesOutsideOfTheProjectAreRefused(array $repository, string $expectedMessage): void
    {
        $dir = $this->initTempComposer(['repositories' => [$repository], 'require' => ['example/dep' => '*']]);
        mkdir($dir.'/../outside-'.basename($dir));
        file_put_contents($dir.'/../outside-'.basename($dir).'/composer.json', '{"name": "example/dep", "version": "1.0.0"}');
        file_put_contents($dir.'/../outside-'.basename($dir).'/packages.json', '{"packages": []}');

        $appTester = $this->getApplicationTester();
        try {
            $appTester->run(['command' => 'update', '--safe' => true]);
            self::fail('Expected an exception, got: '.$appTester->getDisplay());
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($expectedMessage, $e->getMessage());
        } finally {
            (new \Composer\Util\Filesystem())->removeDirectory($dir.'/../outside-'.basename($dir));
        }
    }

    public static function provideLocalRepositories(): \Generator
    {
        yield 'path' => [['type' => 'path', 'url' => '../outside-*'], 'The path repository'];
        yield 'artifact' => [['type' => 'artifact', 'url' => '..'], 'The artifact repository'];
        yield 'file url' => [['type' => 'composer', 'url' => 'file:///srv/example'], 'The file (/srv/example/packages.json) is outside of the project directory'];
        yield 'other scheme' => [['type' => 'composer', 'url' => 'ftp://example.org'], 'can not be used in safe mode'];
    }

    public function testLocalRepositoriesInsideOfTheProjectAreAllowed(): void
    {
        $dir = $this->initTempComposer(['repositories' => [['type' => 'path', 'url' => 'packages/*']], 'require' => ['example/dep' => '*']]);
        mkdir($dir.'/packages/dep', 0777, true);
        file_put_contents($dir.'/packages/dep/composer.json', '{"name": "example/dep", "version": "1.0.0"}');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--safe' => true]);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());
        self::assertFileExists($dir.'/vendor/example/dep/composer.json');
    }

    public function testFactoryDisablesPluginsAndScripts(): void
    {
        $this->initTempComposer(['scripts' => ['custom' => 'touch script-ran']]);
        Platform::putEnv('COMPOSER_SAFE_MODE', '1');

        $composer = Factory::create(new NullIO(), null, false, false);

        self::assertTrue($composer->getPluginManager()->arePluginsDisabled('local'));
        self::assertTrue($composer->getPluginManager()->arePluginsDisabled('global'));
        self::assertSame(0, $composer->getEventDispatcher()->dispatchScript('custom'));
        self::assertFileDoesNotExist('script-ran');
    }

    public function testNoVersionControlSystemIsAllowed(): void
    {
        $config = new Config(false);
        $config->merge(['config' => ['allow-vcs' => ['git' => true, 'hg' => true]]]);
        self::assertTrue(VcsAccess::isAllowed($config, 'git'));

        Platform::putEnv('COMPOSER_SAFE_MODE', '1');

        self::assertFalse(VcsAccess::isAllowed($config, 'git'));
        self::assertFalse(VcsAccess::isAllowed($config, 'hg'));
        self::assertStringContainsString('disabled in safe mode', VcsAccess::getDisabledMessage('git'));
    }
}
