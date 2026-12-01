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

    protected function tearDown(): void
    {
        $fs = new Filesystem();
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) {
                $this->makeDirWritableRecursively($dir);
                $fs->removeDirectory($dir);
            }
        }
        $this->tempDirs = [];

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
        $status = $appTester->run(function ($type, $data) use (&$output) {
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
        $status = $appTester->run(function ($type, $data) use (&$output) {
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
        $status = $appTester->run(function ($type, $data) use (&$output) {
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
     * @dataProvider errorHandlerModeProvider
     */
    public function testSetLocalPharRollbackFailurePreservesBackupOnUnwritableTargetDir(bool $registerErrorHandler): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix directory permissions are not enforced on Windows');
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root bypasses read-only directory permission checks');
        }

        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        $backupDir = $root.'/data';
        mkdir($targetDir, 0755, true);
        mkdir($backupDir, 0755, true);

        $localFilename = $targetDir.'/composer.phar';
        $oldFile = $backupDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        $currentContent = $this->buildMinimalPhar('<?php // current');
        $backupContent = $this->buildMinimalPhar('<?php // backup');
        file_put_contents($localFilename, $currentContent);
        chmod($localFilename, 0755);
        file_put_contents($oldFile, $backupContent);
        chmod($oldFile, 0600);
        chmod($targetDir, 0555);

        if ($registerErrorHandler) {
            ErrorHandler::register();
        }
        try {
            clearstatcache(true, $targetDir);
            if (is_writable($targetDir)) {
                $this->markTestSkipped('Environment does not enforce read-only target directory');
            }

            $thrown = null;
            try {
                $this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $oldFile);
            } catch (FilesystemException $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(FilesystemException::class, $thrown);
            self::assertStringContainsString('Composer rollback failed', $thrown->getMessage());
            self::assertFileExists($oldFile);
            self::assertSame($backupContent, file_get_contents($oldFile));
            clearstatcache(true, $oldFile);
            $backupPerms = fileperms($oldFile);
            self::assertIsInt($backupPerms);
            self::assertSame(0600, $backupPerms & 0777, 'Rollback failure must not mutate backup permissions');
            self::assertSame($currentContent, file_get_contents($localFilename));

            $entries = scandir($targetDir);
            self::assertIsArray($entries);
            self::assertSame(['composer.phar'], array_values(array_diff($entries, ['.', '..'])));
        } finally {
            if ($registerErrorHandler) {
                restore_error_handler();
            }
            chmod($targetDir, 0755);
        }
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public function errorHandlerModeProvider(): array
    {
        return [
            'without ErrorHandler' => [false],
            'with ErrorHandler' => [true],
        ];
    }

    public function testSetLocalPharRollbackSuccessReplacesTargetPreservesPermsAndRemovesBackup(): void
    {
        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        $backupDir = $root.'/data';
        mkdir($targetDir, 0755, true);
        mkdir($backupDir, 0755, true);

        $localFilename = $targetDir.'/composer.phar';
        $oldFile = $backupDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        $currentContent = $this->buildMinimalPhar('<?php // current-v2');
        $backupContent = $this->buildMinimalPhar('<?php // backup-v1');
        file_put_contents($localFilename, $currentContent);
        file_put_contents($oldFile, $backupContent);
        if (!Platform::isWindows()) {
            chmod($localFilename, 0750);
            chmod($oldFile, 0600);
        }

        clearstatcache(true, $localFilename);
        $beforeInode = fileinode($localFilename);

        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $oldFile));
        self::assertSame($backupContent, file_get_contents($localFilename));
        self::assertFileDoesNotExist($oldFile);

        if (!Platform::isWindows()) {
            clearstatcache(true, $localFilename);
            $perms = fileperms($localFilename);
            self::assertIsInt($perms);
            self::assertSame(0750, $perms & 0777);
            self::assertNotSame($beforeInode, fileinode($localFilename));
        }

        $entries = scandir($targetDir);
        self::assertIsArray($entries);
        self::assertSame(['composer.phar'], array_values(array_diff($entries, ['.', '..'])));
    }

    public function testSetLocalPharUpdateFailureCleansUpTempFileAndPreservesTarget(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix directory permissions are not enforced on Windows');
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root bypasses read-only directory permission checks');
        }

        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        $cacheDir = $root.'/cache';
        $backupDir = $root.'/data';
        mkdir($targetDir, 0755, true);
        mkdir($cacheDir, 0755, true);
        mkdir($backupDir, 0755, true);

        $localFilename = $targetDir.'/composer.phar';
        $tempDownload = $cacheDir.'/composer-temp.phar';
        $backupTarget = $backupDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        $currentContent = $this->buildMinimalPhar('<?php // current-live');
        $downloadContent = $this->buildMinimalPhar('<?php // downloaded-v2');
        file_put_contents($localFilename, $currentContent);
        file_put_contents($tempDownload, $downloadContent);
        chmod($targetDir, 0555);

        try {
            clearstatcache(true, $targetDir);
            if (is_writable($targetDir)) {
                $this->markTestSkipped('Environment does not enforce read-only target directory');
            }

            $thrown = null;
            try {
                $this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $tempDownload, $backupTarget);
            } catch (FilesystemException $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(FilesystemException::class, $thrown);
            self::assertStringContainsString('Composer update failed', $thrown->getMessage());
            self::assertFileDoesNotExist($tempDownload);
            self::assertSame($currentContent, file_get_contents($localFilename));

            $entries = scandir($targetDir);
            self::assertIsArray($entries);
            self::assertSame(['composer.phar'], array_values(array_diff($entries, ['.', '..'])));
        } finally {
            chmod($targetDir, 0755);
        }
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

        $state = $this->createStreamFsState($distinctDevIds);
        $state->exdevWarningMessage = $exdevMessage;
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $sourceFilename = $srcDir.'/candidate.phar';
        $backupTarget = $isRollback ? null : $srcDir.'/backup-old.phar';

        $v1 = 'old-phar-bytes-v1';
        $v2 = 'new-phar-bytes-v2-longer-payload';
        $state->files[$localFilename] = $v1;
        $state->modes[$localFilename] = 0100750;
        $state->files[$sourceFilename] = $v2;
        $state->modes[$sourceFilename] = 0100600;

        if ($registerErrorHandler) {
            ErrorHandler::register();
        } else {
            // Non-throwing error handler proves rename() returning false (without ErrorHandler) triggers fallback
            set_error_handler(static function (): bool {
                return true;
            });
        }
        try {
            self::assertTrue($this->invokeSetLocalPhar($command, $localFilename, $sourceFilename, $backupTarget));
            self::assertSame($v2, $state->files[$localFilename]);
            self::assertArrayNotHasKey($sourceFilename, $state->files, 'Source file must be unlinked after successful swap');
            if ($backupTarget !== null) {
                self::assertSame($v1, $state->files[$backupTarget]);
            }

            if ($distinctDevIds || $isRollback) {
                self::assertSame(0, $state->directRenameAttempts, 'Distinct st_dev and rollback must skip doomed direct cross-device rename()');
            } else {
                self::assertSame(1, $state->directRenameAttempts, 'Equal st_dev update must attempt direct rename() once before falling back');
            }

            // Confirm staging occurred in dirname($localFilename) with short fixed prefix and left no .tmp files behind
            self::assertGreaterThan(0, count($state->stagedPaths));
            foreach ($state->stagedPaths as $stagedPath) {
                self::assertSame($dstDir, dirname($stagedPath));
                self::assertStringStartsWith('.composer-self-update-', basename($stagedPath));
                self::assertArrayNotHasKey($stagedPath, $state->files);
            }
            self::assertSame(0750, $state->modes[$localFilename] & 0777);
        } finally {
            restore_error_handler();
            stream_wrapper_unregister($protocol);
        }
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: bool, 3: string}>
     */
    public function exdevModeProvider(): array
    {
        return [
            'update with distinct dev ids' => [true, false, false, 'Invalid cross-device link'],
            'rollback with distinct dev ids' => [true, false, true, 'Invalid cross-device link'],
            'update with EXDEV rename error + ErrorHandler' => [false, true, false, 'Invalid cross-device link'],
            'update with EXDEV rename error without ErrorHandler' => [false, false, false, 'Invalid cross-device link'],
            'update with non-English EXDEV rename error + ErrorHandler' => [false, true, false, 'Lien croisé entre périphériques invalide'],
            'update with non-English EXDEV rename error without ErrorHandler' => [false, false, false, 'Ungültiger Link über Gerätegrenzen hinweg'],
            'rollback with EXDEV rename error + ErrorHandler' => [false, true, true, 'Invalid cross-device link'],
        ];
    }

    public function testSetLocalPharUpdateFallbackRethrowsOriginalRenameErrorWhenStagingAlsoFails(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix rename fallback semantics are Unix-specific');
        }

        $state = $this->createStreamFsState(false);
        $state->exdevWarningMessage = 'Permission denied on direct rename';
        $state->failDestinationWrites = true;
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $sourceFilename = $srcDir.'/candidate.phar';
        $backupTarget = $srcDir.'/backup-old.phar';

        $state->files[$localFilename] = 'live-v1';
        $state->modes[$localFilename] = 0100755;
        $state->files[$sourceFilename] = 'update-v2';
        $state->modes[$sourceFilename] = 0100644;

        ErrorHandler::register();
        try {
            $thrown = null;
            try {
                $this->invokeSetLocalPhar($command, $localFilename, $sourceFilename, $backupTarget);
            } catch (FilesystemException $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(FilesystemException::class, $thrown);
            self::assertSame(1, $state->directRenameAttempts);
            self::assertStringContainsString('Permission denied on direct rename', $thrown->getMessage());
            self::assertSame('live-v1', $state->files[$localFilename]);
            self::assertArrayNotHasKey($sourceFilename, $state->files);
        } finally {
            restore_error_handler();
            stream_wrapper_unregister($protocol);
        }
    }

    public function testSetLocalPharRollbackFailurePreservesBackupCrossPlatform(): void
    {
        $state = $this->createStreamFsState(true);
        $state->failDestinationWrites = true;
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $oldFile = $srcDir.'/2024-01-01_00-00-00-2.4.0-old.phar';

        $currentBytes = 'live-composer-bytes';
        $backupBytes = 'backup-composer-bytes';
        $state->files[$localFilename] = $currentBytes;
        $state->modes[$localFilename] = 0100755;
        $state->files[$oldFile] = $backupBytes;
        $state->modes[$oldFile] = 0100600;

        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $thrown = null;
            try {
                $this->invokeSetLocalPhar($command, $localFilename, $oldFile);
            } catch (FilesystemException $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(FilesystemException::class, $thrown);
            self::assertStringContainsString('Composer rollback failed', $thrown->getMessage());
            self::assertSame($currentBytes, $state->files[$localFilename]);
            self::assertArrayHasKey($oldFile, $state->files);
            self::assertSame($backupBytes, $state->files[$oldFile]);
            self::assertSame([], $state->stagedPaths);
        } finally {
            restore_error_handler();
            stream_wrapper_unregister($protocol);
        }
    }

    public function testSetLocalPharCreatesStagingFileWith0600ModeUnderPermissiveUmask(): void
    {
        if (Platform::isWindows() || !function_exists('umask')) {
            $this->markTestSkipped('POSIX umask semantics are Unix-specific');
        }

        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        $backupDir = $root.'/data';
        mkdir($targetDir, 0755, true);
        mkdir($backupDir, 0755, true);

        // Target does not exist yet so $perms === false and chmod() is skipped,
        // exposing the exact mode with which fopen(..., 'xb') created the staging file.
        $localFilename = $targetDir.'/composer.phar';
        $oldFile = $backupDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        $backupContent = $this->buildMinimalPhar('<?php // umask-0600-check');
        file_put_contents($oldFile, $backupContent);

        $savedUmask = umask(0000);
        try {
            self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $oldFile));
            self::assertSame(0000, umask(), 'setLocalPhar() must restore previous umask');
            clearstatcache(true, $localFilename);
            $perms = fileperms($localFilename);
            self::assertIsInt($perms);
            self::assertSame(0600, $perms & 0777, 'Staging file must be born 0600 even under umask(0000)');
            self::assertSame($backupContent, file_get_contents($localFilename));
        } finally {
            umask($savedUmask);
        }
    }

    public function testSetLocalPharFailsClosedWhenUmaskIsDisabled(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix staging path is Unix-specific');
        }

        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        $backupDir = $root.'/data';
        mkdir($targetDir, 0755, true);
        mkdir($backupDir, 0755, true);

        $localFilename = $targetDir.'/composer.phar';
        $oldFile = $backupDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        $currentContent = $this->buildMinimalPhar('<?php // current-disabled-umask');
        $backupContent = $this->buildMinimalPhar('<?php // backup-disabled-umask');
        file_put_contents($localFilename, $currentContent);
        file_put_contents($oldFile, $backupContent);

        $autoload = realpath(__DIR__.'/../../../../vendor/autoload.php');
        self::assertIsString($autoload);

        $script = sprintf(
            'require %s; '
            .'if (function_exists("umask")) { fwrite(STDERR, "expected umask to be disabled"); exit(2); } '
            .'$cmd = new \\Composer\\Command\\SelfUpdateCommand(); '
            .'$cmd->setIO(new \\Composer\\IO\\NullIO()); '
            .'$m = new \\ReflectionMethod(\\Composer\\Command\\SelfUpdateCommand::class, "setLocalPhar"); '
            .'if (\\PHP_VERSION_ID < 80100) { $m->setAccessible(true); } '
            .'$caught = null; '
            .'try { $m->invoke($cmd, %s, %s); } catch (\\Composer\\Downloader\\FilesystemException $e) { $caught = $e; } '
            .'if ($caught === null || strpos($caught->getMessage(), "Composer rollback failed") === false || strpos($caught->getMessage(), "umask() is disabled") === false) { '
            .'    fwrite(STDERR, "unexpected exception: " . ($caught ? $caught->getMessage() : "none")); exit(3); '
            .'}',
            var_export($autoload, true),
            var_export($localFilename, true),
            var_export($oldFile, true)
        );

        $savedUmask = function_exists('umask') ? umask(0000) : null;
        try {
            $proc = new Process([PHP_BINARY, '-ddisable_functions=umask', '-r', $script]);
            $exit = $proc->run();
            self::assertSame(0, $exit, $proc->getErrorOutput());
        } finally {
            if ($savedUmask !== null) {
                umask($savedUmask);
            }
        }

        self::assertSame($currentContent, file_get_contents($localFilename));
        self::assertFileExists($oldFile);
        self::assertSame($backupContent, file_get_contents($oldFile));

        $entries = scandir($targetDir);
        self::assertIsArray($entries);
        self::assertSame(['composer.phar'], array_values(array_diff($entries, ['.', '..'])));
    }

    public function testSetLocalPharStagingChmodFailureAbortsAndCleansUpStagingFile(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Unix staging chmod check is Unix-specific');
        }

        $state = $this->createStreamFsState(true);
        $state->failChmod = true;
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $oldFile = $srcDir.'/2024-01-01_00-00-00-2.4.0-old.phar';

        $state->files[$localFilename] = 'live-executable-phar';
        $state->modes[$localFilename] = 0100755;
        $state->files[$oldFile] = 'backup-phar-bytes';
        $state->modes[$oldFile] = 0100600;

        try {
            $thrown = null;
            try {
                $this->invokeSetLocalPhar($command, $localFilename, $oldFile);
            } catch (FilesystemException $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(FilesystemException::class, $thrown);
            self::assertStringContainsString('Composer rollback failed', $thrown->getMessage());
            self::assertStringContainsString('Failed to apply permissions', $thrown->getMessage());
            self::assertSame('live-executable-phar', $state->files[$localFilename]);
            self::assertArrayHasKey($oldFile, $state->files);
            self::assertSame('backup-phar-bytes', $state->files[$oldFile]);
            self::assertCount(1, $state->stagedPaths);
            self::assertArrayNotHasKey($state->stagedPaths[0], $state->files, 'Staging file must be cleaned up when chmod fails');
        } finally {
            stream_wrapper_unregister($protocol);
        }
    }

    public function testSetLocalPharRollbackWarnsWhenBackupCannotBeUnlinked(): void
    {
        $state = $this->createStreamFsState(true);
        $state->failSourceUnlink = true;
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $oldFile = $srcDir.'/2024-01-01_00-00-00-2.4.0-old.phar';

        $state->files[$localFilename] = 'live-v2';
        $state->modes[$localFilename] = 0100755;
        $state->files[$oldFile] = 'backup-v1';
        $state->modes[$oldFile] = 0100600;

        try {
            $io = new BufferIO();
            self::assertTrue($this->invokeSetLocalPhar($command, $localFilename, $oldFile, null, $io));
            self::assertSame('backup-v1', $state->files[$localFilename]);
            self::assertArrayHasKey($oldFile, $state->files);
            self::assertStringContainsString('The rollback succeeded, but the backup file', $io->getOutput());
            self::assertStringContainsString('could not be removed', $io->getOutput());
        } finally {
            stream_wrapper_unregister($protocol);
        }
    }

    public function testSetLocalPharStagedUpdateWarnsWhenTempFileCannotBeUnlinked(): void
    {
        $state = $this->createStreamFsState(true);
        $state->failSourceUnlink = true;
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $tempDownload = $srcDir.'/composer-temp.phar';
        $backupTarget = $srcDir.'/2024-01-01_00-00-00-2.4.0-old.phar';

        $state->files[$localFilename] = 'live-v1';
        $state->modes[$localFilename] = 0100755;
        $state->files[$tempDownload] = 'update-v2';
        $state->modes[$tempDownload] = 0100644;

        try {
            $io = new BufferIO();
            self::assertTrue($this->invokeSetLocalPhar($command, $localFilename, $tempDownload, $backupTarget, $io));
            self::assertSame('update-v2', $state->files[$localFilename]);
            self::assertSame('live-v1', $state->files[$backupTarget]);
            self::assertArrayHasKey($tempDownload, $state->files);
            self::assertStringContainsString('The update succeeded, but the temporary file "'.$tempDownload.'" could not be removed.', $io->getOutput());
        } finally {
            stream_wrapper_unregister($protocol);
        }
    }

    public function testSetLocalPharRollbackSucceedsWithLongBasenameNearNameMax(): void
    {
        $root = $this->createUniqueTempDir();
        $targetDir = $root.'/bin';
        $backupDir = $root.'/data';
        mkdir($targetDir, 0755, true);
        mkdir($backupDir, 0755, true);

        // 240-byte basename exceeds NAME_MAX=255 if staging incorporates basename($destination)
        $longName = str_repeat('a', 235).'.phar';
        $localFilename = $targetDir.'/'.$longName;
        if (Platform::isWindows() && strlen($localFilename) > 240) {
            $this->markTestSkipped('Windows MAX_PATH limit applies to full path');
        }

        $oldFile = $backupDir.'/2024-01-01_00-00-00-2.4.0-old.phar';
        $currentContent = $this->buildMinimalPhar('<?php // current-long');
        $backupContent = $this->buildMinimalPhar('<?php // backup-long');
        file_put_contents($localFilename, $currentContent);
        file_put_contents($oldFile, $backupContent);

        self::assertTrue($this->invokeSetLocalPhar(new SelfUpdateCommand(), $localFilename, $oldFile));
        self::assertSame($backupContent, file_get_contents($localFilename));
        self::assertFileDoesNotExist($oldFile);

        $entries = scandir($targetDir);
        self::assertIsArray($entries);
        self::assertSame([$longName], array_values(array_diff($entries, ['.', '..'])));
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

        $state = $this->createStreamFsState(true);
        if ($failureMode === 'partial_write') {
            $state->partialWriteBytes = 5;
        } elseif ($failureMode === 'rename_fail') {
            $state->failStagedRename = true;
        }
        $protocol = $this->registerStreamFs($state);
        $command = $this->createValidationBypassCommand();

        $srcDir = $protocol.'://src';
        $dstDir = $protocol.'://dst';
        $localFilename = $dstDir.'/composer.phar';
        $sourceFilename = $srcDir.'/candidate.phar';
        $backupTarget = $isRollback ? null : $srcDir.'/backup-old.phar';

        $v1 = 'original-live-phar-bytes';
        $v2 = 'replacement-phar-bytes-longer-than-five';
        $state->files[$localFilename] = $v1;
        $state->modes[$localFilename] = 0100755;
        $state->files[$sourceFilename] = $v2;
        $state->modes[$sourceFilename] = 0100600;

        try {
            $thrown = null;
            try {
                $this->invokeSetLocalPhar($command, $localFilename, $sourceFilename, $backupTarget);
            } catch (FilesystemException $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(FilesystemException::class, $thrown);
            self::assertStringContainsString($isRollback ? 'Composer rollback failed' : 'Composer update failed', $thrown->getMessage());
            self::assertSame($v1, $state->files[$localFilename], 'Live PHAR must remain untouched on failure');

            // Staging file must have been created and then cleaned up in finally
            self::assertCount(1, $state->stagedPaths);
            self::assertArrayNotHasKey($state->stagedPaths[0], $state->files, 'Staging file must be unlinked on failure');

            if ($isRollback) {
                self::assertArrayHasKey($sourceFilename, $state->files, 'Rollback backup must be preserved on failure');
                self::assertSame($v2, $state->files[$sourceFilename]);
                self::assertSame(0600, $state->modes[$sourceFilename] & 0777);
            } else {
                self::assertArrayNotHasKey($sourceFilename, $state->files, 'Update temp download must be cleaned up on failure');
            }
        } finally {
            stream_wrapper_unregister($protocol);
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

    private function createStreamFsState(bool $distinctDevIds): \stdClass
    {
        $state = new \stdClass();
        $state->files = [];
        $state->modes = [];
        $state->distinctDevIds = $distinctDevIds;
        $state->partialWriteBytes = null;
        $state->failStagedRename = false;
        $state->failChmod = false;
        $state->failSourceUnlink = false;
        $state->failDestinationWrites = false;
        $state->exdevWarningMessage = 'Invalid cross-device link';
        $state->directRenameAttempts = 0;
        $state->stagedPaths = [];

        return $state;
    }

    private function registerStreamFs(\stdClass $state): string
    {
        $protocol = 'cr007fs'.bin2hex(random_bytes(4));
        $wrapperClass = get_class(new class {
            /** @var array<string, \stdClass> */
            public static $states = [];
            /** @var resource|null */
            public $context;
            /** @var string */
            private $path = '';
            /** @var int */
            private $pos = 0;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                $st = $this->stateFor($path);
                $this->path = $path;
                $this->pos = 0;
                $host = parse_url($path, PHP_URL_HOST);

                if (strpos($mode, 'x') !== false) {
                    if ($st->failDestinationWrites && $host === 'dst') {
                        return false;
                    }
                    if (array_key_exists($path, $st->files)) {
                        return false;
                    }
                    $st->files[$path] = '';
                    $st->modes[$path] = 0100600;
                    if (substr($path, -4) === '.tmp') {
                        $st->stagedPaths[] = $path;
                    }

                    return true;
                }

                if (strpos($mode, 'w') !== false) {
                    if ($st->failDestinationWrites && $host === 'dst') {
                        return false;
                    }
                    $st->files[$path] = '';
                    $st->modes[$path] = 0100644;

                    return true;
                }

                return array_key_exists($path, $st->files);
            }

            public function stream_read(int $count): string
            {
                $st = $this->stateFor($this->path);
                $data = $st->files[$this->path] ?? '';
                $chunk = substr($data, $this->pos, $count);
                $this->pos += strlen($chunk);

                return $chunk;
            }

            public function stream_write(string $data): int
            {
                $st = $this->stateFor($this->path);
                if ($st->partialWriteBytes !== null && substr($this->path, -4) === '.tmp') {
                    $remaining = $st->partialWriteBytes - strlen($st->files[$this->path] ?? '');
                    if ($remaining <= 0) {
                        return 0;
                    }
                    $chunk = substr($data, 0, $remaining);
                    $st->files[$this->path] .= $chunk;
                    $this->pos += strlen($chunk);

                    return strlen($chunk);
                }

                $st->files[$this->path] = ($st->files[$this->path] ?? '').$data;
                $this->pos += strlen($data);

                return strlen($data);
            }

            public function stream_eof(): bool
            {
                $st = $this->stateFor($this->path);

                return $this->pos >= strlen($st->files[$this->path] ?? '');
            }

            public function stream_flush(): bool
            {
                return true;
            }

            public function stream_close(): void
            {
            }

            /**
             * @return array<int|string, int>|false
             */
            public function stream_stat()
            {
                return $this->url_stat($this->path, 0);
            }

            /**
             * @return array<int|string, int>|false
             */
            public function url_stat(string $path, int $flags)
            {
                $st = $this->stateFor($path);
                $host = parse_url($path, PHP_URL_HOST);
                $dev = $st->distinctDevIds && $host === 'dst' ? 2 : 1;

                if (array_key_exists($path, $st->files)) {
                    $size = strlen($st->files[$path]);
                    $mode = $st->modes[$path] ?? 0100644;

                    return $this->buildStat($dev, $mode, $size);
                }

                // Treat bare host directories (e.g. protocol://src, protocol://dst) as writable dirs
                $urlPath = parse_url($path, PHP_URL_PATH);
                if ($urlPath === null || $urlPath === '' || $urlPath === '/') {
                    return $this->buildStat($dev, 0040755, 0);
                }

                return false;
            }

            public function rename(string $from, string $to): bool
            {
                $st = $this->stateFor($from);
                if (!array_key_exists($from, $st->files)) {
                    return false;
                }

                if (substr($from, -4) !== '.tmp') {
                    $st->directRenameAttempts++;
                }

                if (parse_url($from, PHP_URL_HOST) !== parse_url($to, PHP_URL_HOST)) {
                    trigger_error('rename('.$from.','.$to.'): '.$st->exdevWarningMessage, E_USER_WARNING);

                    return false;
                }

                if ($st->failStagedRename && substr($from, -4) === '.tmp') {
                    return false;
                }

                $st->files[$to] = $st->files[$from];
                $st->modes[$to] = $st->modes[$from] ?? 0100644;
                unset($st->files[$from], $st->modes[$from]);

                return true;
            }

            public function unlink(string $path): bool
            {
                $st = $this->stateFor($path);
                if (!array_key_exists($path, $st->files)) {
                    return false;
                }
                if ($st->failSourceUnlink && parse_url($path, PHP_URL_HOST) === 'src') {
                    return false;
                }
                unset($st->files[$path], $st->modes[$path]);

                return true;
            }

            /**
             * @param mixed $value
             */
            public function stream_metadata(string $path, int $option, $value): bool
            {
                $st = $this->stateFor($path);
                if ($option === STREAM_META_ACCESS && is_int($value) && array_key_exists($path, $st->files)) {
                    if ($st->failChmod) {
                        return false;
                    }
                    $st->modes[$path] = 0100000 | ($value & 07777);

                    return true;
                }

                return false;
            }

            private function stateFor(string $path): \stdClass
            {
                $scheme = (string) parse_url($path, PHP_URL_SCHEME);

                return self::$states[$scheme];
            }

            /**
             * @return array<int|string, int>
             */
            private function buildStat(int $dev, int $mode, int $size): array
            {
                $base = [
                    0 => $dev,
                    1 => 1,
                    2 => $mode,
                    3 => 1,
                    4 => 0,
                    5 => 0,
                    6 => 0,
                    7 => $size,
                    8 => 0,
                    9 => 0,
                    10 => 0,
                    11 => 4096,
                    12 => 0,
                    'dev' => $dev,
                    'ino' => 1,
                    'mode' => $mode,
                    'nlink' => 1,
                    'uid' => 0,
                    'gid' => 0,
                    'rdev' => 0,
                    'size' => $size,
                    'atime' => 0,
                    'mtime' => 0,
                    'ctime' => 0,
                    'blksize' => 4096,
                    'blocks' => 0,
                ];

                return $base;
            }
        });

        $wrapperClass::$states[$protocol] = $state;
        self::assertTrue(stream_wrapper_register($protocol, $wrapperClass));

        return $protocol;
    }

    private function createUniqueTempDir(): string
    {
        $dir = self::getUniqueTmpDirectory();
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function makeDirWritableRecursively(string $dir): void
    {
        @chmod($dir, 0755);
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            if (is_dir($path) && !is_link($path)) {
                $this->makeDirWritableRecursively($path);
            }
        }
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
