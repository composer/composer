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

    /**
     * @param HttpDownloader|CurlDownloader $downloader
     */
    public static function forDownloader($downloader): self
    {
        static $readers = [];
        // A subclass may declare its own private waitState.
        $class = $downloader instanceof CurlDownloader ? CurlDownloader::class : HttpDownloader::class;
        if (!isset($readers[$class])) {
            $readers[$class] = \Closure::bind(static function ($owner): LoopWaitCoordinator {
                if (null === $owner->waitState) {
                    $owner->waitState = new LoopWaitCoordinator();
                }

                return $owner->waitState;
            }, null, $class);
        }

        return $readers[$class]($downloader);
    }

    public static function hasActiveProcessJobs(ProcessExecutor $processExecutor): bool
    {
        static $hasActiveJobs;
        if (null === $hasActiveJobs) {
            $hasActiveJobs = \Closure::bind(static function (ProcessExecutor $executor): bool {
                foreach ($executor->jobs as $job) {
                    if ($job['status'] < ProcessExecutor::STATUS_COMPLETED) {
                        return true;
                    }
                }

                return false;
            }, null, ProcessExecutor::class);
        }

        return $hasActiveJobs($processExecutor);
    }

    public function countHttpJobs(HttpDownloader $httpDownloader, ?ProcessExecutor $processExecutor, int $lastProcessJobs): int
    {
        if (null === $processExecutor) {
            return $httpDownloader->countActiveJobs();
        }

        $previous = $this->hasPendingProcesses;
        $this->hasPendingProcesses = static function () use ($processExecutor, $lastProcessJobs, $previous): bool {
            return $lastProcessJobs > 0 || self::hasActiveProcessJobs($processExecutor) || (null !== $previous && $previous());
        };

        try {
            return $httpDownloader->countActiveJobs();
        } finally {
            $this->hasPendingProcesses = $previous;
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
}
