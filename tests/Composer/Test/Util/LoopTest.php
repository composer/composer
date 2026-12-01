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
use Composer\Util\Http\CurlDownloader;
use Composer\Util\Http\ProxyManager;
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
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped('Could not open a local socket: '.$errstr);
        }

        $this->withLoopbackProxyBypass(function () use ($server, $withProgress): void {
            $this->withServerEnv(['COMPOSER_HTTP_STALL_TIMEOUT' => '0'], static function () use ($server, $withProgress): void {
                $client = null;
                try {
                    $io = new BufferIO();
                    $config = new Config(false);
                    $config->merge(['config' => ['secure-http' => false]]);
                    $httpDownloader = new HttpDownloader($io, $config);
                    $processExecutor = new ProcessExecutor($io);
                    $loop = new Loop($httpDownloader, $processExecutor);

                    $state = new \stdClass();
                    $state->httpSettled = false;
                    $url = 'http://'.stream_socket_get_name($server, false).'/slow';
                    // HEAD is never retried and the 8s timeout prevents a 20-minute hang if a callback fails
                    $httpPromise = $httpDownloader->add($url, ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
                    $httpHandled = $httpPromise->then(static function () use ($state): void {
                        $state->httpSettled = true;
                    }, static function () use ($state): void {
                        $state->httpSettled = true;
                    });

                    // advance curl until complete HTTP request headers are received and curl is waiting for TTFB
                    $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
                    if (\PHP_VERSION_ID < 80100) {
                        $curlProperty->setAccessible(true);
                    }
                    $curl = $curlProperty->getValue($httpDownloader);
                    self::assertInstanceOf(CurlDownloader::class, $curl);
                    $selectTimeoutProp = new \ReflectionProperty(CurlDownloader::class, 'selectTimeout');
                    if (\PHP_VERSION_ID < 80100) {
                        $selectTimeoutProp->setAccessible(true);
                    }
                    $selectTimeoutProp->setValue($curl, 0.01);

                    $requestData = '';
                    $handshakeDeadline = microtime(true) + 5.0;
                    while (false === strpos($requestData, "\r\n\r\n") && microtime(true) < $handshakeDeadline) {
                        $httpDownloader->countActiveJobs();
                        if (null === $client) {
                            $accepted = @stream_socket_accept($server, 0);
                            if (false !== $accepted) {
                                stream_set_blocking($accepted, false);
                                $client = $accepted;
                            }
                        }
                        if (null !== $client) {
                            $chunk = stream_get_contents($client, 4096);
                            if (false !== $chunk && $chunk !== '') {
                                $requestData .= $chunk;
                            }
                        }
                    }
                    self::assertStringContainsString('HEAD /slow', $requestData);
                    self::assertStringContainsString("\r\n\r\n", $requestData);
                    self::assertFalse($state->httpSettled);

                    // restore the production 5s select timeout before exercising Loop::wait()
                    $selectTimeoutProp->setValue($curl, 5.0);

                    $processFinishedAt = null;
                    $httpWasPendingAtCompletion = null;
                    $processSucceeded = false;
                    $start = microtime(true);
                    $processPromise = $processExecutor->executeAsync([\PHP_BINARY, '-r', 'echo "ok";'])->then(static function ($process) use ($httpPromise, $state, &$processFinishedAt, &$httpWasPendingAtCompletion, &$processSucceeded): void {
                        $processFinishedAt = microtime(true);
                        $httpWasPendingAtCompletion = !(bool) $state->httpSettled;
                        $processSucceeded = $process->isSuccessful();
                        $httpPromise->cancel();
                    });

                    $progress = $withProgress ? new ProgressBar(new BufferedOutput()) : null;
                    $loop->wait([$httpHandled, $processPromise], $progress);

                    self::assertNotNull($processFinishedAt);
                    self::assertTrue($processSucceeded);
                    self::assertTrue($httpWasPendingAtCompletion);
                    self::assertLessThan(
                        2.5,
                        $processFinishedAt - $start,
                        sprintf('Async process was stalled for %.3fs behind slow HTTP select timeout', $processFinishedAt - $start)
                    );
                } finally {
                    if (is_resource($client)) {
                        fclose($client);
                    }
                    fclose($server);
                }
            });
        });
    }

    /**
     * @return list<array{bool}>
     */
    public static function provideWithProgressBar(): array
    {
        return [[false], [true]];
    }

    public function testCountHttpJobsCapsSelectTimeoutPreservesTighterCapAndRestoresOnException(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $io = new BufferIO();
        $config = new Config(false);

        $getSelectTimeout = new \ReflectionMethod(CurlDownloader::class, 'getSelectTimeout');
        if (\PHP_VERSION_ID < 80100) {
            $getSelectTimeout->setAccessible(true);
        }
        $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
        if (\PHP_VERSION_ID < 80100) {
            $curlProperty->setAccessible(true);
        }

        $cases = [
            ['activeProcesses' => false, 'curlStatic' => null, 'curlResolver' => null, 'httpStatic' => null, 'httpResolver' => null, 'throwInResolver' => false, 'expected' => 5.0],
            ['activeProcesses' => true, 'curlStatic' => null, 'curlResolver' => null, 'httpStatic' => null, 'httpResolver' => null, 'throwInResolver' => false, 'expected' => 0.05],
            ['activeProcesses' => true, 'curlStatic' => 0.03, 'curlResolver' => 0.04, 'httpStatic' => 0.01, 'httpResolver' => 0.02, 'throwInResolver' => false, 'expected' => 0.01],
            ['activeProcesses' => true, 'curlStatic' => 0.04, 'curlResolver' => 0.008, 'httpStatic' => 0.02, 'httpResolver' => 0.03, 'throwInResolver' => false, 'expected' => 0.008],
            ['activeProcesses' => true, 'curlStatic' => 0.04, 'curlResolver' => 0.03, 'httpStatic' => 0.02, 'httpResolver' => 0.012, 'throwInResolver' => false, 'expected' => 0.012],
            ['activeProcesses' => true, 'curlStatic' => 0.006, 'curlResolver' => 0.03, 'httpStatic' => 0.02, 'httpResolver' => 0.015, 'throwInResolver' => false, 'expected' => 0.006],
            ['activeProcesses' => true, 'curlStatic' => 0.03, 'curlResolver' => 0.04, 'httpStatic' => 0.02, 'httpResolver' => 0.015, 'throwInResolver' => true, 'expected' => null],
        ];

        foreach ($cases as $case) {
            $processExecutor = new ProcessExecutor($io);
            $httpDownloader = new HttpDownloader($io, $config);
            $loop = new Loop($httpDownloader, $processExecutor);
            if ($case['activeProcesses']) {
                $processExecutor->setMaxJobs(0);
                $processExecutor->executeAsync(['echo', 'queued']);
            }

            $curl = new class($io, $config, $getSelectTimeout) extends CurlDownloader {
                /** @var \ReflectionMethod */
                private $getSelectTimeout;
                /** @var ?float */
                public $observedTimeout = null;

                public function __construct(BufferIO $io, Config $config, \ReflectionMethod $getSelectTimeout)
                {
                    parent::__construct($io, $config);
                    $this->getSelectTimeout = $getSelectTimeout;
                }

                public function tick(): void
                {
                    $timeout = $this->getSelectTimeout->invoke($this);
                    $this->observedTimeout = is_float($timeout) ? $timeout : null;

                    throw new \RuntimeException('Simulated HTTP poll failure');
                }
            };
            $curlProperty->setValue($httpDownloader, $curl);

            $curlResolver = null;
            if (null !== $case['curlStatic']) {
                LoopWaitCoordinator::setCurlMaxSelectTimeout($curl, $case['curlStatic']);
            }
            if (null !== $case['curlResolver']) {
                $cap = $case['curlResolver'];
                $curlResolver = static function () use ($cap): float {
                    return $cap;
                };
                LoopWaitCoordinator::setCurlSelectTimeoutCapResolver($curl, $curlResolver);
            }

            $httpResolver = null;
            if (null !== $case['httpStatic']) {
                LoopWaitCoordinator::setHttpMaxSelectTimeout($httpDownloader, $case['httpStatic']);
            }
            if (null !== $case['httpResolver']) {
                $cap = $case['httpResolver'];
                if ($case['throwInResolver']) {
                    $httpResolver = static function (): ?float {
                        throw new \RuntimeException('Resolver failed');
                    };
                } else {
                    $httpResolver = static function () use ($cap): float {
                        return $cap;
                    };
                }
                LoopWaitCoordinator::setHttpSelectTimeoutCapResolver($httpDownloader, $httpResolver);
            }

            $caught = null;
            try {
                $loop->wait([]);
            } catch (\RuntimeException $e) {
                $caught = $e;
            }

            self::assertInstanceOf(\RuntimeException::class, $caught);
            self::assertSame($case['throwInResolver'] ? 'Resolver failed' : 'Simulated HTTP poll failure', $caught->getMessage());
            self::assertSame($case['expected'], $curl->observedTimeout);
            self::assertSame($case['curlStatic'], LoopWaitCoordinator::setCurlMaxSelectTimeout($curl, null));
            self::assertSame($curlResolver, LoopWaitCoordinator::setCurlSelectTimeoutCapResolver($curl, null));
            self::assertNull(LoopWaitCoordinator::setCurlHttpSelectTimeoutCapResolver($curl, null));
            self::assertSame($case['httpStatic'], LoopWaitCoordinator::setHttpMaxSelectTimeout($httpDownloader, null));
            self::assertSame($httpResolver, LoopWaitCoordinator::setHttpSelectTimeoutCapResolver($httpDownloader, null));
            self::assertSame(5.0, $getSelectTimeout->invoke($curl));
        }
    }

    public function testNestedWaitInvokesHttpSelectTimeoutCapResolverOncePerCalculation(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $io = new BufferIO();
        $config = new Config(false);
        $httpDownloader = new HttpDownloader($io, $config);

        $getSelectTimeout = new \ReflectionMethod(CurlDownloader::class, 'getSelectTimeout');
        if (\PHP_VERSION_ID < 80100) {
            $getSelectTimeout->setAccessible(true);
        }
        $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
        if (\PHP_VERSION_ID < 80100) {
            $curlProperty->setAccessible(true);
        }

        $curl = new class($io, $config, $httpDownloader, $getSelectTimeout) extends CurlDownloader {
            /** @var HttpDownloader */
            private $httpDownloader;
            /** @var \ReflectionMethod */
            private $getSelectTimeout;
            /** @var int */
            private $depth = 0;
            /** @var ?float */
            public $innerObservedTimeout = null;
            /** @var ?float */
            public $outerObservedTimeout = null;

            public function __construct(BufferIO $io, Config $config, HttpDownloader $httpDownloader, \ReflectionMethod $getSelectTimeout)
            {
                parent::__construct($io, $config);
                $this->httpDownloader = $httpDownloader;
                $this->getSelectTimeout = $getSelectTimeout;
            }

            public function tick(): void
            {
                $this->depth++;
                if ($this->depth === 1) {
                    $this->httpDownloader->countActiveJobs();
                    // after the nested poll unwinds, the outer poll's HTTP resolver slot must still be active
                    $timeout = $this->getSelectTimeout->invoke($this);
                    $this->outerObservedTimeout = is_float($timeout) ? $timeout : null;

                    return;
                }

                $timeout = $this->getSelectTimeout->invoke($this);
                $this->innerObservedTimeout = is_float($timeout) ? $timeout : null;
            }
        };
        $curlProperty->setValue($httpDownloader, $curl);

        $invocations = 0;
        $resolver = static function () use (&$invocations): float {
            $invocations++;

            return 0.03;
        };
        LoopWaitCoordinator::setHttpSelectTimeoutCapResolver($httpDownloader, $resolver);

        $httpDownloader->countActiveJobs();

        self::assertSame(0.03, $curl->innerObservedTimeout);
        self::assertSame(0.03, $curl->outerObservedTimeout);
        self::assertSame(2, $invocations);
        self::assertSame($resolver, LoopWaitCoordinator::setHttpSelectTimeoutCapResolver($httpDownloader, null));
        self::assertNull(LoopWaitCoordinator::setCurlHttpSelectTimeoutCapResolver($curl, null));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitPassesFiftyMsSelectTimeoutToCurlMultiSelectWhenProcessActive(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';

        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped('Could not open a local socket: '.$errstr);
        }

        $this->withLoopbackProxyBypass(function () use ($server): void {
            $io = new BufferIO();
            $config = new Config(false);
            $config->merge(['config' => ['secure-http' => false]]);
            $httpDownloader = new HttpDownloader($io, $config);
            $processExecutor = new ProcessExecutor($io);
            $loop = new Loop($httpDownloader, $processExecutor);

            try {
                // with 0 active processes, Loop must keep the default 5.0s select timeout (no unconditional 0.05s cap)
                $idleHttpPromise = $httpDownloader->add('http://'.stream_socket_get_name($server, false).'/idle', ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
                $idleHttpHandled = $idleHttpPromise->then(static function (): void {
                }, static function (): void {
                });
                $this->resetCurlProbe(static function () use ($idleHttpPromise): int {
                    $idleHttpPromise->cancel();

                    return 0;
                });
                self::assertFalse(LoopWaitCoordinator::hasActiveProcessJobs($processExecutor));
                $loop->wait([$idleHttpHandled]);
                self::assertSame([5.0], $this->getCurlProbeSelectTimeouts());

                // with an active process, Loop must cap curl_multi_select() to 0.05s
                $httpPromise = $httpDownloader->add('http://'.stream_socket_get_name($server, false).'/slow', ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
                $httpHandled = $httpPromise->then(static function (): void {
                }, static function (): void {
                });
                $procPromise = $processExecutor->executeAsync([\PHP_BINARY, '-r', 'usleep(200000);']);
                $procHandled = $procPromise->then(static function (): void {
                }, static function (): void {
                });

                $this->resetCurlProbe(static function () use ($httpPromise, $procPromise): int {
                    $httpPromise->cancel();
                    $procPromise->cancel();

                    return 0;
                });

                $loop->wait([$httpHandled, $procHandled]);
                self::assertSame([0.05], $this->getCurlProbeSelectTimeouts());
            } finally {
                fclose($server);
            }
        });
    }

    public function testCompletedTransferDrainsBeforeSelectAndAppliesProcessCapToNextSelect(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $slowServer = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $slowServer) {
            self::markTestSkipped('Could not open slow local socket: '.$errstr);
        }
        $fastServer = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $fastServer) {
            fclose($slowServer);
            self::markTestSkipped('Could not open fast local socket: '.$errstr);
        }

        $this->withLoopbackProxyBypass(function () use ($slowServer, $fastServer): void {
            $this->withServerEnv(['COMPOSER_HTTP_STALL_TIMEOUT' => '0', 'COMPOSER_MAX_PARALLEL_HTTP' => '2'], static function () use ($slowServer, $fastServer): void {
                $slowClient = null;
                $fastClient = null;
                try {
                    $io = new BufferIO();
                    $config = new Config(false);
                    $config->merge(['config' => ['secure-http' => false]]);
                    $httpDownloader = new HttpDownloader($io, $config);
                    $processExecutor = new ProcessExecutor($io);
                    $loop = new Loop($httpDownloader, $processExecutor);

                    $slowSettled = false;
                    // HEAD is never retried and the 8s timeout bounds any unexpected failure
                    $slowPromise = $httpDownloader->add('http://'.stream_socket_get_name($slowServer, false).'/slow', ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
                    $slowHandled = $slowPromise->then(static function () use (&$slowSettled): void {
                        $slowSettled = true;
                    }, static function () use (&$slowSettled): void {
                        $slowSettled = true;
                    });

                    $fastCompletedAt = null;
                    $processFinishedAt = null;
                    $processSucceeded = false;
                    $slowPendingOnFastComplete = null;
                    $slowPendingOnProcessComplete = null;
                    $fastPromise = $httpDownloader->add('http://'.stream_socket_get_name($fastServer, false).'/fast');
                    $fastHandled = $fastPromise->then(static function () use ($processExecutor, $slowPromise, &$slowSettled, &$fastCompletedAt, &$processFinishedAt, &$processSucceeded, &$slowPendingOnFastComplete, &$slowPendingOnProcessComplete): void {
                        $fastCompletedAt = microtime(true);
                        $slowPendingOnFastComplete = !$slowSettled;
                        $processExecutor->executeAsync([\PHP_BINARY, '-r', 'echo "ok";'])->then(static function ($process) use ($slowPromise, &$slowSettled, &$processFinishedAt, &$processSucceeded, &$slowPendingOnProcessComplete): void {
                            $processFinishedAt = microtime(true);
                            $processSucceeded = $process->isSuccessful();
                            $slowPendingOnProcessComplete = !$slowSettled;
                            $slowPromise->cancel();
                        });
                    });

                    $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
                    if (\PHP_VERSION_ID < 80100) {
                        $curlProperty->setAccessible(true);
                    }
                    $curl = $curlProperty->getValue($httpDownloader);
                    self::assertInstanceOf(CurlDownloader::class, $curl);
                    $selectTimeoutProp = new \ReflectionProperty(CurlDownloader::class, 'selectTimeout');
                    if (\PHP_VERSION_ID < 80100) {
                        $selectTimeoutProp->setAccessible(true);
                    }
                    $selectTimeoutProp->setValue($curl, 0.01);

                    // advance both requests until complete HTTP headers have been sent to both servers
                    $slowRequest = '';
                    $fastRequest = '';
                    $deadline = microtime(true) + 5.0;
                    while ((false === strpos($slowRequest, "\r\n\r\n") || false === strpos($fastRequest, "\r\n\r\n")) && microtime(true) < $deadline) {
                        $httpDownloader->countActiveJobs();
                        if (null === $slowClient && false !== ($accepted = @stream_socket_accept($slowServer, 0))) {
                            stream_set_blocking($accepted, false);
                            $slowClient = $accepted;
                        }
                        if (null === $fastClient && false !== ($accepted = @stream_socket_accept($fastServer, 0))) {
                            stream_set_blocking($accepted, false);
                            $fastClient = $accepted;
                        }
                        if (null !== $slowClient && false !== ($chunk = stream_get_contents($slowClient, 4096)) && $chunk !== '') {
                            $slowRequest .= $chunk;
                        }
                        if (null !== $fastClient && false !== ($chunk = stream_get_contents($fastClient, 4096)) && $chunk !== '') {
                            $fastRequest .= $chunk;
                        }
                    }
                    self::assertStringContainsString('HEAD /slow', $slowRequest);
                    self::assertStringContainsString("\r\n\r\n", $slowRequest);
                    self::assertStringContainsString("\r\n\r\n", $fastRequest);
                    self::assertNotNull($fastClient);

                    // restore 5s timeout, then deliver the fast response so curl_multi_exec() completes it immediately on the next tick
                    $selectTimeoutProp->setValue($curl, 5.0);
                    fwrite($fastClient, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                    fclose($fastClient);
                    $fastClient = null;

                    $start = microtime(true);
                    $loop->wait([$slowHandled, $fastHandled]);

                    self::assertNotNull($fastCompletedAt);
                    self::assertNotNull($processFinishedAt);
                    self::assertTrue($slowPendingOnFastComplete);
                    self::assertTrue($slowPendingOnProcessComplete);
                    self::assertTrue($processSucceeded);
                    self::assertLessThan(2.5, $fastCompletedAt - $start);
                    self::assertLessThan(2.5, $processFinishedAt - $start);
                } finally {
                    if (is_resource($slowClient)) {
                        fclose($slowClient);
                    }
                    if (is_resource($fastClient)) {
                        fclose($fastClient);
                    }
                    fclose($slowServer);
                    fclose($fastServer);
                }
            });
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testProcessStartedInsideHttpCallbackReceivesSelectTimeoutCapBeforeSelect(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';

        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped('Could not open a local socket: '.$errstr);
        }

        $this->withLoopbackProxyBypass(function () use ($server): void {
            $io = new BufferIO();
            $config = new Config(false);
            $config->merge(['config' => ['secure-http' => false]]);
            $httpDownloader = new HttpDownloader($io, $config);
            $processExecutor = new ProcessExecutor($io);
            $loop = new Loop($httpDownloader, $processExecutor);

            $httpPromise = $httpDownloader->add('http://'.stream_socket_get_name($server, false).'/slow', ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
            $httpHandled = $httpPromise->then(static function (): void {
            }, static function (): void {
            });

            $state = new \stdClass();
            $state->spawnedPromise = null;
            $state->execCalls = 0;
            $state->execCallsAtFirstSelect = null;
            $this->resetCurlProbe(
                static function () use ($httpPromise, $state): int {
                    if (null === $state->execCallsAtFirstSelect) {
                        $state->execCallsAtFirstSelect = $state->execCalls;
                    }
                    $httpPromise->cancel();
                    if (null !== $state->spawnedPromise) {
                        $state->spawnedPromise->cancel();
                    }

                    return 0;
                },
                static function ($mh, &$stillRunning) use ($processExecutor, $state): int {
                    $result = \curl_multi_exec($mh, $stillRunning);
                    $state->execCalls++;
                    if ($state->execCalls === 1) {
                        // spawn a real async process during curl_multi_exec() while the transfer remains active
                        $stillRunning = 1;
                        $state->spawnedPromise = $processExecutor->executeAsync([\PHP_BINARY, '-r', 'usleep(200000);']);
                        $state->spawnedPromise->then(static function (): void {
                        }, static function (): void {
                        });
                    }

                    return $result;
                }
            );

            self::assertFalse(LoopWaitCoordinator::hasActiveProcessJobs($processExecutor));
            try {
                $loop->wait([$httpHandled]);
                self::assertNotNull($state->spawnedPromise);
                // real CurlDownloader::tick() must see the process started during the first curl_multi_exec()
                // and pass the 0.05s cap to curl_multi_select() on that very same first tick
                self::assertSame(1, $state->execCallsAtFirstSelect);
                self::assertSame([0.05], $this->getCurlProbeSelectTimeouts());
            } finally {
                if (null !== $state->spawnedPromise) {
                    $state->spawnedPromise->cancel();
                    $processExecutor->countActiveJobs();
                }
                fclose($server);
            }
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitDoesNotBusySpinWhenQueuedRequestWaitsForAbortedOriginHold(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        require_once __DIR__.'/../Fixtures/Util/UsleepProbe.php';

        $this->withNetworkEnabled(function (): void {
            $io = new BufferIO();
            $config = new Config(false);
            $httpDownloader = new class($io, $config) extends HttpDownloader {
                /** @var int */
                public $pollCount = 0;
                /** @var ?callable */
                public $onPoll = null;

                public function countActiveJobs(?int $index = null): int
                {
                    $this->pollCount++;
                    $active = parent::countActiveJobs($index);
                    if (null !== $this->onPoll) {
                        ($this->onPoll)($this->pollCount);
                    }

                    return $active;
                }
            };

            $loop = new Loop($httpDownloader);

            $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
            if (\PHP_VERSION_ID < 80100) {
                $curlProperty->setAccessible(true);
            }
            $curl = $curlProperty->getValue($httpDownloader);
            self::assertInstanceOf(CurlDownloader::class, $curl);

            $curlHandle = curl_init();
            $job = [
                'url' => 'https://example.org/first',
                'origin' => 'example.org',
                'attributes' => ['retryAuthFailure' => false, 'redirects' => 0, 'retries' => 1, 'authRetries' => 0, 'storeAuth' => false, 'ipResolve' => null],
                'options' => [],
                'filename' => null,
                'curlHandle' => $curlHandle,
                'resolve' => static function (): void {
                },
                'reject' => static function (): void {
                },
            ];

            $restartMethod = new \ReflectionMethod(CurlDownloader::class, 'restartJobWithDelay');
            if (\PHP_VERSION_ID < 80100) {
                $restartMethod->setAccessible(true);
            }
            $restartMethod->invoke($curl, $job, $job['url'], $job['attributes'], 30.0, 429);
            $curl->abortRequest((int) $curlHandle);

            $originsProperty = new \ReflectionProperty(CurlDownloader::class, 'retryAfterOrigins');
            if (\PHP_VERSION_ID < 80100) {
                $originsProperty->setAccessible(true);
            }
            $httpDownloader->onPoll = static function (int $pollCount) use ($curl, $originsProperty): void {
                if ($pollCount === 15) {
                    $origins = $originsProperty->getValue($curl);
                    if (is_array($origins) && isset($origins['example.org'])) {
                        $origins['example.org']['until'] = 0.0;
                        $originsProperty->setValue($curl, $origins);
                    }
                }
            };

            $blockedAtPoll = null;
            $promise = $httpDownloader->add('https://example.org/queued', [
                'prevent_url_access_callable' => static function () use ($httpDownloader, &$blockedAtPoll): bool {
                    $blockedAtPoll = $httpDownloader->pollCount;

                    return true;
                },
            ]);

            $this->resetUtilUsleepProbe();
            $caught = null;
            try {
                $loop->wait([$promise]);
            } catch (TransportException $e) {
                $caught = $e;
            }

            self::assertInstanceOf(TransportException::class, $caught);
            self::assertSame(16, $httpDownloader->pollCount);
            self::assertSame(16, $blockedAtPoll);
            self::assertSame(array_fill(0, 15, 1000), $this->getUtilUsleepProbeCalls());
        });
    }

    public function testWaitContinuesWhenProcessCallbackEnqueuesHttpRequest(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped('Could not open a local socket: '.$errstr);
        }
        stream_set_blocking($server, false);

        $this->withLoopbackProxyBypass(function () use ($server): void {
            $this->withServerEnv(['COMPOSER_HTTP_STALL_TIMEOUT' => '0'], static function () use ($server): void {
                $io = new BufferIO();
                $config = new Config(false);
                $config->merge(['config' => ['secure-http' => false]]);
                $httpDownloader = new class($io, $config, $server) extends HttpDownloader {
                    /** @var resource */
                    private $server;
                    /** @var resource|null */
                    private $client = null;
                    /** @var string */
                    private $requestData = '';
                    /** @var bool */
                    private $responded = false;

                    /**
                     * @param resource $server
                     */
                    public function __construct(BufferIO $io, Config $config, $server)
                    {
                        parent::__construct($io, $config);
                        $this->server = $server;
                    }

                    public function countActiveJobs(?int $index = null): int
                    {
                        $active = parent::countActiveJobs($index);
                        if (!$this->responded) {
                            if (null === $this->client) {
                                $accepted = @stream_socket_accept($this->server, 0);
                                if (false !== $accepted) {
                                    stream_set_blocking($accepted, false);
                                    $this->client = $accepted;
                                }
                            }
                            if (null !== $this->client) {
                                $chunk = stream_get_contents($this->client, 4096);
                                if (false !== $chunk && $chunk !== '') {
                                    $this->requestData .= $chunk;
                                }
                                if (false !== strpos($this->requestData, "\r\n\r\n")) {
                                    fwrite($this->client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                                    fclose($this->client);
                                    $this->client = null;
                                    $this->responded = true;
                                }
                            }
                        }

                        return $active;
                    }

                    public function closeClient(): void
                    {
                        if (is_resource($this->client)) {
                            fclose($this->client);
                            $this->client = null;
                        }
                    }
                };
                $processExecutor = new ProcessExecutor($io);
                $loop = new Loop($httpDownloader, $processExecutor);

                $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
                if (\PHP_VERSION_ID < 80100) {
                    $curlProperty->setAccessible(true);
                }
                $curl = $curlProperty->getValue($httpDownloader);
                self::assertInstanceOf(CurlDownloader::class, $curl);
                $selectTimeoutProp = new \ReflectionProperty(CurlDownloader::class, 'selectTimeout');
                if (\PHP_VERSION_ID < 80100) {
                    $selectTimeoutProp->setAccessible(true);
                }
                $selectTimeoutProp->setValue($curl, 0.02);

                $url = 'http://'.stream_socket_get_name($server, false).'/chained';
                $state = new \stdClass();
                $state->step1Output = null;
                $state->httpBody = null;
                $state->step2Output = null;

                $promise = $processExecutor->executeAsync([\PHP_BINARY, '-r', 'echo "step1";'])
                    ->then(static function (\Symfony\Component\Process\Process $process) use ($httpDownloader, $url, $state) {
                        $state->step1Output = $process->getOutput();

                        return $httpDownloader->add($url, ['http' => ['timeout' => 8]]);
                    })
                    ->then(static function (\Composer\Util\Http\Response $response) use ($processExecutor, $state) {
                        $state->httpBody = $response->getBody();

                        return $processExecutor->executeAsync([\PHP_BINARY, '-r', 'echo "step2";']);
                    })
                    ->then(static function (\Symfony\Component\Process\Process $process) use ($state): void {
                        $state->step2Output = $process->getOutput();
                    });

                try {
                    $loop->wait([$promise]);
                } finally {
                    $httpDownloader->closeClient();
                    fclose($server);
                }

                self::assertSame('step1', $state->step1Output);
                self::assertSame('ok', $state->httpBody);
                self::assertSame('step2', $state->step2Output);
                self::assertSame(0, $httpDownloader->countActiveJobs());
                self::assertFalse(LoopWaitCoordinator::hasActiveProcessJobs($processExecutor));
            });
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitSleepsWhenCurlMultiSelectReturnsMinusOne(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        require_once __DIR__.'/../Fixtures/Util/Http/CurlDownloaderProbe.php';
        require_once __DIR__.'/../Fixtures/Util/UsleepProbe.php';

        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped('Could not open a local socket: '.$errstr);
        }

        $this->withLoopbackProxyBypass(function () use ($server): void {
            $io = new BufferIO();
            $config = new Config(false);
            $config->merge(['config' => ['secure-http' => false]]);
            $httpDownloader = new HttpDownloader($io, $config);
            $loop = new Loop($httpDownloader);

            $httpPromise = $httpDownloader->add('http://'.stream_socket_get_name($server, false).'/slow', ['http' => ['method' => 'HEAD', 'timeout' => 8]]);
            $httpHandled = $httpPromise->then(static function (): void {
            }, static function (): void {
            });

            $state = new \stdClass();
            $state->selectCalls = 0;
            $this->resetCurlProbe(static function () use ($httpPromise, $state): int {
                $state->selectCalls++;
                if ($state->selectCalls >= 5) {
                    $httpPromise->cancel();
                }

                return -1;
            });
            $this->resetUtilUsleepProbe();

            try {
                $loop->wait([$httpHandled]);
            } finally {
                fclose($server);
            }

            self::assertSame(5, $state->selectCalls);
            self::assertSame([5.0, 5.0, 5.0, 5.0, 5.0], $this->getCurlProbeSelectTimeouts());
            self::assertSame([150, 150, 150, 150, 150], $this->getCurlProbeUsleepCalls());
            self::assertSame([1000, 1000, 1000, 1000], $this->getUtilUsleepProbeCalls());
        });
    }

    public function testSubclassesCanDefineConflictingInternalMethodNames(): void
    {
        $io = new BufferIO();
        $config = new Config(false);

        $processExecutor = new class($io) extends ProcessExecutor {
            public static function hasActiveJobs(): string
            {
                return 'subclass';
            }
        };

        $httpDownloader = new class($io, $config) extends HttpDownloader {
            public static function didLastTickWait(): string
            {
                return 'subclass';
            }

            public static function setMaxSelectTimeout(): string
            {
                return 'subclass';
            }

            public static function setSelectTimeoutCapResolver(): string
            {
                return 'subclass';
            }
        };

        $loop = new class($httpDownloader, $processExecutor) extends Loop {
            public static function countHttpJobs(): string
            {
                return 'subclass';
            }
        };

        $loop->wait([]);

        self::assertSame('subclass', $processExecutor::hasActiveJobs());
        self::assertSame('subclass', $httpDownloader::didLastTickWait());
        self::assertSame('subclass', $httpDownloader::setMaxSelectTimeout());
        self::assertSame('subclass', $httpDownloader::setSelectTimeoutCapResolver());
        self::assertSame('subclass', $loop::countHttpJobs());

        if (extension_loaded('curl')) {
            $curlDownloader = new class($io, $config) extends CurlDownloader {
                public static function didLastTickWait(): string
                {
                    return 'subclass';
                }

                public static function setMaxSelectTimeout(): string
                {
                    return 'subclass';
                }

                public static function setSelectTimeoutCapResolver(): string
                {
                    return 'subclass';
                }

                public static function setHttpSelectTimeoutCapResolver(): string
                {
                    return 'subclass';
                }

                public static function processCompletedJobs(): string
                {
                    return 'subclass';
                }

                public static function updateInFlightJobs(): string
                {
                    return 'subclass';
                }

                public static function resolveMaxSelectTimeout(): string
                {
                    return 'subclass';
                }

                public static function getDelayedOnlySleepUs(): string
                {
                    return 'subclass';
                }

                public static function didSelectWait(): string
                {
                    return 'subclass';
                }

                public static function pruneExpiredRetryAfterOrigins(): string
                {
                    return 'subclass';
                }
            };

            self::assertSame('subclass', $curlDownloader::didLastTickWait());
            self::assertSame('subclass', $curlDownloader::setMaxSelectTimeout());
            self::assertSame('subclass', $curlDownloader::setSelectTimeoutCapResolver());
            self::assertSame('subclass', $curlDownloader::setHttpSelectTimeoutCapResolver());
            self::assertSame('subclass', $curlDownloader::processCompletedJobs());
            self::assertSame('subclass', $curlDownloader::updateInFlightJobs());
            self::assertSame('subclass', $curlDownloader::resolveMaxSelectTimeout());
            self::assertSame('subclass', $curlDownloader::getDelayedOnlySleepUs());
            self::assertSame('subclass', $curlDownloader::didSelectWait());
            self::assertSame('subclass', $curlDownloader::pruneExpiredRetryAfterOrigins());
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

    /**
     * @param callable(): void $callback
     */
    private function withNetworkEnabled(callable $callback): void
    {
        $this->withServerEnv(['COMPOSER_DISABLE_NETWORK' => '0'], $callback);
    }

    /**
     * Overrides only $_SERVER keys (highest precedence in Platform::getEnv()) and restores exact presence/values
     * without copying between putenv(), $_ENV, and $_SERVER.
     *
     * @param array<string, string> $overrides
     * @param callable(): void      $callback
     */
    private function withServerEnv(array $overrides, callable $callback): void
    {
        $saved = [];
        foreach ($overrides as $var => $value) {
            $saved[$var] = [
                'hasServer' => array_key_exists($var, $_SERVER),
                'server' => $_SERVER[$var] ?? null,
            ];
            $_SERVER[$var] = $value;
        }

        try {
            $callback();
        } finally {
            foreach ($saved as $var => $store) {
                if ($store['hasServer']) {
                    $_SERVER[$var] = $store['server'];
                } else {
                    unset($_SERVER[$var]);
                }
            }
        }
    }

    /**
     * Isolates $_SERVER proxy variables for ProxyManager (which reads $_SERVER only, and RequestProxy sets
     * CURLOPT_PROXY => '' so libcurl ignores process env proxy vars). Avoiding putenv() also prevents
     * case-insensitive env aliasing on Windows.
     *
     * @param callable(): void $callback
     */
    private function withLoopbackProxyBypass(callable $callback): void
    {
        $this->withNetworkEnabled(static function () use ($callback): void {
            $proxyVars = [
                'http_proxy',
                'HTTP_PROXY',
                'https_proxy',
                'HTTPS_PROXY',
                'cgi_http_proxy',
                'CGI_HTTP_PROXY',
                'no_proxy',
                'NO_PROXY',
            ];
            $saved = [];
            foreach ($proxyVars as $var) {
                $saved[$var] = [
                    'exists' => array_key_exists($var, $_SERVER),
                    'value' => $_SERVER[$var] ?? null,
                ];
            }
            foreach ($proxyVars as $var) {
                unset($_SERVER[$var]);
            }
            $_SERVER['no_proxy'] = '127.0.0.1,localhost';
            $_SERVER['NO_PROXY'] = '127.0.0.1,localhost';
            ProxyManager::reset();

            try {
                $callback();
            } finally {
                foreach ($saved as $var => $entry) {
                    if ($entry['exists']) {
                        $_SERVER[$var] = $entry['value'];
                    } else {
                        unset($_SERVER[$var]);
                    }
                }
                ProxyManager::reset();
            }
        });
    }
}
