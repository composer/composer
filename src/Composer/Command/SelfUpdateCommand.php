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

namespace Composer\Command;

use Composer\Composer;
use Composer\Factory;
use Composer\Config;
use Composer\Pcre\Preg;
use Composer\Util\Filesystem;
use Composer\Util\HttpDownloader;
use Composer\Util\Platform;
use Composer\SelfUpdate\Keys;
use Composer\SelfUpdate\Versions;
use Composer\IO\IOInterface;
use Composer\Downloader\FilesystemException;
use Composer\Downloader\TransportException;
use Phar;
use Symfony\Component\Console\Input\InputInterface;
use Composer\Console\Input\InputOption;
use Composer\Console\Input\InputArgument;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;

/**
 * @author Igor Wiedler <igor@wiedler.ch>
 * @author Kevin Ran <kran@adobe.com>
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class SelfUpdateCommand extends BaseCommand
{
    private const HOMEPAGE = 'getcomposer.org';
    private const OLD_INSTALL_EXT = '-old.phar';

    protected function configure(): void
    {
        $this
            ->setName('self-update')
            ->setAliases(['selfupdate'])
            ->setDescription('Updates composer.phar to the latest version')
            ->setDefinition([
                new InputOption('rollback', 'r', InputOption::VALUE_NONE, 'Revert to an older installation of composer'),
                new InputOption('clean-backups', null, InputOption::VALUE_NONE, 'Delete old backups during an update. This makes the current version of composer the only backup available after the update'),
                new InputArgument('version', InputArgument::OPTIONAL, 'The version to update to'),
                new InputOption('no-progress', null, InputOption::VALUE_NONE, 'Do not output download progress.'),
                new InputOption('update-keys', null, InputOption::VALUE_NONE, 'Prompt user for a key update'),
                new InputOption('stable', null, InputOption::VALUE_NONE, 'Force an update to the stable channel'),
                new InputOption('preview', null, InputOption::VALUE_NONE, 'Force an update to the preview channel'),
                new InputOption('snapshot', null, InputOption::VALUE_NONE, 'Force an update to the snapshot channel'),
                new InputOption('1', null, InputOption::VALUE_NONE, 'Force an update to the stable channel, but only use 1.x versions'),
                new InputOption('2', null, InputOption::VALUE_NONE, 'Force an update to the stable channel, but only use 2.x versions'),
                new InputOption('2.2', null, InputOption::VALUE_NONE, 'Force an update to the stable channel, but only use 2.2.x LTS versions'),
                new InputOption('set-channel-only', null, InputOption::VALUE_NONE, 'Only store the channel as the default one and then exit'),
            ])
            ->setHelp(
                <<<EOT
The <info>self-update</info> command checks getcomposer.org for newer
versions of composer and if found, installs the latest.

<info>php composer.phar self-update</info>

Read more at https://getcomposer.org/doc/03-cli.md#self-update--selfupdate
EOT
            )
        ;
    }

    /**
     * @throws FilesystemException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (strpos(__FILE__, 'phar:') !== 0) {
            if (str_contains(strtr(__DIR__, '\\', '/'), 'vendor/composer/composer')) {
                $projDir = dirname(__DIR__, 6);
                $output->writeln('<error>This instance of Composer does not have the self-update command.</error>');
                $output->writeln('<comment>You are running Composer installed as a package in your current project ("'.$projDir.'").</comment>');
                $output->writeln('<comment>To update Composer, download a composer.phar from https://getcomposer.org and then run `composer.phar update composer/composer` in your project.</comment>');
            } else {
                $output->writeln('<error>This instance of Composer does not have the self-update command.</error>');
                $output->writeln('<comment>This could be due to a number of reasons, such as Composer being installed as a system package on your OS, or Composer being installed as a package in the current project.</comment>');
            }

            return 1;
        }

        if ($_SERVER['argv'][0] === 'Standard input code') {
            return 1;
        }

        // trigger autoloading of a few classes which may be needed when verifying/swapping the phar file
        // to ensure we do not try to load them from the new phar, see https://github.com/composer/composer/issues/10252
        class_exists('Composer\Util\Platform');
        class_exists('Composer\Downloader\FilesystemException');
        class_exists('Composer\Console\GithubActionError');
        class_exists('Symfony\Component\Console\Helper\Helper');
        class_exists('Symfony\Component\String\UnicodeString');

        $config = Factory::createConfig();

        if ($config->get('disable-tls') === true) {
            $baseUrl = 'http://' . self::HOMEPAGE;
        } else {
            $baseUrl = 'https://' . self::HOMEPAGE;
        }

        $io = $this->getIO();
        $httpDownloader = Factory::createHttpDownloader($io, $config);

        $versionsUtil = new Versions($config, $httpDownloader);

        // switch channel if requested
        $requestedChannel = null;
        foreach (Versions::CHANNELS as $channel) {
            if ($input->getOption($channel)) {
                $requestedChannel = $channel;
                $versionsUtil->setChannel($channel, $io);
                break;
            }
        }

        if ($input->getOption('set-channel-only')) {
            return 0;
        }

        $cacheDir = $config->get('cache-dir');
        $rollbackDir = $config->get('data-dir');
        $home = $config->get('home');
        $localFilename = Phar::running(false);
        if ('' === $localFilename) {
            throw new \RuntimeException('Could not determine the location of the composer.phar file as it appears you are not running this code from a phar archive.');
        }

        if ($input->getOption('update-keys')) {
            $this->fetchKeys($io, $config);

            return 0;
        }

        // ensure composer.phar location is accessible
        if (!file_exists($localFilename)) {
            throw new FilesystemException('Composer update failed: the "'.$localFilename.'" is not accessible');
        }

        // check if current dir is writable and if not try the cache dir from settings
        $tmpDir = is_writable(dirname($localFilename)) ? dirname($localFilename) : $cacheDir;

        // check for permissions in local filesystem before start connection process
        if (!is_writable($tmpDir)) {
            throw new FilesystemException('Composer update failed: the "'.$tmpDir.'" directory used to download the temp file could not be written');
        }

        // warn if COMPOSER_HOME (where the self-update verification public keys are stored) is owned by
        // another user or writable by others, as that could let someone substitute the public keys. Only
        // performed where POSIX functions are available (i.e. not on Windows).
        $this->warnIfUntrustedDir($io, $home, 'COMPOSER_HOME');

        if ($input->getOption('rollback')) {
            return $this->rollback($output, $rollbackDir, $localFilename, $home, $httpDownloader, $baseUrl, $config);
        }

        if ($input->getArgument('command') === 'self' && $input->getArgument('version') === 'update') {
            $input->setArgument('version', null);
        }

        $latest = $versionsUtil->getLatest();
        $latestStable = $versionsUtil->getLatest('stable');
        try {
            $latestPreview = $versionsUtil->getLatest('preview');
        } catch (\UnexpectedValueException $e) {
            $latestPreview = $latestStable;
        }
        $latestVersion = $latest['version'];
        $updateVersion = $input->getArgument('version') ?? $latestVersion;
        $currentMajorVersion = Preg::replace('{^(\d+).*}', '$1', Composer::getVersion());
        $updateMajorVersion = Preg::replace('{^(\d+).*}', '$1', $updateVersion);
        $previewMajorVersion = Preg::replace('{^(\d+).*}', '$1', $latestPreview['version']);

        if ($versionsUtil->getChannel() === 'stable' && null === $input->getArgument('version')) {
            // if requesting stable channel and no specific version, avoid automatically upgrading to the next major
            // simply output a warning that the next major stable is available and let users upgrade to it manually
            if ($currentMajorVersion < $updateMajorVersion) {
                $skippedVersion = $updateVersion;

                $versionsUtil->setChannel($currentMajorVersion);

                $latest = $versionsUtil->getLatest();
                $latestStable = $versionsUtil->getLatest('stable');
                $latestVersion = $latest['version'];
                $updateVersion = $latestVersion;

                $io->writeError('<warning>A new stable major version of Composer is available ('.$skippedVersion.'), run "composer self-update --'.$updateMajorVersion.'" to update to it. See also https://getcomposer.org/'.$updateMajorVersion.'</warning>');
            } elseif ($currentMajorVersion < $previewMajorVersion) {
                // promote next major version if available in preview
                $io->writeError('<warning>A preview release of the next major version of Composer is available ('.$latestPreview['version'].'), run "composer self-update --preview" to give it a try. See also https://github.com/composer/composer/releases for changelogs.</warning>');
            }
        }

        $effectiveChannel = $requestedChannel === null ? $versionsUtil->getChannel() : $requestedChannel;
        $stableSuggested = false;
        if (is_numeric($effectiveChannel) && strpos($latestStable['version'], $effectiveChannel) !== 0) {
            $io->writeError('<warning>Warning: You forced the install of '.$latestVersion.' via --'.$effectiveChannel.', but '.$latestStable['version'].' is the latest stable version. Updating to it via composer self-update --stable is recommended.</warning>');
            $stableSuggested = true;
        }

        // Warn about the maintenance status of the version we are about to install, but only when no
        // specific version was requested: an explicitly requested version is generally not the channel
        // head listed in the versions data, so there is no entry to classify it against.
        if (null === $input->getArgument('version')) {
            $maintenanceWarning = Versions::getMaintenanceWarning($latest, new \DateTimeImmutable());
            if ($maintenanceWarning !== null) {
                if ($maintenanceWarning['type'] === 'eol') {
                    $message = 'Warning: Composer '.$latestVersion.($maintenanceWarning['lts'] ? ' LTS' : '').' is end of life and will not receive any further bug or security fixes.';
                } else {
                    $message = 'Warning: Composer '.$latestVersion.($maintenanceWarning['lts'] ? ' LTS' : '').' is nearing end of life and only receives critical security fixes now (maintained until '.$maintenanceWarning['until'].').';
                }
                // Point users to the latest stable, unless the forced-channel warning above already did, or
                // the latest stable is the very version we are warning about (e.g. the user's PHP is too old
                // to install anything newer, in which case the PHP warning below explains the real problem).
                if (!$stableSuggested && $latestStable['version'] !== $latestVersion) {
                    $message .= ' '.$latestStable['version'].' is the latest stable version, update to it by running "composer self-update --stable".';
                }
                $io->writeError('<warning>'.$message.'</warning>');
            }

            // If a newer Composer exists but requires a newer PHP than the one running, self-update silently
            // pins the user to an older (often LTS/EOL) line. Explain why, and which PHP version would help.
            $phpBlocked = $versionsUtil->getNewerPhpBlockedVersion();
            if ($phpBlocked !== null) {
                $io->writeError('<warning>Warning: A newer Composer version ('.$phpBlocked['version'].') is available but requires PHP '.self::formatPhpVersionId($phpBlocked['min-php']).' or higher, while you are running PHP '.PHP_VERSION.'. You are pinned to the older '.$latestVersion.(($latest['lts'] ?? false) ? ' LTS' : '').' line, upgrade PHP to receive newer Composer releases.</warning>');
            }
        }

        if (Preg::isMatch('{^[0-9a-f]{40}$}', $updateVersion) && $updateVersion !== $latestVersion) {
            $io->writeError('<error>You can not update to a specific SHA-1 as those phars are not available for download</error>');

            return 1;
        }

        $channelString = $versionsUtil->getChannel();
        if (is_numeric($channelString)) {
            $channelString .= '.x';
        }

        if (Composer::VERSION === $updateVersion) {
            $io->writeError(
                sprintf(
                    '<info>You are already using the latest available Composer version %s (%s channel).</info>',
                    $updateVersion,
                    $channelString
                )
            );

            // remove all backups except for the most recent, if any
            if ($input->getOption('clean-backups')) {
                $this->cleanBackups($rollbackDir, $this->getLastBackupVersion($rollbackDir));
            }

            return 0;
        }

        $tempFilename = $tmpDir . '/' . basename($localFilename, '.phar').'-temp'.random_int(0, 10000000).'.phar';
        $backupFile = sprintf(
            '%s/%s-%s%s',
            $rollbackDir,
            strtr(Composer::RELEASE_DATE, ' :', '_-'),
            Preg::replace('{^([0-9a-f]{7})[0-9a-f]{33}$}', '$1', Composer::VERSION),
            self::OLD_INSTALL_EXT
        );

        $updatingToTag = !Preg::isMatch('{^[0-9a-f]{40}$}', $updateVersion);

        $io->write(sprintf("Upgrading to version <info>%s</info> (%s channel).", $updateVersion, $channelString));
        $remoteFilename = $baseUrl . ($updatingToTag ? "/download/{$updateVersion}/composer.phar" : '/composer.phar');
        try {
            $signature = $httpDownloader->get($remoteFilename.'.sig')->getBody();
        } catch (TransportException $e) {
            if ($e->getStatusCode() === 404) {
                throw new \InvalidArgumentException('Version "'.$updateVersion.'" could not be found.', 0, $e);
            }
            throw $e;
        }
        $io->writeError('   ', false);
        $usedBrotli = $this->downloadBrotliCopy($io, $httpDownloader, $remoteFilename, $tempFilename);
        if (!$usedBrotli) {
            $httpDownloader->copy($remoteFilename, $tempFilename);
        }
        $io->writeError('');

        if (!file_exists($tempFilename) || null === $signature || '' === $signature) {
            $io->writeError('<error>The download of the new composer version failed for an unexpected reason</error>');

            return 1;
        }

        // verify phar signature
        if (!extension_loaded('openssl') && $config->get('disable-tls')) {
            $io->writeError('<warning>Skipping phar signature verification as you have disabled OpenSSL via config.disable-tls</warning>');
        } else {
            try {
                $this->verifyPhar($tempFilename, $signature, $updatingToTag, $home, $remoteFilename.'.sig');
            } catch (\RuntimeException $e) {
                if (!$usedBrotli) {
                    throw $e;
                }
                // the .br copy can briefly lag behind the .sig while a new build is being published
                $io->writeError('<warning>The brotli copy failed verification ('.$e->getMessage().'), downloading the plain phar</warning>', true, IOInterface::VERBOSE);
                $httpDownloader->copy($remoteFilename, $tempFilename);
                $this->verifyPhar($tempFilename, $signature, $updatingToTag, $home, $remoteFilename.'.sig');
            }
        }

        // remove saved installations of composer
        if ($input->getOption('clean-backups')) {
            $this->cleanBackups($rollbackDir);
        }

        if (!$this->setLocalPhar($localFilename, $tempFilename, $backupFile)) {
            @unlink($tempFilename);

            return 1;
        }

        if (file_exists($backupFile)) {
            $io->writeError(sprintf(
                'Use <info>composer self-update --rollback</info> to return to version <comment>%s</comment>',
                Composer::VERSION
            ));
        } else {
            $io->writeError('<warning>A backup of the current version could not be written to '.$backupFile.', no rollback possible</warning>');
        }

        return 0;
    }

    /**
     * @throws \Exception
     */
    protected function fetchKeys(IOInterface $io, Config $config): void
    {
        if (!$io->isInteractive()) {
            throw new \RuntimeException('Public keys can not be fetched in non-interactive mode, please run Composer interactively');
        }

        $io->write('Open <info>https://composer.github.io/pubkeys.html</info> to find the latest keys');

        $validator = static function ($value): string {
            $value = (string) $value;
            if (!Preg::isMatch('{^-----BEGIN PUBLIC KEY-----$}', trim($value))) {
                throw new \UnexpectedValueException('Invalid input');
            }

            return trim($value)."\n";
        };

        $devKey = '';
        while (!Preg::isMatch('{(-----BEGIN PUBLIC KEY-----.+?-----END PUBLIC KEY-----)}s', $devKey, $match)) {
            $devKey = $io->askAndValidate('Enter Dev / Snapshot Public Key (including lines with -----): ', $validator);
            while ($line = $io->ask('', '')) {
                $devKey .= trim($line)."\n";
                if (trim($line) === '-----END PUBLIC KEY-----') {
                    break;
                }
            }
        }
        file_put_contents($keyPath = $config->get('home').'/keys.dev.pub', $match[0]);
        $io->write('Stored key with fingerprint: ' . Keys::fingerprint($keyPath));

        $tagsKey = '';
        while (!Preg::isMatch('{(-----BEGIN PUBLIC KEY-----.+?-----END PUBLIC KEY-----)}s', $tagsKey, $match)) {
            $tagsKey = $io->askAndValidate('Enter Tags Public Key (including lines with -----): ', $validator);
            while ($line = $io->ask('', '')) {
                $tagsKey .= trim($line)."\n";
                if (trim($line) === '-----END PUBLIC KEY-----') {
                    break;
                }
            }
        }
        file_put_contents($keyPath = $config->get('home').'/keys.tags.pub', $match[0]);
        $io->write('Stored key with fingerprint: ' . Keys::fingerprint($keyPath));

        $io->write('Public keys stored in '.$config->get('home'));
    }

    /**
     * @throws FilesystemException
     */
    protected function rollback(OutputInterface $output, string $rollbackDir, string $localFilename, string $home, HttpDownloader $httpDownloader, string $baseUrl, Config $config): int
    {
        $rollbackVersion = $this->getLastBackupVersion($rollbackDir);
        if (null === $rollbackVersion) {
            throw new \UnexpectedValueException('Composer rollback failed: no installation to roll back to in "'.$rollbackDir.'"');
        }

        $oldFile = $rollbackDir . '/' . $rollbackVersion . self::OLD_INSTALL_EXT;

        if (!is_file($oldFile)) {
            throw new FilesystemException('Composer rollback failed: "'.$oldFile.'" could not be found');
        }
        if (!Filesystem::isReadable($oldFile)) {
            throw new FilesystemException('Composer rollback failed: "'.$oldFile.'" could not be read');
        }

        $io = $this->getIO();
        $io->writeError(sprintf("Rolling back to version <info>%s</info>.", $rollbackVersion));

        // The backup we are about to install over composer.phar must be trustworthy. If its directory or
        // the file itself is owned by another user or writable by others, it may have been tampered with,
        // so warn and ask for confirmation before trusting it.
        $untrusted = $this->warnIfUntrustedDir($io, $rollbackDir, 'data-dir');
        $untrusted = $this->warnIfUntrustedDir($io, $oldFile, 'backup file') || $untrusted;
        if ($untrusted && $io->isInteractive() && !$io->askConfirmation('Do you want to roll back to this backup despite the warning above? [<comment>y/N</comment>] ', false)) {
            $io->writeError('<warning>Rollback aborted.</warning>');

            return 1;
        }

        // Verify the backup phar before installing it. The backup is taken from data-dir which may, on
        // misconfigured multi-user setups, be writable by other users, so an unverified rollback could
        // install a phar planted by an attacker. We download the published signature for the backed-up
        // version and verify against it, exactly like the self-update download does.
        [$version, $isTag] = $this->parseBackupVersion($rollbackVersion);

        if (!extension_loaded('openssl') && $config->get('disable-tls')) {
            $io->writeError('<warning>Skipping phar signature verification as you have disabled OpenSSL via config.disable-tls</warning>');
        } elseif (!$isTag) {
            // Snapshot/dev builds are not downloadable per-commit so no signature is published for them.
            $io->writeError('<warning>The signature of "'.$rollbackVersion.'" can not be verified as no signature is published for snapshot/dev builds. Make sure your data-dir ("'.$rollbackDir.'") is not writable by untrusted users.</warning>');
            if ($io->isInteractive() && !$io->askConfirmation('Do you want to roll back to this unverified backup anyway? [<comment>y/N</comment>] ', false)) {
                $io->writeError('<warning>Rollback aborted.</warning>');

                return 1;
            }
        } else {
            $sigUrl = $baseUrl.'/download/'.$version.'/composer.phar.sig';
            try {
                $signature = $httpDownloader->get($sigUrl)->getBody();
            } catch (TransportException $e) {
                throw new \RuntimeException('Composer rollback failed: could not download the signature from '.$sigUrl.' to verify the backup, aborting to avoid installing an unverified composer.phar. Retry once you are online.', 0, $e);
            }
            if (null === $signature || '' === $signature) {
                throw new \RuntimeException('Composer rollback failed: an empty signature was downloaded from '.$sigUrl);
            }
            // Throws on mismatch, which aborts the rollback before setLocalPhar() installs the backup.
            $this->verifyPhar($oldFile, $signature, true, $home, $sigUrl);
        }

        if (!$this->setLocalPhar($localFilename, $oldFile)) {
            return 1;
        }

        return 0;
    }

    /**
     * Checks if the downloaded/rollback phar is valid then moves it
     *
     * @param  string              $localFilename The composer.phar location
     * @param  string              $newFilename   The downloaded or backup phar
     * @param  string              $backupTarget  The filename to use for the backup
     * @throws FilesystemException If the file cannot be moved
     * @return bool                Whether the phar is valid and has been moved
     */
    protected function setLocalPhar(string $localFilename, string $newFilename, ?string $backupTarget = null): bool
    {
        $io = $this->getIO();
        $isRollback = $backupTarget === null;
        $realLocal = @realpath($localFilename);
        $realNew = @realpath($newFilename);
        $isSamePath = ($localFilename === $newFilename) || (is_string($realLocal) && is_string($realNew) && $realLocal === $realNew);
        $perms = @fileperms($localFilename);

        if (!$isRollback && $perms !== false) {
            @chmod($newFilename, $perms);
        }

        // check phar validity
        if (!$this->validatePhar($newFilename, $error)) {
            $io->writeError('<error>The '.($isRollback ? 'backup' : 'update').' file is corrupted ('.$error.')</error>');

            if (!$isRollback) {
                $io->writeError('<error>Please re-run the self-update command to try again.</error>');
            }

            return false;
        }

        // copy current file into backups dir
        if ($backupTarget !== null) {
            @copy($localFilename, $backupTarget);
        }

        $unlinkSource = static function () use ($newFilename, $isRollback, $io): void {
            if (!@unlink($newFilename)) {
                clearstatcache(true, $newFilename);
                if (file_exists($newFilename)) {
                    if ($isRollback) {
                        $io->writeError('<warning>The rollback succeeded, but the backup file "'.$newFilename.'" could not be removed. Remove it manually so a future rollback does not select it again.</warning>');
                    } else {
                        $io->writeError('<warning>The update succeeded, but the temporary file "'.$newFilename.'" could not be removed.</warning>');
                    }
                }
            }
        };

        try {
            if ($isSamePath) {
                return true;
            }

            if (Platform::isWindows()) {
                // use copy to apply permissions from the destination directory
                // as rename uses source permissions and may block other users
                error_clear_last();
                if (!copy($newFilename, $localFilename)) {
                    $err = error_get_last();
                    throw new \RuntimeException('Failed to copy "'.$newFilename.'" to "'.$localFilename.'"'.($err !== null ? ': '.$err['message'] : ''));
                }
                $unlinkSource();

                return true;
            }

            /**
             * @param int|false $mode
             */
            $stageAndRename = static function (string $source, string $destination, $mode): void {
                $targetDir = dirname($destination);
                $stagedPath = null;
                $destHandle = false;
                $srcHandle = false;
                $renamed = false;

                try {
                    if (!function_exists('umask')) {
                        throw new \RuntimeException('Cannot create a private staging file because umask() is disabled.');
                    }

                    $previousUmask = umask(0077);
                    try {
                        for ($attempt = 0; $attempt < 16; $attempt++) {
                            $candidate = $targetDir.'/.composer-self-update-'.bin2hex(random_bytes(8)).'.tmp';
                            error_clear_last();
                            $handle = @fopen($candidate, 'xb');
                            if ($handle !== false) {
                                $stagedPath = $candidate;
                                $destHandle = $handle;
                                break;
                            }
                            if (!file_exists($candidate)) {
                                $err = error_get_last();
                                throw new \RuntimeException('Failed to create staging file "'.$candidate.'"'.($err !== null ? ': '.$err['message'] : ''));
                            }
                        }
                    } finally {
                        umask($previousUmask);
                    }

                    if ($destHandle === false || $stagedPath === null) {
                        throw new \RuntimeException('Failed to create a unique staging file in "'.$targetDir.'"');
                    }

                    error_clear_last();
                    $srcHandle = @fopen($source, 'rb');
                    if ($srcHandle === false) {
                        $err = error_get_last();
                        throw new \RuntimeException('Failed to open "'.$source.'" for reading'.($err !== null ? ': '.$err['message'] : ''));
                    }

                    $srcStat = fstat($srcHandle);
                    $expectedSize = is_array($srcStat) ? $srcStat['size'] : null;
                    $copied = stream_copy_to_stream($srcHandle, $destHandle);
                    if ($copied === false || ($expectedSize !== null && $copied !== $expectedSize)) {
                        throw new \RuntimeException('Failed to copy "'.$source.'" to "'.$stagedPath.'"');
                    }

                    if (!fflush($destHandle)) {
                        throw new \RuntimeException('Failed to flush staging file "'.$stagedPath.'"');
                    }

                    $closedDest = fclose($destHandle);
                    $destHandle = false;
                    if (!$closedDest) {
                        throw new \RuntimeException('Failed to close staging file "'.$stagedPath.'"');
                    }

                    fclose($srcHandle);
                    $srcHandle = false;

                    if (is_int($mode)) {
                        error_clear_last();
                        if (!@chmod($stagedPath, $mode & 0777)) {
                            $err = error_get_last();
                            throw new \RuntimeException('Failed to apply permissions to "'.$stagedPath.'".'.($err !== null ? ' '.$err['message'] : ''));
                        }
                    }

                    error_clear_last();
                    if (!rename($stagedPath, $destination)) {
                        $err = error_get_last();
                        throw new \RuntimeException('Failed to rename "'.$stagedPath.'" to "'.$destination.'"'.($err !== null ? ': '.$err['message'] : ''));
                    }
                    $renamed = true;
                } finally {
                    if ($srcHandle !== false) {
                        @fclose($srcHandle);
                    }
                    if ($destHandle !== false) {
                        @fclose($destHandle);
                    }
                    if (!$renamed && $stagedPath !== null) {
                        @unlink($stagedPath);
                    }
                }
            };

            if ($isRollback) {
                $stageAndRename($newFilename, $localFilename, $perms);
                $unlinkSource();

                return true;
            }

            $srcDirStat = @stat(dirname($newFilename));
            $dstDirStat = @stat(dirname($localFilename));
            if (is_array($srcDirStat) && is_array($dstDirStat) && $srcDirStat['dev'] !== $dstDirStat['dev']) {
                $stageAndRename($newFilename, $localFilename, $perms);
                $unlinkSource();

                return true;
            }

            $renameError = null;
            try {
                error_clear_last();
                if (!rename($newFilename, $localFilename)) {
                    $err = error_get_last();
                    $renameError = new \RuntimeException($err !== null ? $err['message'] : 'Failed to rename "'.$newFilename.'" to "'.$localFilename.'"');
                }
            } catch (\Exception $e) {
                $renameError = $e;
            }

            if ($renameError !== null) {
                try {
                    $stageAndRename($newFilename, $localFilename, $perms);
                } catch (\Exception $stageError) {
                    throw $renameError;
                }
                $unlinkSource();
            }

            return true;
        } catch (\Exception $e) {
            // see if we can run this operation as an Admin on Windows
            if (!is_writable(dirname($localFilename))
                && $io->isInteractive()
                && $this->isWindowsNonAdminUser()) {
                return $this->tryAsWindowsAdmin($localFilename, $newFilename);
            }

            if (!$isRollback) {
                @unlink($newFilename);
            }
            $action = 'Composer '.($isRollback ? 'rollback' : 'update');
            throw new FilesystemException($action.' failed: "'.$localFilename.'" could not be written.'.PHP_EOL.$e->getMessage());
        }
    }

    /**
     * Verifies a phar file against the getcomposer.org signature using the stored public keys.
     *
     * The exact same verification is used for both the self-update download and the rollback path.
     *
     * @param  string             $pharPath    Path to the phar file to verify
     * @param  string             $signature   The JSON .sig body ({"sha384": "<base64>"}) for that phar
     * @param  bool               $verifyAsTag Whether to verify against the tags key (true) or the dev key (false)
     * @param  string             $home        The Composer home dir where the public keys are stored
     * @param  string             $sigSource   Human-readable signature source, used in error messages
     * @throws \RuntimeException  When openssl is unavailable or the signature does not match the phar
     */
    private function verifyPhar(string $pharPath, string $signature, bool $verifyAsTag, string $home, string $sigSource): void
    {
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('The openssl extension is required for phar signatures to be verified but it is not available. '
            . 'If you can not enable the openssl extension, you can disable this error, at your own risk, by setting the \'disable-tls\' option to true.');
        }

        $sigFile = 'file://'.$home.'/' . ($verifyAsTag ? 'keys.tags.pub' : 'keys.dev.pub');
        if (!file_exists($sigFile)) {
            file_put_contents(
                $home.'/keys.dev.pub',
                <<<DEVPUBKEY
-----BEGIN PUBLIC KEY-----
MIICIjANBgkqhkiG9w0BAQEFAAOCAg8AMIICCgKCAgEAnBDHjZS6e0ZMoK3xTD7f
FNCzlXjX/Aie2dit8QXA03pSrOTbaMnxON3hUL47Lz3g1SC6YJEMVHr0zYq4elWi
i3ecFEgzLcj+pZM5X6qWu2Ozz4vWx3JYo1/a/HYdOuW9e3lwS8VtS0AVJA+U8X0A
hZnBmGpltHhO8hPKHgkJtkTUxCheTcbqn4wGHl8Z2SediDcPTLwqezWKUfrYzu1f
o/j3WFwFs6GtK4wdYtiXr+yspBZHO3y1udf8eFFGcb2V3EaLOrtfur6XQVizjOuk
8lw5zzse1Qp/klHqbDRsjSzJ6iL6F4aynBc6Euqt/8ccNAIz0rLjLhOraeyj4eNn
8iokwMKiXpcrQLTKH+RH1JCuOVxQ436bJwbSsp1VwiqftPQieN+tzqy+EiHJJmGf
TBAbWcncicCk9q2md+AmhNbvHO4PWbbz9TzC7HJb460jyWeuMEvw3gNIpEo2jYa9
pMV6cVqnSa+wOc0D7pC9a6bne0bvLcm3S+w6I5iDB3lZsb3A9UtRiSP7aGSo7D72
8tC8+cIgZcI7k9vjvOqH+d7sdOU2yPCnRY6wFh62/g8bDnUpr56nZN1G89GwM4d4
r/TU7BQQIzsZgAiqOGXvVklIgAMiV0iucgf3rNBLjjeNEwNSTTG9F0CtQ+7JLwaE
wSEuAuRm+pRqi8BRnQ/GKUcCAwEAAQ==
-----END PUBLIC KEY-----
DEVPUBKEY
            );

            file_put_contents(
                $home.'/keys.tags.pub',
                <<<TAGSPUBKEY
-----BEGIN PUBLIC KEY-----
MIICIjANBgkqhkiG9w0BAQEFAAOCAg8AMIICCgKCAgEA0Vi/2K6apCVj76nCnCl2
MQUPdK+A9eqkYBacXo2wQBYmyVlXm2/n/ZsX6pCLYPQTHyr5jXbkQzBw8SKqPdlh
vA7NpbMeNCz7wP/AobvUXM8xQuXKbMDTY2uZ4O7sM+PfGbptKPBGLe8Z8d2sUnTO
bXtX6Lrj13wkRto7st/w/Yp33RHe9SlqkiiS4MsH1jBkcIkEHsRaveZzedUaxY0M
mba0uPhGUInpPzEHwrYqBBEtWvP97t2vtfx8I5qv28kh0Y6t+jnjL1Urid2iuQZf
noCMFIOu4vksK5HxJxxrN0GOmGmwVQjOOtxkwikNiotZGPR4KsVj8NnBrLX7oGuM
nQvGciiu+KoC2r3HDBrpDeBVdOWxDzT5R4iI0KoLzFh2pKqwbY+obNPS2bj+2dgJ
rV3V5Jjry42QOCBN3c88wU1PKftOLj2ECpewY6vnE478IipiEu7EAdK8Zwj2LmTr
RKQUSa9k7ggBkYZWAeO/2Ag0ey3g2bg7eqk+sHEq5ynIXd5lhv6tC5PBdHlWipDK
tl2IxiEnejnOmAzGVivE1YGduYBjN+mjxDVy8KGBrjnz1JPgAvgdwJ2dYw4Rsc/e
TzCFWGk/HM6a4f0IzBWbJ5ot0PIi4amk07IotBXDWwqDiQTwyuGCym5EqWQ2BD95
RGv89BPD+2DLnJysngsvVaUCAwEAAQ==
-----END PUBLIC KEY-----
TAGSPUBKEY
            );
        }

        $pubkeyid = openssl_pkey_get_public($sigFile);
        if (false === $pubkeyid) {
            throw new \RuntimeException('Failed loading the public key from '.$sigFile);
        }
        $algo = defined('OPENSSL_ALGO_SHA384') ? OPENSSL_ALGO_SHA384 : 'SHA384';
        if (!in_array('sha384', array_map('strtolower', openssl_get_md_methods()), true)) {
            throw new \RuntimeException('SHA384 is not supported by your openssl extension, could not verify the phar file integrity');
        }
        $signatureData = json_decode($signature, true);
        $signatureSha384 = base64_decode($signatureData['sha384'], true);
        if (false === $signatureSha384) {
            throw new \RuntimeException('Failed loading the phar signature from '.$sigSource.', got '.$signature);
        }
        $verified = 1 === openssl_verify((string) file_get_contents($pharPath), $signatureSha384, $pubkeyid, $algo);

        // PHP 8 automatically frees the key instance and deprecates the function
        if (\PHP_VERSION_ID < 80000) {
            // @phpstan-ignore function.deprecated
            openssl_free_key($pubkeyid);
        }

        if (!$verified) {
            throw new \RuntimeException('The phar signature did not match the file you downloaded, this means your public keys are outdated or that the phar file is corrupt/has been modified');
        }
    }

    /**
     * Warns when a path Composer trusts is owned by another user or writable by group/other users.
     *
     * Such a location could let another user tamper with files that Composer later trusts, e.g. a
     * rollback backup in data-dir or a public key in COMPOSER_HOME. The check is only performed where
     * POSIX functions are available (i.e. not on Windows) and is silently skipped otherwise.
     *
     * @return bool Whether a trust problem was found (and a warning emitted).
     */
    private function warnIfUntrustedDir(IOInterface $io, string $path, string $label): bool
    {
        if (!function_exists('posix_getpwuid') || !function_exists('posix_geteuid')) {
            return false;
        }

        $ownerId = @fileowner($path);
        $perms = @fileperms($path);
        if ($ownerId === false || $perms === false) {
            return false;
        }

        $untrusted = false;

        $composerUser = posix_getpwuid(posix_geteuid());
        $owner = posix_getpwuid($ownerId);
        if (is_array($composerUser) && is_array($owner) && $composerUser['name'] !== $owner['name']) {
            $io->writeError('<warning>You are running Composer as "'.$composerUser['name'].'", while "'.$path.'" ('.$label.') is owned by "'.$owner['name'].'"</warning>');
            $untrusted = true;
        }

        // group- or world-writable paths let other users tamper with files that Composer trusts there
        if (($perms & 0022) !== 0) {
            $io->writeError('<warning>The '.$label.' "'.$path.'" is writable by other users, which is a security risk as another user could tamper with the files Composer trusts there. Make sure it is only writable by the user running Composer.</warning>');
            $untrusted = true;
        }

        return $untrusted;
    }

    protected function cleanBackups(string $rollbackDir, ?string $except = null): void
    {
        $finder = $this->getOldInstallationFinder($rollbackDir);
        $io = $this->getIO();
        $fs = new Filesystem;

        foreach ($finder as $file) {
            if ($file->getBasename(self::OLD_INSTALL_EXT) === $except) {
                continue;
            }
            $file = (string) $file;
            $io->writeError('<info>Removing: '.$file.'</info>');
            $fs->remove($file);
        }
    }

    /**
     * Splits a backup version string (the basename without the -old.phar suffix) into its version part.
     *
     * Backup names are built as "<RELEASE_DATE ' :'->'_-'>-<version>" (see the update path), so the
     * prefix is the fixed-width date "YYYY-MM-DD_HH-MM-SS" followed by the version, which is either a
     * tag (may itself contain "-") or the first 7 characters of a snapshot/dev commit sha.
     *
     * @return array{0: string, 1: bool} The [version, isTag] pair. isTag is false for snapshot/dev
     *                                    backups (and unrecognized/legacy names), for which no signature
     *                                    is published and which therefore cannot be verified.
     */
    protected function parseBackupVersion(string $rollbackVersion): array
    {
        if (!Preg::isMatchStrictGroups('{^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}-(?<version>.+)$}', $rollbackVersion, $match)) {
            return [$rollbackVersion, false];
        }

        return [$match['version'], !Preg::isMatch('{^[0-9a-f]{7}$}', $match['version'])];
    }

    /**
     * Formats a PHP_VERSION_ID style integer (e.g. 70205) back into a human version string (e.g. "7.2.5").
     */
    private static function formatPhpVersionId(int $versionId): string
    {
        return sprintf('%d.%d.%d', intdiv($versionId, 10000), intdiv($versionId % 10000, 100), $versionId % 100);
    }

    protected function getLastBackupVersion(string $rollbackDir): ?string
    {
        $finder = $this->getOldInstallationFinder($rollbackDir);
        $finder->sortByName();
        $files = iterator_to_array($finder);

        if (count($files) > 0) {
            return end($files)->getBasename(self::OLD_INSTALL_EXT);
        }

        return null;
    }

    protected function getOldInstallationFinder(string $rollbackDir): Finder
    {
        return Finder::create()
            ->depth(0)
            ->files()
            ->name('*' . self::OLD_INSTALL_EXT)
            ->in($rollbackDir);
    }

    /**
     * getcomposer.org serves a brotli copy at <phar>.br with Content-Encoding: br, which curl
     * decodes if built with brotli support. It is ~25% smaller than the gzipped phar.
     */
    private function downloadBrotliCopy(IOInterface $io, HttpDownloader $httpDownloader, string $remoteFilename, string $tempFilename): bool
    {
        if (!HttpDownloader::isCurlEnabled() || !\defined('CURL_VERSION_BROTLI')) {
            return false;
        }
        $version = curl_version();
        if (!is_array($version) || (CURL_VERSION_BROTLI & $version['features']) === 0) {
            return false;
        }

        try {
            $httpDownloader->copy($remoteFilename.'.br', $tempFilename);
        } catch (TransportException $e) {
            $io->writeError('<warning>Could not download '.$remoteFilename.'.br ('.$e->getMessage().'), downloading the plain phar</warning>', true, IOInterface::VERBOSE);

            return false;
        }

        // a body curl did not decode (e.g. a proxy stripped the encoding) falls back to the plain phar
        $fh = @fopen($tempFilename, 'rb');
        $head = $fh !== false ? fread($fh, 18) : false;
        if ($fh !== false) {
            fclose($fh);
        }

        if ($head !== '#!/usr/bin/env php') {
            $io->writeError('<warning>'.$remoteFilename.'.br was not decoded, downloading the plain phar</warning>', true, IOInterface::VERBOSE);

            return false;
        }

        return true;
    }

    /**
     * Validates the downloaded/backup phar file
     *
     * @param string      $pharFile The downloaded or backup phar
     * @param null|string $error    Set by method on failure
     *
     * Code taken from getcomposer.org/installer. Any changes should be made
     * there and replicated here
     *
     * @throws \Exception
     * @return bool       If the operation succeeded
     */
    protected function validatePhar(string $pharFile, ?string &$error): bool
    {
        if ((bool) ini_get('phar.readonly')) {
            return true;
        }

        try {
            // Test the phar validity
            $phar = new Phar($pharFile);
            // Free the variable to unlock the file
            unset($phar);
            $result = true;
        } catch (\Exception $e) {
            if (!$e instanceof \UnexpectedValueException && !$e instanceof \PharException) {
                throw $e;
            }
            $error = $e->getMessage();
            $result = false;
        }

        return $result;
    }

    /**
     * Returns true if this is a non-admin Windows user account
     */
    protected function isWindowsNonAdminUser(): bool
    {
        if (!Platform::isWindows()) {
            return false;
        }

        // fltmc.exe manages filter drivers and errors without admin privileges
        exec('fltmc.exe filters', $output, $exitCode);

        return $exitCode !== 0;
    }

    /**
     * Invokes a UAC prompt to update composer.phar as an admin
     *
     * Uses either sudo.exe or VBScript to elevate and run cmd.exe move.
     *
     * @param  string $localFilename The composer.phar location
     * @param  string $newFilename   The downloaded or backup phar
     * @return bool   Whether composer.phar has been updated
     */
    protected function tryAsWindowsAdmin(string $localFilename, string $newFilename): bool
    {
        $io = $this->getIO();

        $io->writeError('<error>Unable to write "'.$localFilename.'". Access is denied.</error>');
        $helpMessage = 'Please run the self-update command as an Administrator.';
        $question = 'Complete this operation with Administrator privileges [<comment>Y,n</comment>]? ';

        if (!$io->askConfirmation($question, true)) {
            $io->writeError('<warning>Operation cancelled. '.$helpMessage.'</warning>');

            return false;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), '');
        if (false === $tmpFile) {
            $io->writeError('<error>Operation failed. '.$helpMessage.'</error>');

            return false;
        }

        exec('sudo config 2> NUL', $output, $exitCode);
        $usingSudo = $exitCode === 0;

        $script = $usingSudo ? $tmpFile.'.bat' : $tmpFile.'.vbs';
        rename($tmpFile, $script);

        $checksum = hash_file('sha256', $newFilename);

        // cmd's internal move is fussy about backslashes
        $source = str_replace('/', '\\', $newFilename);
        $destination = str_replace('/', '\\', $localFilename);

        if ($usingSudo) {
            $code = sprintf('move "%s" "%s"', $source, $destination);
        } else {
            $code = <<<EOT
Set UAC = CreateObject("Shell.Application")
UAC.ShellExecute "cmd.exe", "/c move /y ""$source"" ""$destination""", "", "runas", 0
EOT;
        }

        file_put_contents($script, $code);
        $command = $usingSudo ? sprintf('sudo "%s"', $script) : sprintf('"%s"', $script);
        exec($command);

        // Allow time for the operation to complete
        usleep(300000);
        @unlink($script);

        // see if the file was moved and is still accessible
        if ($result = Filesystem::isReadable($localFilename) && (hash_file('sha256', $localFilename) === $checksum)) {
            $io->writeError('<info>Operation succeeded.</info>');
        } else {
            $io->writeError('<error>Operation failed. '.$helpMessage.'</error>');
        }

        return $result;
    }
}
