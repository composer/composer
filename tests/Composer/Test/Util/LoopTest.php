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

namespace Composer\Test\Util;

use Composer\Config;
use Composer\Console\ProgramStatus;
use Composer\Downloader\TransportException;
use Composer\IO\BufferIO;
use Composer\IO\ConsoleIO;
use Composer\Test\TestCase;
use Composer\Test\Util\Http\LoopbackHttpServer;
use Composer\Util\Http\CurlDownloader;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use Composer\Util\LoopWaitCoordinator;
use Composer\Util\Platform;
use Composer\Util\ProcessExecutor;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

class LoopTest extends TestCase
{
    /** @dataProvider provideNonProgressStatuses */
    public function testProgressReportingDoesNotAbortAfterPluginChangesStatus(ProgramStatus $status): void
    {
        $originalSetting = Platform::getEnv('COMPOSER_TERMINAL_STATUS');
        Platform::putEnv('COMPOSER_TERMINAL_STATUS', '7501,9;4');
        try {
            $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
            $io = new ConsoleIO(new ArrayInput([]), $output, new HelperSet());
            $io->writeProgramStatus($status);
            $output->fetch();

            $downloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
            $downloader->method('countActiveJobs')->willReturnOnConsecutiveCalls(2, 1, 0);
            $loop = new Loop($downloader);
            $progress = new ProgressBar(new BufferedOutput());
            $loop->wait([], $progress, [$io, 'writeProgress']);
            $io->writeProgress(null);

            self::assertSame(2, $progress->getProgress());
            $written = $output->fetch();
            self::assertStringNotContainsString(':progress=', $written);
            self::assertStringEndsWith("\033]7501;state=".$status->getState().":app=composer\033\\", $written);
        } finally {
            if ($originalSetting === false) {
                Platform::clearEnv('COMPOSER_TERMINAL_STATUS');
            } else {
                Platform::putEnv('COMPOSER_TERMINAL_STATUS', $originalSetting);
            }
        }
    }

    public static function provideNonProgressStatuses(): array
    {
        return [[ProgramStatus::idle()], [ProgramStatus::done()], [ProgramStatus::error()], [ProgramStatus::clear()]];
    }

    public function testReportsProgressAndFinalCompletion(): void
    {
        $downloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $downloader->method('countActiveJobs')->willReturnOnConsecutiveCalls(3, 2, 0);
        $loop = new Loop($downloader);
        $percentages = [];
        $loop->wait([], new ProgressBar(new BufferedOutput()), static function (int $percent) use (&$percentages): void {
            $percentages[] = $percent;
        });
        self::assertSame(33, $percentages[0]);
        self::assertSame(100, $percentages[count($percentages) - 1]);
    }

    public function testDoesNotReportProgressWithoutProgressBar(): void
    {
        $downloader = $this->getMockBuilder(HttpDownloader::class)->disableOriginalConstructor()->getMock();
        $downloader->expects($this->once())->method('countActiveJobs')->willReturn(0);
        $loop = new Loop($downloader);
        $loop->wait([], null, static function (): void {
            self::fail('Progress is disabled');
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitDoesNotBusySpinDuringAsyncProcesses(): void
    {
        require_once __DIR__.'/../Fixtures/Util/UsleepProbe.php';

        $gateFile = tempnam(sys_get_temp_dir(), 'composer-loop-test-');
        if (false === $gateFile) {
            self::fail('Could not create temporary gate file');
        }

        try {
            $io = new BufferIO();
            $config = new Config(false);
            $httpDownloader = new HttpDownloader($io, $config);
            $processExecutor = new class($io, $gateFile) extends ProcessExecutor {
                /** @var string */
                private $gateFile;
                /** @var int */
                public $activePolls = 0;

                public function __construct(BufferIO $io, string $gateFile)
                {
                    parent::__construct($io);
                    $this->gateFile = $gateFile;
                }

                public function countActiveJobs($index = null): int
                {
                    $active = parent::countActiveJobs($index);
                    if ($active > 0) {
                        $this->activePolls++;
                        if ($this->activePolls === 20 && file_exists($this->gateFile)) {
                            @unlink($this->gateFile);
                        }
                    }

                    return $active;
                }
            };

            $loop = new Loop($httpDownloader, $processExecutor);
            $resolved = null;
            $promise = $processExecutor->executeAsync([
                \PHP_BINARY,
                '-r',
                '$deadline = microtime(true) + 10.0; while (file_exists($argv[1]) && microtime(true) < $deadline) { usleep(1000); }',
                $gateFile,
            ])->then(static function ($process) use (&$resolved): void {
                $resolved = $process;
            });

            $this->resetUtilUsleepProbe();
            $loop->wait([$promise]);

            self::assertNotNull($resolved);
            self::assertTrue($resolved->isSuccessful());
            self::assertGreaterThanOrEqual(20, $processExecutor->activePolls);
            self::assertSame(array_fill(0, $processExecutor->activePolls, 1000), $this->getUtilUsleepProbeCalls());
        } finally {
            if (file_exists($gateFile)) {
                @unlink($gateFile);
            }
        }
    }

    /**
     * @dataProvider provideWithProgressBar
     */
    public function testWaitDoesNotStallProcessesDuringSlowHttpRequest(bool $withProgress): void
    {
        LoopbackHttpServer::withEnvironment(function () use ($withProgress): void {
            [$loop, $http, $process] = $this->createHttpLoop();
            $server = new LoopbackHttpServer();
            $pending = true;
            $request = $http->add($server->url('/slow'), ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
            $settled = static function () use (&$pending): void {
                $pending = false;
            };
            $handledRequest = $request->then($settled, $settled);
            $this->awaitRequest($http, $server, 'HEAD /slow');

            $elapsed = null;
            $start = microtime(true);
            $child = $process->executeAsync([\PHP_BINARY, '-r', 'echo "ok";'])->then(static function ($child) use ($request, &$pending, &$elapsed, $start): void {
                self::assertTrue($child->isSuccessful());
                self::assertTrue($pending);
                $elapsed = microtime(true) - $start;
                $request->cancel();
            });
            $loop->wait([$handledRequest, $child], $withProgress ? new ProgressBar(new BufferedOutput()) : null);
            self::assertNotNull($elapsed);
            self::assertLessThan(2.5, $elapsed);
        });
    }

    /**
     * @return list<array{bool}>
     */
    public static function provideWithProgressBar(): array
    {
        return [[false], [true]];
    }

    /**
     * @param list<float> $expectedTimeouts
     * @dataProvider provideNestedProcessWork
     */
    public function testNestedPollRestoresSelectTimeoutAfterException(bool $outerActive, array $expectedTimeouts): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $io = new BufferIO();
        $config = new Config(false);
        $http = new HttpDownloader($io, $config);
        $outer = new ProcessExecutor($io);
        $inner = new ProcessExecutor($io);
        $active = $outerActive ? $outer : $inner;
        $active->enableAsync();
        $active->setMaxJobs(0);
        $active->executeAsync([\PHP_BINARY, '-r', 'exit(0);']);

        $curl = $this->getMockBuilder(CurlDownloader::class)->setConstructorArgs([$io, $config])->onlyMethods(['tick'])->getMock();
        $property = new \ReflectionProperty(HttpDownloader::class, 'curl');
        $getTimeout = new \ReflectionMethod(CurlDownloader::class, 'getSelectTimeout');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
            $getTimeout->setAccessible(true);
        }
        $property->setValue($http, $curl);

        $poll = 0;
        $timeouts = [];
        $failure = new \RuntimeException('Nested poll failed');
        $waitState = LoopWaitCoordinator::forDownloader($http);
        $curl->method('tick')->willReturnCallback(static function () use (&$poll, &$timeouts, $getTimeout, $curl, $http, $inner, $failure, $waitState): void {
            $timeouts[] = $getTimeout->invoke($curl);
            if (++$poll === 1) {
                try {
                    $waitState->countHttpJobs($http, $inner, 0);
                    self::fail('Expected nested poll to throw');
                } catch (\RuntimeException $e) {
                    self::assertSame($failure, $e);
                }
                $timeouts[] = $getTimeout->invoke($curl);
                $http->countActiveJobs();
            } elseif ($poll === 2) {
                throw $failure;
            }
        });

        $waitState->countHttpJobs($http, $outer, 0);
        $http->countActiveJobs();
        self::assertSame($expectedTimeouts, $timeouts);
        self::assertSame(5.0, $getTimeout->invoke($curl));
    }

    /** @return array<string, array{bool, list<float>}> */
    public static function provideNestedProcessWork(): array
    {
        return [
            'only outer process queued' => [true, [0.05, 0.05, 0.05, 0.05, 5.0]],
            'only inner process queued' => [false, [5.0, 0.05, 5.0, 5.0, 5.0]],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitPassesFiftyMsSelectTimeoutToCurlMultiSelectWhenProcessActive(): void
    {
        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';

        LoopbackHttpServer::withEnvironment(function (): void {
            [$loop, $http, $process] = $this->createHttpLoop();
            $server = new LoopbackHttpServer();
            foreach ([false, true] as $withProcess) {
                $promises = [$http->add($server->url('/slow'), ['http' => ['method' => 'HEAD', 'timeout' => 8]])];
                if ($withProcess) {
                    $promises[] = $process->executeAsync([\PHP_BINARY, '-r', 'usleep(200000);']);
                }
                $handled = [];
                foreach ($promises as $promise) {
                    $handled[] = $promise->then(null, static function (): void {
                    });
                }
                $this->resetCurlProbe(static function () use ($promises): int {
                    foreach ($promises as $promise) {
                        $promise->cancel();
                    }

                    return 0;
                });

                $loop->wait($handled);
                self::assertSame([$withProcess ? 0.05 : 5.0], $this->getCurlProbeSelectTimeouts());
            }
        });
    }

    public function testCompletedTransferDrainsBeforeSelectAndAppliesProcessCapToNextSelect(): void
    {
        LoopbackHttpServer::withEnvironment(function (): void {
            [$loop, $http, $process] = $this->createHttpLoop();
            $slow = new LoopbackHttpServer();
            $fast = new LoopbackHttpServer();
            $slowPending = true;
            $request = $http->add($slow->url('/slow'), ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
            $settled = static function () use (&$slowPending): void {
                $slowPending = false;
            };
            $slowDone = $request->then($settled, $settled);
            $fastRequest = $http->add($fast->url('/fast'));
            $this->awaitRequest($http, $slow, 'HEAD /slow');
            $this->awaitRequest($http, $fast, 'GET /fast');

            $start = microtime(true);
            $completed = [];
            $work = $fastRequest->then(static function () use (&$completed, &$slowPending, $start, $process) {
                self::assertTrue($slowPending);
                $completed['http'] = microtime(true) - $start;

                return $process->executeAsync([\PHP_BINARY, '-r', 'echo "ok";']);
            })->then(static function ($child) use (&$completed, &$slowPending, $start, $request): void {
                self::assertTrue($slowPending);
                self::assertTrue($child->isSuccessful());
                $completed['process'] = microtime(true) - $start;
                $request->cancel();
            });

            $fast->reply("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
            $loop->wait([$slowDone, $work]);
            self::assertSame(['http', 'process'], array_keys($completed));
            self::assertLessThan(2.5, $completed['http']);
            self::assertLessThan(2.5, $completed['process']);
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessStartedInsideHttpCallbackReceivesSelectTimeoutCapBeforeSelect(): void
    {
        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';

        LoopbackHttpServer::withEnvironment(function (): void {
            [$loop, $http, $process] = $this->createHttpLoop();
            $server = new LoopbackHttpServer();
            $request = $http->add($server->url('/slow'), ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
            $handled = $request->then(null, static function (): void {
            });
            $state = new \stdClass();
            $state->child = null;
            $state->execCalls = 0;
            $state->firstSelectAfter = null;
            $this->resetCurlProbe(
                static function () use ($request, $state): int {
                    $state->firstSelectAfter = $state->firstSelectAfter ?? $state->execCalls;
                    $request->cancel();
                    if (null !== $state->child) {
                        $state->child->cancel();
                    }

                    return 0;
                },
                static function ($mh, &$running) use ($process, $state): int {
                    $result = \curl_multi_exec($mh, $running);
                    if (++$state->execCalls === 1) {
                        $state->child = $process->executeAsync([\PHP_BINARY, '-r', 'usleep(200000);']);
                        $state->child->then(null, static function (): void {
                        });
                    }

                    return $result;
                }
            );

            self::assertFalse(LoopWaitCoordinator::hasActiveProcessJobs($process));
            try {
                $loop->wait([$handled]);
                self::assertNotNull($state->child);
                self::assertSame(1, $state->firstSelectAfter);
                self::assertSame([0.05], $this->getCurlProbeSelectTimeouts());
            } finally {
                if (null !== $state->child) {
                    $state->child->cancel();
                    $process->countActiveJobs();
                }
            }
        });
    }

    /**
     * @dataProvider provideWaitDrivers
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitDoesNotBusySpinWhenQueuedRequestWaitsForAbortedOriginHold(bool $waitWithLoop): void
    {
        require_once __DIR__.'/../Fixtures/Util/UsleepProbe.php';
        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';

        LoopbackHttpServer::withEnvironment(function () use ($waitWithLoop): void {
            $server = new LoopbackHttpServer();
            $http = new class(new BufferIO(), $this->getConfig(['secure-http' => false])) extends HttpDownloader {
                /** @var ?int */
                public $polls;

                public function countActiveJobs(?int $index = null): int
                {
                    if (null !== $this->polls) {
                        ++$this->polls;
                    }
                    $active = parent::countActiveJobs($index);
                    if (15 === $this->polls) {
                        $GLOBALS['__composer_curl_probe']['now'] = 1030.0;
                    } elseif (17 === $this->polls) {
                        throw new \RuntimeException('Queued request never started');
                    }

                    return $active;
                }
            };
            $loop = new Loop($http);
            $this->resetCurlProbe();
            $GLOBALS['__composer_curl_probe']['now'] = 1000.0;
            $first = $http->add($server->url('/first'));
            $first->then(null, static function (): void {
            });
            $this->awaitRequest($http, $server, 'GET /first');
            $server->reply("HTTP/1.1 429 Too Many Requests\r\nRetry-After: 30\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

            $curl = $this->getCurlDownloader($http);
            $deadline = microtime(true) + 5.0;
            do {
                $http->countActiveJobs();
            } while (0 === $curl->countDelayedJobs() && microtime(true) < $deadline);
            self::assertSame(1, $curl->countDelayedJobs());
            $first->cancel();
            self::assertSame(0, $curl->countDelayedJobs());

            $blockedAfterPolls = null;
            $queued = $http->add($server->url('/queued'), [
                'prevent_url_access_callable' => static function () use ($http, &$blockedAfterPolls): bool {
                    $blockedAfterPolls = $http->polls;

                    return true;
                },
            ]);
            $http->polls = 0;
            $this->resetUtilUsleepProbe();
            $caught = null;
            if ($waitWithLoop) {
                try {
                    $loop->wait([$queued]);
                } catch (TransportException $e) {
                    $caught = $e;
                }
            } else {
                $queued->then(null, static function (\Throwable $e) use (&$caught): void {
                    $caught = $e;
                });
                $http->wait();
            }

            self::assertInstanceOf(TransportException::class, $caught);
            self::assertSame(16, $http->polls);
            self::assertSame(16, $blockedAfterPolls);
            self::assertSame(array_fill(0, 15, 1000), $this->getUtilUsleepProbeCalls());
        });
    }

    /** @return array<string, array{bool}> */
    public static function provideWaitDrivers(): array
    {
        return ['Loop::wait' => [true], 'HttpDownloader::wait' => [false]];
    }

    public function testWaitContinuesWhenProcessCallbackEnqueuesHttpRequest(): void
    {
        LoopbackHttpServer::withEnvironment(function (): void {
            $io = new BufferIO();
            $server = new LoopbackHttpServer();
            $http = new class($io, $this->getConfig(['secure-http' => false])) extends HttpDownloader {
                /** @var LoopbackHttpServer */
                public $server;

                public function countActiveJobs(?int $index = null): int
                {
                    $active = parent::countActiveJobs($index);
                    if (null !== $this->server->readRequest()) {
                        $this->server->reply("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                    }

                    return $active;
                }
            };
            $http->server = $server;
            $process = new ProcessExecutor($io);
            $loop = new Loop($http, $process);
            $this->setSelectTimeout($http, 0.02);

            $results = [];
            $work = $process->executeAsync([\PHP_BINARY, '-r', 'echo "step1";'])
                ->then(static function ($child) use ($http, $server, &$results) {
                    $results[] = $child->getOutput();

                    return $http->add($server->url('/chained'), ['http' => ['timeout' => 8]]);
                })
                ->then(static function ($response) use ($process, &$results) {
                    $results[] = $response->getBody();

                    return $process->executeAsync([\PHP_BINARY, '-r', 'echo "step2";']);
                })
                ->then(static function ($child) use (&$results): void {
                    $results[] = $child->getOutput();
                });

            $loop->wait([$work]);
            self::assertSame(['step1', 'ok', 'step2'], $results);
            self::assertSame(0, $http->countActiveJobs());
            self::assertFalse(LoopWaitCoordinator::hasActiveProcessJobs($process));
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitSleepsWhenCurlMultiSelectReturnsMinusOne(): void
    {
        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';
        require_once __DIR__.'/../Fixtures/Util/UsleepProbe.php';

        LoopbackHttpServer::withEnvironment(function (): void {
            $server = new LoopbackHttpServer();
            $http = new HttpDownloader(new BufferIO(), $this->getConfig(['secure-http' => false]));
            $loop = new Loop($http);
            $request = $http->add($server->url('/slow'), ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
            $handled = $request->then(null, static function (): void {
            });

            $selectCalls = 0;
            $this->resetCurlProbe(static function () use ($request, &$selectCalls): int {
                if (++$selectCalls === 5) {
                    $request->cancel();
                }

                return -1;
            });
            $this->resetUtilUsleepProbe();
            $loop->wait([$handled]);

            self::assertSame(array_fill(0, 5, 5.0), $this->getCurlProbeSelectTimeouts());
            self::assertSame(array_fill(0, 5, 150), $this->getCurlProbeUsleepCalls());
            self::assertSame(array_fill(0, 4, 1000), $this->getUtilUsleepProbeCalls());
        });
    }

    public function testSubclassesCanDefineConflictingInternalMethodNames(): void
    {
        $methods = [
            ProcessExecutor::class => ['hasActiveJobs'],
            HttpDownloader::class => ['didLastTickWait', 'setMaxSelectTimeout', 'setSelectTimeoutCapResolver'],
            Loop::class => ['countHttpJobs'],
            CurlDownloader::class => [
                'didLastTickWait', 'setMaxSelectTimeout', 'setSelectTimeoutCapResolver', 'setHttpSelectTimeoutCapResolver',
                'processCompletedJobs', 'updateInFlightJobs', 'resolveMaxSelectTimeout', 'getDelayedOnlySleepUs',
                'didSelectWait', 'pruneExpiredRetryAfterOrigins',
            ],
        ];

        foreach ($methods as $class => $names) {
            foreach ($names as $name) {
                self::assertFalse(method_exists($class, $name), $class.'::'.$name);
            }
        }
    }

    private function resetUtilUsleepProbe(): void
    {
        $GLOBALS['__composer_util_usleep_probe'] = [
            'enabled' => true,
            'calls' => [],
        ];
    }

    /**
     * @return list<int>
     */
    private function getUtilUsleepProbeCalls(): array
    {
        return $GLOBALS['__composer_util_usleep_probe']['calls'];
    }

    private function resetCurlProbe(?callable $selectHandler = null, ?callable $execHandler = null): void
    {
        $GLOBALS['__composer_curl_probe'] = [
            'now' => null,
            'usleepCalls' => [],
            'selectTimeouts' => [],
            'execHandler' => $execHandler,
            'selectHandler' => $selectHandler,
            'passthroughUsleep' => false,
        ];
    }

    /**
     * @return list<float>
     */
    private function getCurlProbeSelectTimeouts(): array
    {
        return $GLOBALS['__composer_curl_probe']['selectTimeouts'];
    }

    /**
     * @return list<int>
     */
    private function getCurlProbeUsleepCalls(): array
    {
        return $GLOBALS['__composer_curl_probe']['usleepCalls'];
    }

    /** @return array{Loop, HttpDownloader, ProcessExecutor} */
    private function createHttpLoop(): array
    {
        $io = new BufferIO();
        $http = new HttpDownloader($io, $this->getConfig(['secure-http' => false]));
        $process = new ProcessExecutor($io);

        return [new Loop($http, $process), $http, $process];
    }

    private function getCurlDownloader(HttpDownloader $http): CurlDownloader
    {
        $property = new \ReflectionProperty(HttpDownloader::class, 'curl');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $curl = $property->getValue($http);
        self::assertInstanceOf(CurlDownloader::class, $curl);

        return $curl;
    }

    private function setSelectTimeout(HttpDownloader $http, float $timeout): float
    {
        $curl = $this->getCurlDownloader($http);
        $property = new \ReflectionProperty(CurlDownloader::class, 'selectTimeout');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $previous = (float) $property->getValue($curl);
        $property->setValue($curl, $timeout);

        return $previous;
    }

    private function awaitRequest(HttpDownloader $http, LoopbackHttpServer $server, string $requestLine): void
    {
        $previous = $this->setSelectTimeout($http, 0.01);
        try {
            $deadline = microtime(true) + 5.0;
            do {
                $http->countActiveJobs();
                $headers = $server->readRequest();
            } while (null === $headers && microtime(true) < $deadline);

            self::assertNotNull($headers, 'Timed out waiting for '.$requestLine);
            self::assertStringContainsString($requestLine, $headers);
        } finally {
            $this->setSelectTimeout($http, $previous);
        }
    }
}
