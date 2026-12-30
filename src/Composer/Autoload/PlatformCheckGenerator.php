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

namespace Composer\Autoload;

use Composer\Filter\PlatformRequirementFilter\IgnoreAllPlatformRequirementFilter;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterInterface;
use Composer\Package\PackageInterface;
use Composer\Pcre\Preg;
use Composer\Semver\Constraint\Bound;
use Composer\Semver\Constraint\ConstraintInterface;

/**
 * @internal
 */
final class PlatformCheckGenerator
{
    /** @var PlatformRequirementFilterInterface */
    private $platformRequirementFilter;

    public function __construct(PlatformRequirementFilterInterface $platformRequirementFilter)
    {
        $this->platformRequirementFilter = $platformRequirementFilter;
    }

    /**
     * @param array<int, array{0: PackageInterface, 1: string|null}> $packageMap
     * @param bool|'php-only' $checkPlatform
     * @param string[] $devPackageNames
     */
    public function generate(array $packageMap, $checkPlatform, array $devPackageNames): ?string
    {
        if (false === $checkPlatform || $this->platformRequirementFilter instanceof IgnoreAllPlatformRequirementFilter) {
            return null;
        }

        $lowestPhpVersion = Bound::zero();
        $requiredPhp64bit = false;
        $requiredExtensions = [];
        $extensionProviders = true === $checkPlatform ? $this->getExtensionProviders($packageMap) : [];

        foreach ($packageMap as [$package]) {
            // Skip dev dependencies as platform checks are a production safeguard
            if (in_array($package->getName(), $devPackageNames, true)) {
                continue;
            }

            foreach ($package->getRequires() as $link) {
                $target = $link->getTarget();

                if ($this->platformRequirementFilter->isIgnored($target)) {
                    continue;
                }

                if ('php' === $target || 'php-64bit' === $target) {
                    $requiredPhp64bit = $requiredPhp64bit || 'php-64bit' === $target;
                    $lowerBound = $link->getConstraint()->getLowerBound();

                    if ($lowerBound->compareTo($lowestPhpVersion, '>')) {
                        $lowestPhpVersion = $lowerBound;
                    }
                } elseif (true === $checkPlatform && Preg::isMatch('{^ext-(.+)$}iD', $target, $match)) {
                    $name = $match[1];

                    // Skip extension checks if they have a valid provider or replacer
                    if (!$this->isProvided($link->getConstraint(), $extensionProviders[$name] ?? [])) {
                        $extension = var_export('zend-opcache' === $name ? 'zend opcache' : $name, true);
                        $cliOnly = 'pcntl' === $name || 'readline' === $name;
                        $requiredExtensions[$extension] = ($cliOnly ? "PHP_SAPI !== 'cli' || " : '')."extension_loaded($extension)";
                    }
                }
            }
        }

        $phpChecks = $this->getPhpChecks($lowestPhpVersion, $requiredPhp64bit);
        ksort($requiredExtensions);

        return [] === $phpChecks && [] === $requiredExtensions ? null : $this->generatePlatformCheck($phpChecks, $requiredExtensions);
    }

    /**
     * @param array<int, array{0: PackageInterface, 1: string|null}> $packageMap
     * @return array<string, list<ConstraintInterface>>
     */
    private function getExtensionProviders(array $packageMap): array
    {
        $providers = [];

        foreach ($packageMap as [$package]) {
            foreach (array_merge($package->getReplaces(), $package->getProvides()) as $link) {
                if (Preg::isMatch('{^ext-(.+)$}iD', $link->getTarget(), $match)) {
                    $providers[$match[1]][] = $link->getConstraint();
                }
            }
        }

        return $providers;
    }

    /**
     * @param list<ConstraintInterface> $providers
     */
    private function isProvided(ConstraintInterface $requirement, array $providers): bool
    {
        foreach ($providers as $provided) {
            if ($provided->matches($requirement)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function getPhpChecks(Bound $lowestPhpVersion, bool $requiredPhp64bit): array
    {
        $phpChecks = [];

        if (!$lowestPhpVersion->isZero()) {
            $operator = $lowestPhpVersion->isInclusive() ? '>=' : '>';

            if ($lowestPhpVersion->isPositiveInfinity()) {
                $versionId = 99999;
                $displayVersion = '99999';
            } else {
                $version = str_replace('-', '.', $lowestPhpVersion->getVersion());
                $chunks = array_slice(explode('.', $version), 0, 3);
                $versionId = (int) $chunks[0] * 10000 + (int) $chunks[1] * 100 + (int) $chunks[2];
                $displayVersion = implode('.', $chunks);
            }

            $condition = '!(PHP_VERSION_ID '.$operator.' '.$versionId.')';
            $requiredPhpError = '"'.$operator.' '.$displayVersion.'"';
            $phpChecks[$condition] = "'Your Composer dependencies require a PHP version $requiredPhpError. You are running ' . PHP_VERSION . '.'";
        }

        if ($requiredPhp64bit) {
            $phpChecks['PHP_INT_SIZE !== 8'] = "'Your Composer dependencies require a 64-bit build of PHP.'";
        }

        return $phpChecks;
    }

    /**
     * @param array<string, string> $phpChecks Failure conditions mapped to error expressions
     * @param array<string, string> $requiredExtensions Extension names mapped to availability checks
     */
    private function generatePlatformCheck(array $phpChecks, array $requiredExtensions): string
    {
        if (1 === \count($phpChecks) && [] === $requiredExtensions) {
            $condition = key($phpChecks);
            $message = current($phpChecks);

            return "        if ($condition) {\n            self::reportPlatformIssues(array($message));\n        }\n\n";
        }

        $conditions = array_keys($phpChecks);
        $details = '';

        foreach ($phpChecks as $condition => $message) {
            $details .= "            if ($condition) {\n                \$issues[] = $message;\n            }\n";
        }

        foreach ($requiredExtensions as $extension => $condition) {
            $conditions[] = "!($condition)";
            $details .= "            $condition || \$missingExtensions[] = $extension;\n";
        }

        if ([] !== $requiredExtensions) {
            $details .= <<<'EXTENSIONS'
            if (isset($missingExtensions)) {
                $issues[] = 'Your Composer dependencies require the following PHP extensions to be installed: ' . implode(', ', $missingExtensions) . '.';
            }

EXTENSIONS;
        }

        // Keep all diagnostic work behind a condition OPcache can fold on compatible platforms
        $guard = implode("\n            || ", $conditions);

        return <<<PLATFORM_CHECK
        if ($guard) {
{$details}            self::reportPlatformIssues(\$issues);
        }


PLATFORM_CHECK;
    }

    public static function generateErrorHandler(): string
    {
        return <<<'PLATFORM_ERROR'

    private static function reportPlatformIssues($issues)
    {
        if (!headers_sent()) {
            header('HTTP/1.1 500 Internal Server Error');
        }
        if (!ini_get('display_errors')) {
            if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
                fwrite(STDERR, 'Composer detected issues in your platform:' . PHP_EOL.PHP_EOL . implode(PHP_EOL, $issues) . PHP_EOL.PHP_EOL);
            } elseif (!headers_sent()) {
                echo 'Composer detected issues in your platform:' . PHP_EOL.PHP_EOL . str_replace('You are running '.PHP_VERSION.'.', '', implode(PHP_EOL, $issues)) . PHP_EOL.PHP_EOL;
            }
        }
        throw new \RuntimeException(
            'Composer detected issues in your platform: ' . implode(' ', $issues)
        );
    }

PLATFORM_ERROR;
    }
}
