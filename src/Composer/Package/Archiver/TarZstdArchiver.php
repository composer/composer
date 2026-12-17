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

namespace Composer\Package\Archiver;

use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Composer\Zstd\Archiver;
use Composer\Zstd\ExtractionException;

/**
 * Creates .tar.zst archives which the tar-zstd downloader extracts the same way on every platform
 *
 * Symlinks are archived as the files they point to, like the other archivers do.
 */
class TarZstdArchiver implements ArchiverInterface
{
    /** @var ?string */
    private $cacheDir;
    /** @var bool */
    private $caseSensitive = false;
    /** @var ?Archiver */
    private $archiver;

    /**
     * @param ?string $cacheDir Composer's cache dir, where the bundled binary writing the tar is copied when running from a phar
     */
    public function __construct(?string $cacheDir = null)
    {
        $this->cacheDir = $cacheDir;
    }

    /**
     * Set whether file names in a directory may differ only by case
     *
     * Such archives are refused by default, as these names are a single file on Windows and macOS
     * and the package would not be the same everywhere.
     *
     * @return $this
     */
    public function setCaseSensitive(bool $caseSensitive): self
    {
        $this->caseSensitive = $caseSensitive;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function archive(string $sources, string $target, string $format, array $excludes = [], bool $ignoreFilters = false): string
    {
        $fs = new Filesystem();
        $sourcesRealpath = realpath($sources);
        if (false === $sourcesRealpath) {
            throw new \RuntimeException(sprintf("Could not create archive '%s' from '%s': the source directory does not exist", $target, $sources));
        }
        $sources = $fs->normalizePath($sourcesRealpath);

        // composer/zstd archives a whole directory: the files to archive are copied to one
        $staging = sys_get_temp_dir().'/composer_archive'.bin2hex(random_bytes(8));
        // not ensureDirectoryExists(), which would accept a directory somebody else created
        if (!@mkdir($staging, 0700)) {
            throw new \RuntimeException(sprintf("Could not create archive '%s': the temporary directory %s could not be created", $target, $staging));
        }

        try {
            foreach (new ArchivableFilesFinder($sources, $excludes, $ignoreFilters) as $file) {
                $relativePath = $file->getRelativePathname();
                if (Platform::isWindows()) {
                    $relativePath = strtr($relativePath, '\\', '/');
                }
                $copy = $staging.'/'.$relativePath;
                if ($file->isDir()) {
                    $fs->ensureDirectoryExists($copy);
                    continue;
                }
                $fs->ensureDirectoryExists(dirname($copy));
                if (!copy($file->getPathname(), $copy)) {
                    throw new \RuntimeException(sprintf("Could not create archive '%s': %s could not be copied", $target, $relativePath));
                }
                // copy() does not keep the executable bit
                $perms = fileperms($file->getPathname());
                if (false !== $perms && ($perms & 0111) !== 0) {
                    chmod($copy, 0755);
                }
            }

            // like the other archivers, an existing archive is replaced
            if (file_exists($target) || is_link($target)) {
                unlink($target);
            }

            $this->getArchiver()->create($staging, $target, $this->caseSensitive);
        } catch (ExtractionException $e) {
            $message = $e->getMessage();
            if (!$this->caseSensitive && str_contains($message, 'differs only by case')) {
                $message .= ' (archives holding such files are not the same on every platform, use --case-sensitive to create one anyway)';
            }

            throw new \RuntimeException(sprintf("Could not create archive '%s' from '%s': %s", $target, $sources, $message), 0, $e);
        } finally {
            $fs->removeDirectory($staging);
        }

        return $target;
    }

    /**
     * @inheritDoc
     */
    public function supports(string $format, ?string $sourceType): bool
    {
        // compressing needs a zstd executable
        return 'tar.zst' === $format && $this->getArchiver()->canCompress();
    }

    private function getArchiver(): Archiver
    {
        if (null === $this->archiver) {
            $this->archiver = new Archiver($this->cacheDir);
        }

        return $this->archiver;
    }
}
