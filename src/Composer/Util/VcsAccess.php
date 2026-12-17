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

use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Repository\Vcs\FossilDriver;
use Composer\Repository\Vcs\GitDriver;
use Composer\Repository\Vcs\HgDriver;
use Composer\Repository\Vcs\PerforceDriver;
use Composer\Repository\Vcs\SvnDriver;

/**
 * Decides which version control systems may be used, based on the allow-vcs config option
 *
 * @internal
 */
final class VcsAccess
{
    /** Types which have to be enabled explicitly, using them without doing so is deprecated */
    public const OPT_IN_TYPES = ['hg', 'svn', 'fossil', 'perforce'];

    private const DRIVERS = [
        GitDriver::class => 'git',
        HgDriver::class => 'hg',
        SvnDriver::class => 'svn',
        FossilDriver::class => 'fossil',
        PerforceDriver::class => 'perforce',
    ];

    /** @var array<string, true> */
    private static $warned = [];

    public static function isAllowed(Config $config, string $type): bool
    {
        if (Platform::isSafeMode()) {
            return false;
        }

        $allowed = self::getConfigured($config);

        // types which are not configured are still allowed for now, see warnIfNotEnabledExplicitly
        return !array_key_exists($type, $allowed) || true === $allowed[$type];
    }

    /**
     * To be called right before a version control system is used
     *
     * @throws \RuntimeException if the type is disabled
     */
    public static function assertAllowed(IOInterface $io, Config $config, string $type): void
    {
        if (!self::isAllowed($config, $type)) {
            throw new \RuntimeException(self::getDisabledMessage($type));
        }

        self::warnIfNotEnabledExplicitly($io, $config, $type);
    }

    public static function warnIfNotEnabledExplicitly(IOInterface $io, Config $config, string $type): void
    {
        if (isset(self::$warned[$type]) || !in_array($type, self::OPT_IN_TYPES, true) || array_key_exists($type, self::getConfigured($config))) {
            return;
        }

        self::$warned[$type] = true;
        $io->writeError('<warning>Using '.$type.' without enabling it is deprecated and will stop working in Composer 2.13. Run "composer config allow-vcs.'.$type.' true" to keep using it, see https://getcomposer.org/doc/06-config.md#allow-vcs</warning>');
    }

    /**
     * @return array<string, mixed>
     */
    private static function getConfigured(Config $config): array
    {
        $allowed = $config->get('allow-vcs');

        return is_array($allowed) ? $allowed : [];
    }

    public static function getDisabledMessage(string $type): string
    {
        if (Platform::isSafeMode()) {
            return 'The use of '.$type.' is disabled in safe mode (--safe option or COMPOSER_SAFE_MODE env var).';
        }

        return 'The use of '.$type.' is disabled by the allow-vcs config option, run "composer config allow-vcs.'.$type.' true" to enable it.';
    }

    /**
     * @param class-string $driverClass
     * @return string|null The type of the version control system which the driver executes, null if it does not execute any
     */
    public static function getDriverType(string $driverClass): ?string
    {
        foreach (self::DRIVERS as $class => $type) {
            if (is_a($driverClass, $class, true)) {
                return $type;
            }
        }

        return null;
    }
}
