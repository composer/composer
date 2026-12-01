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

use Symfony\Component\Console\Helper\ProgressBar;
use React\Promise\PromiseInterface;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class Loop
{
    /** @var HttpDownloader */
    private $httpDownloader;
    /** @var ProcessExecutor|null */
    private $processExecutor;
    /** @var array<int, array<PromiseInterface<mixed>>> */
    private $currentPromises = [];
    /** @var int */
    private $waitIndex = 0;

    public function __construct(HttpDownloader $httpDownloader, ?ProcessExecutor $processExecutor = null)
    {
        $this->httpDownloader = $httpDownloader;
        $this->httpDownloader->enableAsync();

        $this->processExecutor = $processExecutor;
        if ($this->processExecutor) {
            $this->processExecutor->enableAsync();
        }
    }

    public function getHttpDownloader(): HttpDownloader
    {
        return $this->httpDownloader;
    }

    public function getProcessExecutor(): ?ProcessExecutor
    {
        return $this->processExecutor;
    }

    /**
     * @param array<PromiseInterface<mixed>> $promises
     * @param (callable(int): void)|null $onProgress
     */
    public function wait(array $promises, ?ProgressBar $progress = null, ?callable $onProgress = null): void
    {
        $uncaught = null;

        \React\Promise\all($promises)->then(
            static function (): void {
            },
            static function (\Throwable $e) use (&$uncaught): void {
                $uncaught = $e;
            }
        );

        // keep track of every group of promises that is waited on, so abortJobs can
        // cancel them all, even if wait() was called within a wait()
        $waitIndex = $this->waitIndex++;
        $this->currentPromises[$waitIndex] = $promises;

        try {
            $this->runJobs($progress, $onProgress);
        } finally {
            unset($this->currentPromises[$waitIndex]);
        }

        if (null !== $uncaught) {
            throw $uncaught;
        }
    }

    /**
     * @param (callable(int): void)|null $onProgress
     */
    private function runJobs(?ProgressBar $progress, ?callable $onProgress): void
    {
        $httpWaitState = LoopWaitCoordinator::forDownloader($this->httpDownloader);
        $lastProcessJobs = 0;
        if ($progress) {
            $totalJobs = LoopWaitCoordinator::countHttpJobs($this->httpDownloader, $this->processExecutor, $lastProcessJobs);
            if ($this->processExecutor) {
                $lastProcessJobs = $this->processExecutor->countActiveJobs();
                $totalJobs += $lastProcessJobs;
            }
            $progress->start($totalJobs);
        }

        $lastUpdate = 0;
        while (true) {
            $activeJobs = LoopWaitCoordinator::countHttpJobs($this->httpDownloader, $this->processExecutor, $lastProcessJobs);
            $httpWaited = $httpWaitState->lastTickWaited;

            if ($this->processExecutor) {
                $lastProcessJobs = $this->processExecutor->countActiveJobs();
                $activeJobs += $lastProcessJobs;

                if (0 === $activeJobs) {
                    // A process completion callback may have enqueued HTTP work after the HTTP check returned 0.
                    $activeJobs = LoopWaitCoordinator::countHttpJobs($this->httpDownloader, $this->processExecutor, 0);
                    if ($activeJobs > 0 || LoopWaitCoordinator::hasActiveProcessJobs($this->processExecutor)) {
                        continue;
                    }
                }
            }

            if ($progress && microtime(true) - $lastUpdate > 0.1) {
                $lastUpdate = microtime(true);
                $progress->setProgress($progress->getMaxSteps() - $activeJobs);
                if ($onProgress !== null && $progress->getMaxSteps() > 0) {
                    $onProgress((int) floor(100 * $progress->getProgress() / $progress->getMaxSteps()));
                }
            }

            if (!$activeJobs) {
                break;
            }

            if (!$httpWaited) {
                usleep(1000);
            }
        }

        // as we skip progress updates if they are too quick, make sure we do one last one here at 100%
        if ($progress) {
            $progress->finish();
            if ($onProgress !== null) {
                $onProgress(100);
            }
        }
    }

    public function abortJobs(): void
    {
        foreach ($this->currentPromises as $promiseGroup) {
            foreach ($promiseGroup as $promise) {
                // to support react/promise 2.x we wrap the promise in a resolve() call for safety
                \React\Promise\resolve($promise)->cancel();
            }
        }
    }
}
