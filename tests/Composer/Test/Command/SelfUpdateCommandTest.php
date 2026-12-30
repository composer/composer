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

use Composer\Command\SelfUpdateCommand;
use Composer\Composer;
use Composer\Downloader\FilesystemException;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\IO\NullIO;
use Composer\Test\TestCase;
use Composer\Util\ErrorHandler;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Symfony\Component\Process\Process;

class SelfUpdateCommandTest extends TestCase
{
    /**
     * @var string
     */
    private $phar = '';

    /**
     * @var string
     */
    private $home = '';

    /**
     * @var string[]
     */
    private $tempDirs = [];

    /** @var string|null */
    private $streamProtocol;

    protected function tearDown(): void
    {
        if ($this->streamProtocol !== null) {
            stream_wrapper_unregister($this->streamProtocol);
        }
        $filesystem = new Filesystem();
        foreach ($this->tempDirs as $dir) {
            $filesystem->removeDirectoryPhp($dir);
        }

        parent::tearDown();
    }

    private function setUpPhar(): void
    {
        $dir = $this->initTempComposer();
        copy(__DIR__.'/../../../composer-test.phar', $dir.'/composer.phar');
        $this->phar = $dir.'/composer.phar';
        // initTempComposer() points COMPOSER_HOME (and thus data-dir) here, which the phar subprocess inherits
        $this->home = $dir.'/composer-home';
    }

    /**
     * @group slow
     * @depends Composer\Test\AllFunctionalTest::testBuildPhar
     */
    public function testSuccessfulUpdate(): void
    {
        $this->setUpPhar();
        if (Composer::VERSION !== '@package_version'.'@') {
            $this->markTestSkipped('On releases this test can fail to upgrade as we are already on latest version');
        }

        $appTester = new Process([PHP_BINARY, $this->phar, 'self-update']);
        $status = $appTester->run();
        self::assertSame(0, $status, $appTester->getErrorOutput());

        self::assertStringContainsString('Upgrading to version', $appTester->getOutput());
    }

    /**
     * @group slow
     * @depends Composer\Test\AllFunctionalTest::testBuildPhar
     */
    public function testUpdateToSpecificVersion(): void
    {
        $this->setUpPhar();
        $appTester = new Process([PHP_BINARY, $this->phar, 'self-update', '2.4.0']);
        $status = $appTester->run();
        self::assertSame(0, $status, $appTester->getErrorOutput());

        self::assertStringContainsString('Upgrading to version 2.4.0', $appTester->getOutput());
    }

    public function testUpdateWithInvalidOptionThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "invalid-option" argument does not exist.');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'self-update', 'invalid-option' => true]);
    }

    /**
     * @group slow
     * @depends Composer\Test\AllFunctionalTest::testBuildPhar
     * @dataProvider channelOptions
     */
    public function testUpdateToDifferentChannel(string $option, string $expectedOutput): void
    {
        $this->setUpPhar();
        if (Composer::VERSION !== '@package_version'.'@' && in_array($option, ['--stable', '--preview'], true)) {
            $this->markTestSkipped('On releases this test can fail to upgrade as we are already on latest version');
        }

        $appTester = new Process([PHP_BINARY, $this->phar, 'self-update', $option]);
        $output = '';
        $status = $appTester->run(function ($type, $data) use (&$output): void {
            $output .= $data;
        });
        self::assertSame(0, $status, $output);

        if ($option === '--snapshot') {
            // the snapshot channel is published as a commit sha, so if getcomposer.org built the
            // latest snapshot from the exact commit this phar was compiled from (a race when CI runs
            // right after a push) there is nothing to upgrade to and reporting the latest version is
            // a valid outcome
            self::assertThat($output, self::logicalOr(
                self::stringContains('Upgrading to version'),
                self::stringContains('You are already using the latest available Composer version')
            ), $output);
        } else {
            self::assertStringContainsString('Upgrading to version', $output);
        }
        self::assertStringContainsString($expectedOutput, $output);
    }

    /**
     * @return array<array<string>>
     */
    public function channelOptions(): array
    {
        return [
            ['--stable', 'stable channel'],
            ['--preview', 'preview channel'],
            ['--snapshot', 'snapshot channel'],
        ];
    }

    /**
     * @group slow
     * @depends Composer\Test\AllFunctionalTest::testBuildPhar
     */
    public function testRollbackRefusesTamperedTaggedBackup(): void
    {
        $this->setUpPhar();
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('The openssl extension is required to verify phar signatures');
        }

        // Plant a backup named as the 2.4.0 release but whose contents are not the genuine 2.4.0 phar,
        // simulating a malicious backup dropped into a writable data-dir. The published 2.4.0 signature
        // is downloaded and must not match these contents, so the rollback has to be refused.
        @mkdir($this->home, 0777, true);
        copy($this->phar, $this->home.'/2024-01-01_00-00-00-2.4.0'.'-old.phar');

        $appTester = new Process([PHP_BINARY, $this->phar, 'self-update', '--rollback', '--no-interaction']);
        $output = '';
        $status = $appTester->run(function ($type, $data) use (&$output): void {
            $output .= $data;
        });

        self::assertNotSame(0, $status, $output);
        self::assertStringContainsString('The phar signature did not match', $output);
    }

    /**
     * @group slow
     * @depends Composer\Test\AllFunctionalTest::testBuildPhar
     */
    public function testRollbackToSnapshotBackupWarnsButProceeds(): void
    {
        $this->setUpPhar();
        // Snapshot/dev backups (7-char commit sha) have no published signature, so verification is skipped
        // with a warning; in non-interactive mode it proceeds (interactively it would prompt for confirmation).
        @mkdir($this->home, 0777, true);
        copy($this->phar, $this->home.'/2024-01-01_00-00-00-abc1234'.'-old.phar');

        $appTester = new Process([PHP_BINARY, $this->phar, 'self-update', '--rollback', '--no-interaction']);
        $output = '';
        $status = $appTester->run(function ($type, $data) use (&$output): void {
            $output .= $data;
        });

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('no signature is published for snapshot/dev builds', $output);
    }

    /**
     * @dataProvider backupVersionProvider
     * @param array{0: string, 1: bool} $expected
     */
    public function testParseBackupVersion(string $rollbackVersion, array $expected): void
    {
        $method = new \ReflectionMethod(SelfUpdateCommand::class, 'parseBackupVersion');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        self::assertSame($expected, $method->invoke(new SelfUpdateCommand(), $rollbackVersion));
    }

    /**
     * @return array<string, array{0: string, 1: array{0: string, 1: bool}}>
     */
    public function backupVersionProvider(): array
    {
        return [
            'tagged release' => ['2024-06-15_10-30-45-2.5.0', ['2.5.0', true]],
            'tag with stability suffix' => ['2024-06-15_10-30-45-2.4.0-RC1', ['2.4.0-RC1', true]],
            'snapshot/dev sha' => ['2024-06-15_10-30-45-a1b2c3d', ['a1b2c3d', false]],
            'unrecognised/legacy name' => ['totally-unexpected', ['totally-unexpected', false]],
        ];
    }

    /**
     * @dataProvider unwritableTargetProvider
     */
    public function testSetLocalPharPreservesLivePharOnUnwritableTargetDir(bool $rollback, bool $useErrorHandler): void
    {
        if (Platform::isWindows() || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('Requires enforced POSIX directory permissions');
        }

        [$live, $source, $installed, $candidate] = $this->createPharPair();
        $backup = $rollback ? null : $this->createUniqueTempDir().'/backup.phar';
        chmod($live, 0755);
        chmod($source, 0600);
        $targetDir = dirname($live);
        chmod($targetDir, 0555);
        if ($useErrorHandler) {
            ErrorHandler::register();
        }
        try {
            clearstatcache(true, $targetDir);
            if (is_writable($targetDir)) {
                $this->markTestSkipped('Environment does not enforce read-only target directory');
            }
            try {
                $this->invokeSetLocalPhar(new SelfUpdateCommand(), $live, $source, $backup);
                self::fail('Expected an unwritable target directory to prevent replacement');
            } catch (FilesystemException $e) {
                self::assertStringContainsString($rollback ? 'Composer rollback failed' : 'Composer update failed', $e->getMessage());
            }
            self::assertSame($installed, file_get_contents($live));
            self::assertSame(['.', '..', 'composer.phar'], scandir($targetDir));
            if ($rollback) {
                self::assertSame($candidate, file_get_contents($source));
                clearstatcache(true, $source);
                self::assertSame(0600, fileperms($source) & 0777);
            } else {
                self::assertFileDoesNotExist($source);
            }
        } finally {
            if ($useErrorHandler) {
                restore_error_handler();
            }
            chmod($targetDir, 0755);
        }
    }

    /** @return array<string, array{bool, bool}> */
    public function unwritableTargetProvider(): array
    {
        return [
            'rollback without ErrorHandler' => [true, false],
            'rollback with ErrorHandler' => [true, true],
            'update' => [false, false],
        ];
    }

    /**
     * @dataProvider rollbackTargetNameProvider
     */
    public function testSetLocalPharRollbackReplacesTargetAndRemovesBackup(string $targetName): void
    {
        [$live, $source, , $candidate] = $this->createPharPair($targetName);
        if (!Platform::isWindows()) {
            chmod($live, 0750);
            chmod($source, 0600);
        }
        $beforeInode = fileinode($live);
        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $live, $source));
        self::assertSame($candidate, file_get_contents($live));
        self::assertFileDoesNotExist($source);
        self::assertSame(['.', '..', $targetName], scandir(dirname($live)));
        if (!Platform::isWindows()) {
            clearstatcache(true, $live);
            self::assertSame(0750, fileperms($live) & 0777);
            self::assertNotSame($beforeInode, fileinode($live));
        }
    }

    /** @return array<string, array{string}> */
    public function rollbackTargetNameProvider(): array
    {
        return [
            'ordinary name' => ['composer.phar'],
            'near NAME_MAX' => [str_repeat('a', 235).'.phar'],
        ];
    }

    /**
     * @dataProvider exdevModeProvider
     */
    public function testSetLocalPharCrossDeviceUpdateAndRollbackFallBackToStaging(
        bool $distinctDevIds,
        bool $registerErrorHandler,
        bool $isRollback,
        string $exdevMessage
    ): void {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix EXDEV staging path is Unix-specific');
        }

        $state = $this->createStreamFs($distinctDevIds, 0750);
        $state->exdevWarningMessage = $exdevMessage;

        if ($registerErrorHandler) {
            ErrorHandler::register();
        } else {
            // Non-throwing error handler proves rename() returning false (without ErrorHandler) triggers fallback
            set_error_handler(static function (): bool {
                return true;
            });
        }
        try {
            self::assertTrue($this->swapWithFaults($state, $isRollback));
            self::assertSame('replacement', file_get_contents($state->localFilename));
            self::assertFileDoesNotExist($state->sourceFilename, 'Source file must be unlinked after successful swap');
            if (!$isRollback) {
                self::assertSame('installed', file_get_contents($state->backupTarget));
            }

            if ($distinctDevIds || $isRollback) {
                self::assertSame(0, $state->directRenameAttempts, 'Distinct st_dev and rollback must skip doomed direct cross-device rename()');
            } else {
                self::assertSame(1, $state->directRenameAttempts, 'Equal st_dev update must attempt direct rename() once before falling back');
            }

            // Confirm staging occurred in dirname($state->localFilename) with short fixed prefix and left no .tmp files behind
            self::assertGreaterThan(0, count($state->stagedPaths));
            foreach ($state->stagedPaths as $stagedPath) {
                self::assertSame(dirname($state->localFilename), dirname($stagedPath));
                self::assertStringStartsWith('.composer-self-update-', basename($stagedPath));
                self::assertFileDoesNotExist($stagedPath);
            }
            self::assertSame(0750, fileperms($state->localFilename) & 0777);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: bool, 3: string}>
     */
    public function exdevModeProvider(): array
    {
        return [
            'update with distinct dev ids' => [true, false, false, 'Invalid cross-device link'],
            'rollback on the same device' => [false, false, true, 'Invalid cross-device link'],
            'update with EXDEV rename error + ErrorHandler' => [false, true, false, 'Invalid cross-device link'],
            'update with EXDEV rename error without ErrorHandler' => [false, false, false, 'Invalid cross-device link'],
            'update with non-English EXDEV rename error + ErrorHandler' => [false, true, false, 'Lien croisé entre périphériques invalide'],
            'update with non-English EXDEV rename error without ErrorHandler' => [false, false, false, 'Ungültiger Link über Gerätegrenzen hinweg'],
        ];
    }

    public function testSetLocalPharUpdateFallbackRethrowsOriginalRenameErrorWhenStagingAlsoFails(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix rename fallback semantics are Unix-specific');
        }

        $state = $this->createStreamFs(false, 0755, 0644);
        $state->exdevWarningMessage = 'Permission denied on direct rename';
        $state->fault = 'open';

        ErrorHandler::register();
        try {
            $thrown = $this->expectFailedSwap($state, false);
            self::assertSame(1, $state->directRenameAttempts);
            self::assertStringContainsString('Permission denied on direct rename', $thrown->getMessage());
            self::assertSame('installed', file_get_contents($state->localFilename));
            self::assertFileDoesNotExist($state->sourceFilename);
        } finally {
            restore_error_handler();
        }
    }

    public function testSetLocalPharRollbackFailurePreservesBackupCrossPlatform(): void
    {
        $state = $this->createStreamFs(true);
        $state->fault = 'open';

        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $this->expectFailedSwap($state, true);
            self::assertSame('installed', file_get_contents($state->localFilename));
            self::assertFileExists($state->sourceFilename);
            self::assertSame('replacement', file_get_contents($state->sourceFilename));
            self::assertSame([], $state->stagedPaths);
        } finally {
            restore_error_handler();
        }
    }

    public function testSetLocalPharCreatesStagingFileWith0600ModeUnderPermissiveUmask(): void
    {
        if (Platform::isWindows() || !function_exists('umask')) {
            $this->markTestSkipped('POSIX umask semantics are Unix-specific');
        }

        $state = $this->createStreamFs(false);
        unlink($state->localFilename);

        $savedUmask = umask(0000);
        try {
            self::assertTrue($this->swapWithFaults($state, true));
            self::assertSame(0000, umask(), 'setLocalPhar() must restore previous umask');
            self::assertSame(0600, $state->modeAtCreation);
            clearstatcache(true, $state->localFilename);
            self::assertSame(0600, fileperms($state->localFilename) & 0777);
            self::assertSame('replacement', file_get_contents($state->localFilename));
        } finally {
            umask($savedUmask);
        }
    }

    public function testSetLocalPharFailsClosedWhenUmaskIsDisabled(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix staging path is Unix-specific');
        }

        [$localFilename, $oldFile, $currentContent, $backupContent] = $this->createPharPair();
        $script = <<<'PHP'
require $argv[1];
$command = new \Composer\Command\SelfUpdateCommand();
$command->setIO(new \Composer\IO\NullIO());
$method = new \ReflectionMethod($command, 'setLocalPhar');
if (PHP_VERSION_ID < 80100) {
    $method->setAccessible(true);
}
try {
    $method->invoke($command, $argv[2], $argv[3]);
} catch (\Composer\Downloader\FilesystemException $e) {
    echo $e->getMessage();
}
PHP;

        $savedUmask = function_exists('umask') ? umask(0000) : null;
        try {
            $proc = new Process([PHP_BINARY, '-ddisable_functions=umask', '-r', $script, __DIR__.'/../../../../vendor/autoload.php', $localFilename, $oldFile]);
            self::assertSame(0, $proc->run(), $proc->getErrorOutput());
            self::assertStringContainsString('Composer rollback failed', $proc->getOutput());
            self::assertStringContainsString('umask() is disabled', $proc->getOutput());
        } finally {
            if ($savedUmask !== null) {
                umask($savedUmask);
            }
        }

        self::assertSame($currentContent, file_get_contents($localFilename));
        self::assertFileExists($oldFile);
        self::assertSame($backupContent, file_get_contents($oldFile));

        self::assertSame(['.', '..', 'composer.phar'], scandir(dirname($localFilename)));
    }

    /**
     * @dataProvider sourceUnlinkWarningProvider
     */
    public function testSetLocalPharWarnsWhenSourceCannotBeUnlinked(bool $isRollback, string $expectedWarning): void
    {
        $state = $this->createStreamFs(true, 0755, $isRollback ? 0600 : 0644);
        $state->fault = 'unlink';

        $io = new BufferIO();
        self::assertTrue($this->swapWithFaults($state, $isRollback, $io));
        self::assertSame('replacement', file_get_contents($state->localFilename));
        self::assertSame('replacement', file_get_contents($state->sourceFilename));
        if (!$isRollback) {
            self::assertSame('installed', file_get_contents($state->backupTarget));
        }
        self::assertStringContainsString(sprintf($expectedWarning, $this->streamProtocol.'://'.$state->sourceFilename), $io->getOutput());
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public function sourceUnlinkWarningProvider(): array
    {
        return [
            'rollback' => [true, 'The rollback succeeded, but the backup file "%s" could not be removed. Remove it manually so a future rollback does not select it again.'],
            'update' => [false, 'The update succeeded, but the temporary file "%s" could not be removed.'],
        ];
    }

    /**
     * @dataProvider stagingFailureProvider
     */
    public function testSetLocalPharStagingOrRenameFailureCleansUpStagingAndPreservesBackup(
        string $failureMode,
        bool $isRollback
    ): void {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix staging failure semantics are Unix-specific');
        }

        $state = $this->createStreamFs(true);
        $state->fault = $failureMode;

        $thrown = $this->expectFailedSwap($state, $isRollback);
        if ($failureMode === 'chmod_fail') {
            self::assertStringContainsString('Failed to apply permissions', $thrown->getMessage());
        }
        self::assertSame('installed', file_get_contents($state->localFilename), 'Live PHAR must remain untouched on failure');

        // Staging file must have been created and then cleaned up in finally
        self::assertCount(1, $state->stagedPaths);
        self::assertFileDoesNotExist($state->stagedPaths[0], 'Staging file must be unlinked on failure');

        if ($isRollback) {
            self::assertFileExists($state->sourceFilename, 'Rollback backup must be preserved on failure');
            self::assertSame('replacement', file_get_contents($state->sourceFilename));
            self::assertSame(0600, fileperms($state->sourceFilename) & 0777);
        } else {
            self::assertFileDoesNotExist($state->sourceFilename, 'Update temp download must be cleaned up on failure');
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public function stagingFailureProvider(): array
    {
        return [
            'partial write on rollback' => ['partial_write', true],
            'rename failure on rollback' => ['rename_fail', true],
            'chmod failure on rollback' => ['chmod_fail', true],
            'partial write on update' => ['partial_write', false],
            'rename failure on update' => ['rename_fail', false],
        ];
    }

    public function testSetLocalPharRealCrossDeviceUpdateAndRollback(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix cross-device EXDEV test is Unix-specific');
        }

        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        mkdir($targetDir, 0755, true);

        $targetStat = @stat($targetDir);
        $shmStat = is_dir('/dev/shm') && is_writable('/dev/shm') ? @stat('/dev/shm') : false;
        if (!is_array($targetStat) || !is_array($shmStat) || $shmStat['dev'] === $targetStat['dev']) {
            $this->markTestSkipped('No second writable filesystem with distinct stat dev available');
        }

        $shmDir = '/dev/shm/composer-test-'.bin2hex(random_bytes(8));
        mkdir($shmDir, 0700, true);
        $this->tempDirs[] = $shmDir;

        $localFilename = $targetDir.'/composer.phar';
        $v1 = $this->buildMinimalPhar('<?php // real-exdev-v1');
        $v2 = $this->buildMinimalPhar('<?php // real-exdev-v2');
        file_put_contents($localFilename, $v1);
        chmod($localFilename, 0750);

        $shmTempUpdate = $shmDir.'/composer-temp.phar';
        $shmBackup = $shmDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        file_put_contents($shmTempUpdate, $v2);

        // Cross-device update
        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $shmTempUpdate, $shmBackup));
        self::assertSame($v2, file_get_contents($localFilename));
        self::assertFileDoesNotExist($shmTempUpdate);
        self::assertSame($v1, file_get_contents($shmBackup));

        // Cross-device rollback
        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $shmBackup));
        self::assertSame($v1, file_get_contents($localFilename));
        self::assertFileDoesNotExist($shmBackup);
        clearstatcache(true, $localFilename);
        $perms = fileperms($localFilename);
        self::assertIsInt($perms);
        self::assertSame(0750, $perms & 0777);
    }

    public function testSetLocalPharSamePathGuardDoesNotDeleteTarget(): void
    {
        $root = $this->createUniqueTempDir();
        $localFilename = $root.'/composer.phar';
        $content = $this->buildMinimalPhar('<?php // same-path-guard');
        file_put_contents($localFilename, $content);

        // Rollback where source and destination are the exact same path
        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $localFilename));
        self::assertFileExists($localFilename);
        self::assertSame($content, file_get_contents($localFilename));

        // Update where source and destination are the exact same path
        $backupTarget = $root.'/backup-old.phar';
        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $localFilename, $backupTarget));
        self::assertFileExists($localFilename);
        self::assertSame($content, file_get_contents($localFilename));

        if (!Platform::isWindows()) {
            clearstatcache(true, $localFilename);
            $beforeStat = stat($localFilename);
            self::assertIsArray($beforeStat);

            $symlink = $root.'/composer-link.phar';
            symlink($localFilename, $symlink);
            self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $symlink));
            clearstatcache(true, $localFilename);
            $afterStat = stat($localFilename);
            self::assertIsArray($afterStat);
            self::assertSame($beforeStat['ino'], $afterStat['ino']);
            self::assertTrue(is_link($symlink));
            self::assertSame($localFilename, readlink($symlink));
            self::assertFileExists($localFilename);
            self::assertSame($content, file_get_contents($localFilename));
        }
    }

    /**
     * @throws \Throwable
     */
    private function invokeSetLocalPhar(
        SelfUpdateCommand $command,
        string $localFilename,
        string $newFilename,
        ?string $backupTarget = null,
        ?IOInterface $io = null
    ): bool {
        $command->setIO($io ?? new NullIO());

        $method = new \ReflectionMethod(SelfUpdateCommand::class, 'setLocalPhar');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $result = $method->invoke($command, $localFilename, $newFilename, $backupTarget);
        self::assertIsBool($result);

        return $result;
    }

    private function createValidationBypassCommand(): SelfUpdateCommand
    {
        return new class extends SelfUpdateCommand {
            protected function validatePhar(string $pharFile, ?string &$error): bool
            {
                return true;
            }
        };
    }

    private function expectFailedSwap(\stdClass $state, bool $isRollback): FilesystemException
    {
        try {
            $this->swapWithFaults($state, $isRollback);
        } catch (FilesystemException $e) {
            self::assertStringContainsString($isRollback ? 'Composer rollback failed' : 'Composer update failed', $e->getMessage());

            return $e;
        }

        self::fail('Expected replacement to fail');
    }

    private function swapWithFaults(\stdClass $state, bool $isRollback, ?IOInterface $io = null): bool
    {
        $prefix = $this->streamProtocol.'://';

        return $this->invokeSetLocalPhar(
            $this->createValidationBypassCommand(),
            $prefix.$state->localFilename,
            $prefix.$state->sourceFilename,
            $isRollback ? null : $prefix.$state->backupTarget,
            $io
        );
    }

    private function createStreamFs(bool $distinctDevIds, int $installedMode = 0755, int $sourceMode = 0600): \stdClass
    {
        $root = $this->createUniqueTempDir();
        mkdir($root.'/src');
        mkdir($root.'/dst');
        $state = (object) [
            'localFilename' => $root.'/dst/composer.phar',
            'sourceFilename' => $root.'/src/candidate.phar',
            'backupTarget' => $root.'/src/backup-old.phar',
            'distinctDevIds' => $distinctDevIds,
            'exdevWarningMessage' => 'Invalid cross-device link',
            'directRenameAttempts' => 0,
            'stagedPaths' => [],
            'fault' => null,
        ];
        file_put_contents($state->localFilename, 'installed');
        file_put_contents($state->sourceFilename, 'replacement');
        chmod($state->localFilename, $installedMode);
        chmod($state->sourceFilename, $sourceMode);

        $wrapper = new class {
            /** @var \stdClass */
            public static $state;
            /** @var resource|null */
            public $context;
            /** @var resource */
            private $handle;
            /** @var bool */
            private $staging = false;

            private static function localPath(string $url): string
            {
                return explode('://', $url, 2)[1];
            }

            public function stream_open(string $url, string $mode): bool
            {
                $path = self::localPath($url);
                if (self::$state->fault === 'open' && $mode[0] !== 'r' && dirname($path) === dirname(self::$state->localFilename)) {
                    return false;
                }

                $handle = fopen($path, $mode);
                if ($handle === false) {
                    return false;
                }
                $this->handle = $handle;
                $this->staging = $mode[0] === 'x';
                if ($this->staging) {
                    self::$state->stagedPaths[] = $path;
                    self::$state->modeAtCreation = fileperms($path) & 0777;
                }

                return true;
            }

            /**
             * @param int<1, max> $count
             * @return string|false
             */
            public function stream_read(int $count)
            {
                return stream_get_contents($this->handle, $count);
            }

            /** @return int|false */
            public function stream_write(string $data)
            {
                if ($this->staging && self::$state->fault === 'partial_write') {
                    $offset = ftell($this->handle);
                    if ($offset === false) {
                        return false;
                    }
                    $data = substr($data, 0, max(0, 5 - $offset));
                }

                return fwrite($this->handle, $data);
            }

            public function stream_eof(): bool
            {
                return feof($this->handle);
            }

            public function stream_flush(): bool
            {
                return fflush($this->handle);
            }

            /** @return array<int|string, int>|false */
            public function stream_stat()
            {
                return fstat($this->handle);
            }

            /** @return array<int|string, int>|false */
            public function url_stat(string $url)
            {
                $path = self::localPath($url);
                $stat = @stat($path);
                if ($stat !== false && self::$state->distinctDevIds && $path === dirname(self::$state->localFilename)) {
                    ++$stat['dev'];
                }

                return $stat;
            }

            public function rename(string $from, string $to): bool
            {
                $path = self::localPath($from);
                if ($path === self::$state->sourceFilename) {
                    ++self::$state->directRenameAttempts;
                    trigger_error(self::$state->exdevWarningMessage, E_USER_WARNING);

                    return false;
                }

                return self::$state->fault !== 'rename_fail' && rename($path, self::localPath($to));
            }

            public function unlink(string $url): bool
            {
                $path = self::localPath($url);

                return !(self::$state->fault === 'unlink' && $path === self::$state->sourceFilename) && unlink($path);
            }

            /** @param mixed $value */
            public function stream_metadata(string $url, int $option, $value): bool
            {
                return $option === STREAM_META_ACCESS && self::$state->fault !== 'chmod_fail' && chmod(self::localPath($url), $value);
            }
        };
        $wrapper::$state = $state;
        $protocol = 'selfupdatetest';
        self::assertTrue(stream_wrapper_register($protocol, get_class($wrapper)));
        $this->streamProtocol = $protocol;

        return $state;
    }

    private function createUniqueTempDir(): string
    {
        $dir = self::getUniqueTmpDirectory();
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /** @return array{string, string, string, string} */
    private function createPharPair(string $targetName = 'composer.phar'): array
    {
        $root = $this->createUniqueTempDir();
        mkdir($root.'/bin');
        mkdir($root.'/data');
        $localFilename = $root.'/bin/'.$targetName;
        if (Platform::isWindows() && strlen($localFilename) > 240 && $targetName !== 'composer.phar') {
            $this->markTestSkipped('Windows MAX_PATH limit applies to full path');
        }
        $sourceFilename = $root.'/data/backup.phar';
        $installed = $this->buildMinimalPhar('installed');
        $candidate = $this->buildMinimalPhar('replacement');
        file_put_contents($localFilename, $installed);
        file_put_contents($sourceFilename, $candidate);

        return [$localFilename, $sourceFilename, $installed, $candidate];
    }

    private function buildMinimalPhar(string $payload): string
    {
        $stub = "<?php __HALT_COMPILER(); ?>\r\n";
        $name = 'a.php';
        $len = strlen($payload);
        $entry = pack('V', strlen($name)).$name.pack('VVVVVV', $len, 0, $len, crc32($payload), 0, 0);
        $manifestBody = pack('VnVVV', 1, 0x1100, 0x00010000, 0, 0).$entry;
        $phar = $stub.pack('V', strlen($manifestBody)).$manifestBody.$payload;
        $sig = hash('sha256', $phar, true);

        return $phar.$sig.pack('V', 0x0003).'GBMB';
    }
}
