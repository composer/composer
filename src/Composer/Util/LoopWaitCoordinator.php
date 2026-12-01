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
    /** @var bool */
    public $lastSelectDeadlineWakeup = false;
    /** @var ?float */
    public $maxSelectTimeout = null;
    /** @var (callable(): ?float)|null */
    public $selectTimeoutCapResolver = null;
    /** @var (callable(): ?float)|null */
    public $httpSelectTimeoutCapResolver = null;

    /** @var array<string, \ReflectionProperty> */
    private static $properties = [];
    /** @var int|null */
    private static $processCompletedStatus = null;

    /**
     * @param self|null $state
     * @param-out self  $state
     */
    public static function ensureState(?self &$state): self
    {
        if (null === $state) {
            $state = new self();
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

    public static function didHttpDownloaderLastTickWait(HttpDownloader $httpDownloader): bool
    {
        $state = self::property(HttpDownloader::class, 'waitState')->getValue($httpDownloader);

        return $state instanceof self && $state->lastTickWaited;
    }

    public static function setHttpMaxSelectTimeout(HttpDownloader $httpDownloader, ?float $timeout): ?float
    {
        $state = self::httpState($httpDownloader);
        $previous = $state->maxSelectTimeout;
        $state->maxSelectTimeout = $timeout;

        return $previous;
    }

    /**
     * @param (callable(): ?float)|null $resolver
     * @return (callable(): ?float)|null
     */
    public static function setHttpSelectTimeoutCapResolver(HttpDownloader $httpDownloader, ?callable $resolver): ?callable
    {
        $state = self::httpState($httpDownloader);
        $previous = $state->selectTimeoutCapResolver;
        $state->selectTimeoutCapResolver = $resolver;

        return $previous;
    }

    public static function countHttpJobs(HttpDownloader $httpDownloader, ?ProcessExecutor $processExecutor, int $lastProcessJobs): int
    {
        if (null === $processExecutor) {
            return $httpDownloader->countActiveJobs();
        }

        $previousResolver = self::setHttpSelectTimeoutCapResolver($httpDownloader, null);
        try {
            self::setHttpSelectTimeoutCapResolver($httpDownloader, static function () use ($lastProcessJobs, $processExecutor, $previousResolver): ?float {
                $cap = null !== $previousResolver ? $previousResolver() : null;
                if ($lastProcessJobs > 0 || self::hasActiveProcessJobs($processExecutor)) {
                    $cap = (null === $cap || is_nan($cap)) ? self::PROCESS_POLL_SELECT_TIMEOUT : min($cap, self::PROCESS_POLL_SELECT_TIMEOUT);
                }

                return $cap;
            });

            return $httpDownloader->countActiveJobs();
        } finally {
            self::setHttpSelectTimeoutCapResolver($httpDownloader, $previousResolver);
        }
    }

    public static function didCurlDownloaderLastTickWait(CurlDownloader $curlDownloader): bool
    {
        $state = self::property(CurlDownloader::class, 'waitState')->getValue($curlDownloader);

        return $state instanceof self && $state->lastTickWaited;
    }

    public static function wasLastCurlSelectDeadlineWakeup(CurlDownloader $curlDownloader): bool
    {
        $state = self::property(CurlDownloader::class, 'waitState')->getValue($curlDownloader);

        return $state instanceof self && $state->lastSelectDeadlineWakeup;
    }

    public static function setCurlMaxSelectTimeout(CurlDownloader $curlDownloader, ?float $timeout): ?float
    {
        $state = self::curlState($curlDownloader);
        $previous = $state->maxSelectTimeout;
        $state->maxSelectTimeout = $timeout;

        return $previous;
    }

    /**
     * @param (callable(): ?float)|null $resolver
     * @return (callable(): ?float)|null
     */
    public static function setCurlSelectTimeoutCapResolver(CurlDownloader $curlDownloader, ?callable $resolver): ?callable
    {
        $state = self::curlState($curlDownloader);
        $previous = $state->selectTimeoutCapResolver;
        $state->selectTimeoutCapResolver = $resolver;

        return $previous;
    }

    /**
     * @param (callable(): ?float)|null $resolver
     * @return (callable(): ?float)|null
     */
    public static function setCurlHttpSelectTimeoutCapResolver(CurlDownloader $curlDownloader, ?callable $resolver): ?callable
    {
        $state = self::curlState($curlDownloader);
        $previous = $state->httpSelectTimeoutCapResolver;
        $state->httpSelectTimeoutCapResolver = $resolver;

        return $previous;
    }

    /**
     * @param (callable(): ?float)|null $selectTimeoutCapResolver
     */
    public static function tickCurlDownloader(CurlDownloader $curlDownloader, ?float $maxSelectTimeout, ?callable $selectTimeoutCapResolver): bool
    {
        $restoreMaxTimeout = false;
        $restoreResolver = false;
        $previousMaxTimeout = null;
        $previousResolver = null;

        try {
            if (null !== $maxSelectTimeout) {
                $previousMaxTimeout = self::setCurlMaxSelectTimeout($curlDownloader, $maxSelectTimeout);
                $restoreMaxTimeout = true;
                if (null !== $previousMaxTimeout && !is_nan($previousMaxTimeout) && (is_nan($maxSelectTimeout) || $previousMaxTimeout < $maxSelectTimeout)) {
                    self::setCurlMaxSelectTimeout($curlDownloader, $previousMaxTimeout);
                }
            }
            if (null !== $selectTimeoutCapResolver) {
                $previousResolver = self::setCurlHttpSelectTimeoutCapResolver($curlDownloader, $selectTimeoutCapResolver);
                $restoreResolver = true;
            }

            $curlDownloader->tick();

            return self::didCurlDownloaderLastTickWait($curlDownloader);
        } finally {
            if ($restoreMaxTimeout) {
                self::setCurlMaxSelectTimeout($curlDownloader, $previousMaxTimeout);
            }
            if ($restoreResolver) {
                self::setCurlHttpSelectTimeoutCapResolver($curlDownloader, $previousResolver);
            }
        }
    }

    /**
     * @param (callable(): ?float)|null $selectTimeoutCapResolver
     * @param (callable(): ?float)|null $httpSelectTimeoutCapResolver
     */
    public static function resolveMaxSelectTimeout(?float $maxSelectTimeout, ?callable $selectTimeoutCapResolver, ?callable $httpSelectTimeoutCapResolver): ?float
    {
        $cap = $maxSelectTimeout;
        foreach ([$selectTimeoutCapResolver, $httpSelectTimeoutCapResolver] as $resolver) {
            if (null === $resolver) {
                continue;
            }
            $resolved = $resolver();
            if (null !== $resolved && !is_nan($resolved)) {
                $cap = (null === $cap || is_nan($cap)) ? $resolved : min($cap, $resolved);
            }
        }

        return $cap;
    }

    public static function getDelayedOnlySleepUs(?float $maxSelectTimeout): int
    {
        if (null === $maxSelectTimeout || is_nan($maxSelectTimeout)) {
            return 10000;
        }

        $clampedSeconds = max(0.0, min($maxSelectTimeout, 0.01));

        return (int) ($clampedSeconds * 1000000);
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
     * @param array<string, array{statusCode: int, announced: bool, until: float}> $retryAfterOrigins
     * @param-out array<string, array{statusCode: int, announced: bool, until: float}> $retryAfterOrigins
     */
    public static function pruneExpiredRetryAfterOrigins(array &$retryAfterOrigins, float $now): void
    {
        foreach ($retryAfterOrigins as $origin => $retryAfterOrigin) {
            if ($retryAfterOrigin['until'] <= $now) {
                unset($retryAfterOrigins[$origin]);
            }
        }
    }

    private static function httpState(HttpDownloader $httpDownloader): self
    {
        $property = self::property(HttpDownloader::class, 'waitState');
        $state = $property->getValue($httpDownloader);
        if (!$state instanceof self) {
            $state = new self();
            $property->setValue($httpDownloader, $state);
        }

        return $state;
    }

    private static function curlState(CurlDownloader $curlDownloader): self
    {
        $property = self::property(CurlDownloader::class, 'waitState');
        $state = $property->getValue($curlDownloader);
        if (!$state instanceof self) {
            $state = new self();
            $property->setValue($curlDownloader, $state);
        }

        return $state;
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
