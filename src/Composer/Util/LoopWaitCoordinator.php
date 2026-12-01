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

use Composer\Util\Http\CurlDownloader;

/**
 * Coordinates wait/backoff state and dynamic curl select timeout caps across
 * Loop, HttpDownloader, CurlDownloader, and ProcessExecutor without adding
 * methods to those non-final classes.
 *
 * @internal
 */
final class LoopWaitCoordinator
{
    /**
     * Max seconds curl_multi_select may block while async processes are also active,
     * so process completion and progress reporting do not stall behind slow HTTP responses.
     */
    public const PROCESS_POLL_SELECT_TIMEOUT = 0.05;

    /** @var bool */
    public $lastTickWaited = false;
    /** @var (callable(): bool)|null */
    public $hasPendingProcesses = null;

    /** @var array<string, \ReflectionProperty> */
    private static $properties = [];
    /** @var int|null */
    private static $processCompletedStatus = null;

    /**
     * @param HttpDownloader|CurlDownloader $downloader
     */
    public static function forDownloader($downloader): self
    {
        $class = $downloader instanceof CurlDownloader ? CurlDownloader::class : HttpDownloader::class;
        $property = self::property($class, 'waitState');
        $state = $property->getValue($downloader);
        if (!$state instanceof self) {
            $state = new self();
            $property->setValue($downloader, $state);
        }

        return $state;
    }

    public static function hasActiveProcessJobs(ProcessExecutor $processExecutor): bool
    {
        if (null === self::$processCompletedStatus) {
            $constant = new \ReflectionClassConstant(ProcessExecutor::class, 'STATUS_COMPLETED');
            $value = $constant->getValue();
            assert(is_int($value));
            self::$processCompletedStatus = $value;
        }

        $jobs = self::property(ProcessExecutor::class, 'jobs')->getValue($processExecutor);
        if (!is_array($jobs)) {
            return false;
        }

        foreach ($jobs as $job) {
            if (is_array($job) && isset($job['status']) && $job['status'] < self::$processCompletedStatus) {
                return true;
            }
        }

        return false;
    }

    public static function countHttpJobs(HttpDownloader $httpDownloader, ?ProcessExecutor $processExecutor, int $lastProcessJobs): int
    {
        if (null === $processExecutor) {
            return $httpDownloader->countActiveJobs();
        }

        $state = self::forDownloader($httpDownloader);
        $previous = $state->hasPendingProcesses;
        $state->hasPendingProcesses = static function () use ($processExecutor, $lastProcessJobs, $previous): bool {
            return $lastProcessJobs > 0 || self::hasActiveProcessJobs($processExecutor) || (null !== $previous && $previous());
        };

        try {
            return $httpDownloader->countActiveJobs();
        } finally {
            $state->hasPendingProcesses = $previous;
        }
    }

    public static function didSelectWait(int $selectResult, float $timeout, float $elapsed, bool $deadlineWakeup = false): bool
    {
        if ($selectResult > 0 || $deadlineWakeup) {
            return true;
        }

        // PHP's curl_multi_select() truncates timeouts to integer milliseconds, so persistent caps below 1ms
        // must not suppress the caller's 1ms backoff even when select returns 0 or -1.
        // A non-deadline -1 also only triggers a 150us fallback sleep here, so let callers apply 1ms backoff.
        if (-1 === $selectResult || $timeout < 0.001) {
            return false;
        }

        return $elapsed >= 0.001;
    }

    /**
     * @param class-string $class
     */
    private static function property(string $class, string $name): \ReflectionProperty
    {
        $key = $class.'::'.$name;
        if (!isset(self::$properties[$key])) {
            $property = new \ReflectionProperty($class, $name);
            if (\PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            self::$properties[$key] = $property;
        }

        return self::$properties[$key];
    }
}
