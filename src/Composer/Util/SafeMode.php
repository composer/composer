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

namespace Composer\Util;

use Composer\Pcre\Preg;

/**
 * Restrictions applied to what a project can make Composer do in safe mode
 *
 * @internal
 * @see Platform::isSafeMode
 */
final class SafeMode
{
    public const HINT = 'safe mode (--safe option or COMPOSER_SAFE_MODE env var)';

    /**
     * Config options a project may set in safe mode, anything else has to come from the global config
     */
    public const PROJECT_CONFIG_KEYS = [
        'allow-missing-requirements',
        'allow-plugins',
        'apcu-autoloader',
        'archive-format',
        'audit',
        'autoloader-suffix',
        'bin-compat',
        'bin-dir',
        'bump-after-update',
        'classmap-authoritative',
        'discard-changes',
        'lock',
        'notify-on-install',
        'optimize-autoloader',
        'platform',
        'platform-check',
        'policy',
        'preferred-install',
        'prepend-autoloader',
        'process-timeout',
        'sort-packages',
        'source-fallback',
        'strict-psr-autoloader',
        'update-with-minimal-changes',
        'use-include-path',
        'vendor-dir',
    ];

    /**
     * Checks where a possibly not yet existing path is located once symlinks are resolved
     */
    public static function isInsideDirectory(string $path, string $directory): bool
    {
        $fs = new Filesystem();
        $path = $fs->normalizePath($path);
        $directory = realpath($directory);
        if (false === $directory) {
            return false;
        }

        $suffix = '';
        while (!file_exists($path) && !is_link($path)) {
            $parent = dirname($path);
            if ($parent === $path) {
                return false;
            }
            $suffix = '/'.basename($path).$suffix;
            $path = $parent;
        }

        $path = realpath($path);
        if (false === $path) {
            return false;
        }

        return str_starts_with($fs->normalizePath($path.$suffix).'/', rtrim($fs->normalizePath($directory), '/').'/');
    }

    /**
     * @param string $description What the path is, to start the error message with
     *
     * @throws \RuntimeException in safe mode, if the path is outside of the current working directory
     */
    public static function assertInsideProject(string $path, string $description): void
    {
        if (Platform::isSafeMode() && !self::isInsideDirectory($path, Platform::getCwd())) {
            throw new \RuntimeException($description.' ('.$path.') is outside of the project directory, which is not allowed in '.self::HINT.'.');
        }
    }

    /**
     * To be called for URLs which are not http(s) ones
     *
     * @throws \RuntimeException in safe mode, unless it is a local file inside of the current working directory
     */
    public static function assertLocalUrlAllowed(string $url): void
    {
        if (!Platform::isSafeMode()) {
            return;
        }

        $path = Preg::replace('{^file://}i', '', $url);
        if (Preg::isMatch('{^[a-z][a-z0-9+.-]+://}i', $path)) {
            throw new \RuntimeException('The URL '.Url::sanitize($url).' can not be used in '.self::HINT.', only http(s) URLs and files inside of the project directory are allowed.');
        }

        // file:///C:/path
        if (Preg::isMatch('{^/[a-z]:[\\\\/]}i', $path)) {
            $path = substr($path, 1);
        }

        self::assertInsideProject($path, 'The file');
    }
}
