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

namespace Composer\Test\Util\Http;

use Composer\Downloader\MaxFileSizeExceededException;
use Composer\Downloader\TransportException;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Http\CurlDownloader;
use Composer\Util\Http\Response;
use Composer\Util\Platform;
use Symfony\Component\Console\Output\OutputInterface;

class CurlDownloaderTest extends TestCase
{
    /** @var list<resource> */
    private $sockets = [];
    /** @var list<string> */
    private $tempDirs = [];

    protected function setUp(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
        $this->sockets = [];

        if (count($this->tempDirs) > 0) {
            $fs = new Filesystem();
            foreach ($this->tempDirs as $dir) {
                $fs->removeDirectory($dir);
            }
            $this->tempDirs = [];
        }

        parent::tearDown();
    }

    public function testRetryAfterIsReadAsDelaySeconds(): void
    {
        self::assertSame(42, self::parseRetryAfter($this->createResponse(429, ['Retry-After: 42'])));
    }

    public function testRetryAfterIsReadAsHttpDate(): void
    {
        $delay = self::parseRetryAfter($this->createResponse(429, ['Retry-After: '.gmdate('D, d M Y H:i:s \G\M\T', time() + 120)]));

        self::assertIsInt($delay);
        self::assertGreaterThan(115, $delay);
        self::assertLessThanOrEqual(120, $delay);

        // the obsolete RFC 850 format must be accepted too
        self::assertSame(0, self::parseRetryAfter($this->createResponse(429, ['Retry-After: Sunday, 06-Nov-94 08:49:37 GMT'])));
    }

    public function testRetryAfterInThePastMeansNoWait(): void
    {
        self::assertSame(0, self::parseRetryAfter($this->createResponse(429, ['Retry-After: '.gmdate('D, d M Y H:i:s \G\M\T', time() - 120)])));
    }

    public function testMalformedRetryAfterIsIgnored(): void
    {
        self::assertNull(self::parseRetryAfter($this->createResponse(429, ['Retry-After: not a date'])));
        self::assertNull(self::parseRetryAfter($this->createResponse(429, ['Retry-After: 99999999999999999999'])));
        self::assertNull(self::parseRetryAfter($this->createResponse(429, ['Retry-After: '])));
        self::assertNull(self::parseRetryAfter($this->createResponse(429, [])));
    }

    public function testRateLimitedResponseIsRetriedAfterTheInterval(): void
    {
        self::assertSame(
            ['retry' => true, 'delay' => 5.0],
            $this->decideRetry($this->createJob(), $this->createResponse(429, ['Retry-After: 5']))
        );
    }

    public function testZeroRetryAfterUsesTheDefaultBackoff(): void
    {
        self::assertSame(
            ['retry' => true, 'delay' => null],
            $this->decideRetry($this->createJob(), $this->createResponse(429, ['Retry-After: 0']))
        );
    }

    public function testRateLimitedResponseWithoutRetryAfterIsNotRetried(): void
    {
        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($this->createJob(), $this->createResponse(429, []))
        );
    }

    public function testRetryableStatusCodeHonorsRetryAfter(): void
    {
        self::assertSame(
            ['retry' => true, 'delay' => 30.0],
            $this->decideRetry($this->createJob(), $this->createResponse(503, ['Retry-After: 30']))
        );
    }

    public function testRetryableStatusCodeWithoutRetryAfterUsesTheDefaultBackoff(): void
    {
        self::assertSame(
            ['retry' => true, 'delay' => null],
            $this->decideRetry($this->createJob(), $this->createResponse(503, []))
        );

        self::assertSame(
            ['retry' => true, 'delay' => null],
            $this->decideRetry($this->createJob(), $this->createResponse(503, ['Retry-After: whenever']))
        );
    }

    public function testRetryAfterBeyondTheCapIsNotWaitedOut(): void
    {
        // 429 is only retryable because the header says when to come back, so an interval we will
        // not wait for leaves nothing to act on
        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($this->createJob(), $this->createResponse(429, ['Retry-After: 3600']))
        );

        // a status code which was retryable before this header was read must stay retryable, on the
        // default backoff, so the cap cannot turn a retry we would have made anyway into a failure
        self::assertSame(
            ['retry' => true, 'delay' => null],
            $this->decideRetry($this->createJob(), $this->createResponse(503, ['Retry-After: 3600']))
        );
    }

    public function testRetryAfterDoesNotDefeatMaxRetries(): void
    {
        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($this->createJob(3), $this->createResponse(429, ['Retry-After: 5']))
        );
    }

    public function testNonGetRequestsAreNotRetried(): void
    {
        $job = $this->createJob();
        $job['options'] = ['http' => ['method' => 'POST']];

        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($job, $this->createResponse(429, ['Retry-After: 5']))
        );
    }

    public function testDelayedRetryDoesNotBlockTheDownloadLoop(): void
    {
        $downloader = $this->createDownloader();

        // tick() drives every transfer which is in flight, so a delay which is waited out rather
        // than scheduled stalls all of them, not just the request which is being retried
        $start = microtime(true);
        $this->scheduleRetry($downloader, $this->createJob(), 30.0);
        $downloader->tick();
        $elapsed = microtime(true) - $start;

        self::assertLessThan(1.0, $elapsed);
        self::assertCount(1, $this->readDelayedJobs($downloader));
    }

    public function testSelectTimeoutIsShortenedToTheNextDueRetry(): void
    {
        $downloader = $this->createDownloader();
        $this->scheduleRetry($downloader, $this->createJob(), 0.25);

        $timeout = self::callPrivate($downloader, 'getSelectTimeout');

        self::assertIsFloat($timeout);
        self::assertGreaterThan(0.0, $timeout);
        self::assertLessThanOrEqual(0.25, $timeout);
    }

    public function testDueRetryIsStartedWhileALaterOneKeepsWaiting(): void
    {
        $downloader = $this->createDownloader();
        $this->scheduleRetry($downloader, $this->createJob(0, 'other.org'), 30.0);
        $this->scheduleRetry($downloader, $this->createJob(), 0.0001);
        usleep(1000);

        self::callPrivate($downloader, 'restartDueJobs');

        self::assertCount(1, $this->readDelayedJobs($downloader), 'the retry which is not due yet must still be waiting');

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        self::assertCount(1, $jobs, 'the due retry must have been started');

        foreach (array_keys($jobs) as $id) {
            $downloader->abortRequest((int) $id);
        }
    }

    public function testAbortedRequestIsNotRetried(): void
    {
        $downloader = $this->createDownloader();
        $job = $this->createJob();
        $this->scheduleRetry($downloader, $job, 30.0);

        // a request is cancelled by the id of the handle it was first sent on
        $downloader->abortRequest((int) $job['curlHandle']);
        self::assertSame([], $this->readDelayedJobs($downloader));

        $this->letWaitsRunOut($downloader);
        self::callPrivate($downloader, 'restartDueJobs');
        self::assertSame([], $this->readProperty($downloader, 'jobs'), 'a cancelled request must not be sent again');
    }

    public function testUnauthorizedRequestWhichWasOnlyRetriedForNetworkErrorsGetsCredentialsFromAnotherRequest(): void
    {
        // e.g. it timed out while another request to the same origin prompted for credentials
        $job = $this->createJob(1);
        $job['attributes']['retryAuthFailure'] = true;

        self::assertSame(
            ['retry' => true, 'storeAuth' => false],
            self::callPrivate($this->createDownloader($this->createAuthenticatedIO()), 'isAuthenticatedRetryNeeded', $job, $this->createResponse(401, []))
        );
    }

    public function testUnauthorizedRequestWhichWasAlreadyRetriedWithCredentialsFails(): void
    {
        $job = $this->createJob();
        $job['attributes']['retryAuthFailure'] = true;
        $job['attributes']['authRetries'] = 1;

        self::expectException('Composer\Downloader\TransportException');
        self::expectExceptionMessage('Invalid credentials (HTTP 401)');
        self::callPrivate($this->createDownloader($this->createAuthenticatedIO()), 'isAuthenticatedRetryNeeded', $job, $this->createResponse(401, []));
    }

    public function testRetryWaitsForTheLatestRetryAfterOfItsOrigin(): void
    {
        $io = new BufferIO();
        $downloader = $this->createDownloader($io);
        // another request to example.org was told to come back in 30s, which holds for the next ones too
        $this->scheduleRetry($downloader, $this->createJob(), 30.0);
        $this->scheduleRetry($downloader, $this->createJob(), 0.0001);
        $this->scheduleRetry($downloader, $this->createJob(3), null);
        $this->scheduleRetry($downloader, $this->createJob(0, 'other.org'), 0.0001);
        usleep(1000);

        self::callPrivate($downloader, 'restartDueJobs');

        $delayedJobs = $this->readDelayedJobs($downloader);
        self::assertCount(3, $delayedJobs, 'retries to example.org must wait for its deadline, whether or not they got a Retry-After');
        foreach ($delayedJobs as $delayedJob) {
            self::assertSame('example.org', $delayedJob['job']['origin']);
        }

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        self::assertCount(1, $jobs, 'a retry to another origin must not be held up');
        foreach (array_keys($jobs) as $id) {
            $downloader->abortRequest((int) $id);
        }

        $this->announceRetryAfterWaits($downloader);
        self::assertStringContainsString('(3 pending), waiting 30s before retrying', $io->getOutput());
    }

    public function testFirstRetryToABlockedOriginIsNotStartedStraightAway(): void
    {
        $downloader = $this->createDownloader();
        $this->scheduleRetry($downloader, $this->createJob(), 30.0);

        // the first retry has no backoff of its own
        $this->scheduleRetry($downloader, $this->createJob(0), null);

        self::assertCount(2, $this->readDelayedJobs($downloader));
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
    }

    public function testRetryAfterWaitIsAnnouncedOncePerOrigin(): void
    {
        $io = new BufferIO();
        $downloader = $this->createDownloader($io);
        $this->scheduleRetry($downloader, $this->createJob(), 10.0);
        $this->scheduleRetry($downloader, $this->createJob(), 30.0);
        $this->scheduleRetry($downloader, $this->createJob(0, 'other.org'), 30.0);

        $this->announceRetryAfterWaits($downloader);
        $this->announceRetryAfterWaits($downloader);

        self::assertSame(
            '<warning>example.org is rate limiting requests (2 pending), waiting 30s before retrying</warning>'.PHP_EOL
            .'<warning>other.org is rate limiting requests (1 pending), waiting 30s before retrying</warning>'.PHP_EOL,
            $io->getOutput()
        );
    }

    public function testRetryAfterWaitIsAnnouncedWhileRequestsToTheOriginAreStillInFlight(): void
    {
        $io = new BufferIO();
        $downloader = $this->createDownloader($io);

        // a long transfer to the origin can outlast the whole wait, so the notice must not wait for it
        $this->scheduleRetry($downloader, $this->createJob(), 30.0);
        $this->writeProperty($downloader, 'jobs', [1 => ['origin' => 'example.org']]);
        $this->announceRetryAfterWaits($downloader);

        self::assertSame('<warning>example.org is rate limiting requests (1 pending), waiting 30s before retrying</warning>'.PHP_EOL, $io->getOutput());
    }

    public function testRetryAfterWaitIsAnnouncedAgainOnceTheOriginTurnsRequestsAwayAnew(): void
    {
        $io = new BufferIO();
        $downloader = $this->createDownloader($io);
        $this->scheduleRetry($downloader, $this->createJob(), 1.0, 503);
        $this->announceRetryAfterWaits($downloader);

        // the wait runs out and the retry is started, which ends the episode
        $this->letWaitsRunOut($downloader);
        self::callPrivate($downloader, 'restartDueJobs');
        $this->announceRetryAfterWaits($downloader);
        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        foreach (array_keys($jobs) as $id) {
            $downloader->abortRequest((int) $id);
        }

        $this->scheduleRetry($downloader, $this->createJob(1), 5.0);
        $this->announceRetryAfterWaits($downloader);

        self::assertSame(
            '<warning>example.org responded with status code 503 (1 pending), waiting 1s before retrying</warning>'.PHP_EOL
            .'<warning>example.org is rate limiting requests (1 pending), waiting 5s before retrying</warning>'.PHP_EOL,
            $io->getOutput()
        );
    }

    public function testDefaultBackoffIsNotAnnounced(): void
    {
        $io = new BufferIO();
        $downloader = $this->createDownloader($io);
        $this->scheduleRetry($downloader, $this->createJob(3), null);

        $this->announceRetryAfterWaits($downloader);

        self::assertCount(1, $this->readDelayedJobs($downloader));
        self::assertSame('', $io->getOutput());
    }

    public function testJsonResponseIsRecognisedWithCharset(): void
    {
        self::assertTrue(self::callPrivate(CurlDownloader::class, 'isJsonResponse', $this->createResponse(429, ['Content-Type: application/json'])));
        self::assertTrue(self::callPrivate(CurlDownloader::class, 'isJsonResponse', $this->createResponse(429, ['Content-Type: application/json; charset=utf-8'])));
        self::assertTrue(self::callPrivate(CurlDownloader::class, 'isJsonResponse', $this->createResponse(429, ['Content-Type: Application/JSON; charset=UTF-8'])));
        self::assertFalse(self::callPrivate(CurlDownloader::class, 'isJsonResponse', $this->createResponse(429, ['Content-Type: text/html'])));
        self::assertFalse(self::callPrivate(CurlDownloader::class, 'isJsonResponse', $this->createResponse(429, [])));
    }

    public function testFailureReportsARetryAfterWhichWasNotWaitedOut(): void
    {
        self::assertSame(
            'HTTP/1.1 429 Status, the server asked to retry in 3600s which is longer than the 60s Composer is willing to wait, try again later',
            self::callPrivate(CurlDownloader::class, 'getStatusFailureMessage', $this->createResponse(429, ['Retry-After: 3600']))
        );

        // an interval which was waited out, or no interval at all, has nothing to add
        self::assertSame('HTTP/1.1 429 Status', self::callPrivate(CurlDownloader::class, 'getStatusFailureMessage', $this->createResponse(429, ['Retry-After: 5'])));
        self::assertSame('HTTP/1.1 429 Status', self::callPrivate(CurlDownloader::class, 'getStatusFailureMessage', $this->createResponse(429, [])));
    }

    public function testCurlErrorForAUrlCurlCannotParseNamesTheRequestedUrl(): void
    {
        $downloader = $this->createDownloader();
        // the space makes curl reject the URL before any DNS lookup, so no network access happens
        $url = 'https://example.invalid/foo bar';

        // curl_getinfo() omits the url key when curl cannot parse the URL
        $error = null;
        $downloader->download(
            static function (): void {
                self::fail('The download of a malformed URL should not succeed');
            },
            static function (\Throwable $e) use (&$error): void {
                $error = $e;
            },
            'example.invalid',
            $url,
            []
        );

        for ($i = 0; $i < 100 && null === $error; $i++) {
            $downloader->tick();
        }

        self::assertInstanceOf(TransportException::class, $error);
        self::assertStringContainsString('while downloading '.$url.':', $error->getMessage());
    }

    public function testRequestToABlockedIpIsRemovedFromTheTransfersInFlight(): void
    {
        $server = $this->createLocalServer();
        $downloader = $this->createDownloader();
        $errors = [];
        $downloader->download(
            static function (): void {
            },
            static function (\Throwable $e) use (&$errors): void {
                $errors[] = $e;
            },
            'localhost',
            'http://'.stream_socket_get_name($server, false).'/',
            ['prevent_ip_access_callable' => static function (): bool {
                return true;
            }]
        );

        $this->tickUntil($downloader, function () use ($server, &$errors): bool {
            // accepted so the test does not depend on the OS completing the connection from the backlog
            $this->acceptClient($server);

            return count($errors) > 0;
        });

        self::assertCount(1, $errors);
        self::assertStringContainsString('is blocked for', $errors[0]->getMessage());
        self::assertSame([], $this->readProperty($downloader, 'jobs'), 'a rejected request must not keep transferring');
    }

    public function testRequestToABlockedIpIsNotSent(): void
    {
        if (!\defined('CURLOPT_PREREQFUNCTION')) {
            self::markTestSkipped('Requires CURLOPT_PREREQFUNCTION (PHP 8.4+) to check the IP before sending');
        }

        $server = $this->createLocalServer();
        $downloader = $this->createDownloader();
        $errors = [];
        $downloader->download(
            static function (): void {
            },
            static function (\Throwable $e) use (&$errors): void {
                $errors[] = $e;
            },
            'localhost',
            'http://'.stream_socket_get_name($server, false).'/',
            ['prevent_ip_access_callable' => static function (string $ip): bool {
                return $ip === '127.0.0.1';
            }]
        );

        $client = null;
        $this->tickUntil($downloader, function () use ($server, &$client, &$errors): bool {
            $client = $client ?? $this->acceptClient($server);

            return count($errors) > 0;
        });
        $client = $client ?? $this->acceptClient($server);

        self::assertCount(1, $errors);
        self::assertInstanceOf(TransportException::class, $errors[0]);
        self::assertSame('IP "127.0.0.1" is blocked for "http://'.stream_socket_get_name($server, false).'/".', $errors[0]->getMessage());
        self::assertNotNull($client);
        // curl closed the aborted connection, so this reads everything it sent up to EOF
        stream_set_timeout($client, 5);
        self::assertSame('', stream_get_contents($client), 'nothing must be sent to a blocked IP');
        self::assertFalse(stream_get_meta_data($client)['timed_out'], 'the connection must have been closed');
    }

    public function testExceptionFromThePreventIpAccessCallableRejectsTheRequest(): void
    {
        if (!\defined('CURLOPT_PREREQFUNCTION')) {
            self::markTestSkipped('Requires CURLOPT_PREREQFUNCTION (PHP 8.4+) to check the IP before sending');
        }

        $server = $this->createLocalServer();
        $downloader = $this->createDownloader();
        $exception = new \RuntimeException('Could not check the IP');
        $errors = [];
        $downloader->download(
            static function (): void {
            },
            static function (\Throwable $e) use (&$errors): void {
                $errors[] = $e;
            },
            'localhost',
            'http://'.stream_socket_get_name($server, false).'/',
            ['prevent_ip_access_callable' => static function () use ($exception): bool {
                throw $exception;
            }]
        );

        $this->tickUntil($downloader, function () use ($server, &$errors): bool {
            $this->acceptClient($server);

            return count($errors) > 0;
        });

        self::assertSame([$exception], $errors);
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
    }

    public function testRequestExceedingTheMaxFileSizeIsRejectedOnceAndRemovedFromTheTransfersInFlight(): void
    {
        $server = $this->createLocalServer();
        $downloader = $this->createDownloader();
        $errors = [];
        $downloader->download(
            static function (): void {
            },
            static function (\Throwable $e) use (&$errors): void {
                $errors[] = $e;
            },
            'localhost',
            'http://'.stream_socket_get_name($server, false).'/',
            ['max_file_size' => 10]
        );

        $this->tickUntil($downloader, function () use ($server, &$errors): bool {
            if (null !== ($client = $this->acceptClient($server))) {
                // only part of the body is sent so the transfer stays in flight, with both the announced and the received size over the limit
                fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 1000\r\n\r\n".str_repeat('a', 500));
            }

            return count($errors) > 0;
        });

        self::assertCount(1, $errors);
        self::assertInstanceOf(MaxFileSizeExceededException::class, $errors[0]);
        self::assertSame([], $this->readProperty($downloader, 'jobs'), 'a rejected request must not keep transferring');
    }

    public function testRejectionWhichAbortsAnotherTransferDoesNotBreakTheProgressLoop(): void
    {
        $server = $this->createLocalServer();
        $downloader = $this->createDownloader();
        $errors = [];
        $reject = function (\Throwable $e) use ($downloader, &$errors): void {
            $errors[] = $e;
            // e.g. a failed download aborting the rest of the batch
            foreach (array_keys($this->readProperty($downloader, 'jobs')) as $id) {
                $downloader->abortRequest((int) $id);
            }
        };
        $url = 'http://'.stream_socket_get_name($server, false).'/';
        $downloader->download(static function (): void {
        }, $reject, 'localhost', $url, ['max_file_size' => 10]);
        $downloader->download(static function (): void {
        }, $reject, 'localhost', $url, ['max_file_size' => 10]);

        $clients = [];
        $sent = false;
        $this->tickUntil($downloader, function () use ($server, &$clients, &$sent, &$errors): bool {
            while (count($clients) < 2 && null !== ($client = $this->acceptClient($server))) {
                $clients[] = $client;
            }
            // both responses are sent at once so both transfers go over the limit in the same tick
            if (!$sent && count($clients) === 2) {
                foreach ($clients as $client) {
                    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 1000\r\n\r\n");
                }
                $sent = true;
            }

            return count($errors) > 0;
        });

        self::assertCount(1, $errors);
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
    }

    public function testStallTimeoutCanBeConfiguredViaEnv(): void
    {
        Platform::putEnv('COMPOSER_HTTP_STALL_TIMEOUT', '0');
        try {
            self::assertSame(0, $this->readProperty($this->createDownloader(), 'stallTimeout'));
            Platform::putEnv('COMPOSER_HTTP_STALL_TIMEOUT', 'garbage');
            self::assertSame(30, $this->readProperty($this->createDownloader(), 'stallTimeout'));
        } finally {
            Platform::clearEnv('COMPOSER_HTTP_STALL_TIMEOUT');
        }
    }

    public function testServerWhichNeverAnswersIsGivenUpOnBeforeTheTransferTimeout(): void
    {
        // nothing ever accepts on this socket, but the kernel completes the TCP handshake and buffers the request
        // anyway, so curl sees a server which took the request and never answers
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::fail('Could not listen on a local port: '.$errstr);
        }
        $port = (int) parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
        $io = new BufferIO('', OutputInterface::VERBOSITY_DEBUG);
        $downloader = $this->createDownloader($io);
        // give up after 1s without data instead of the default 30s, to keep the test short
        $this->writeProperty($downloader, 'stallTimeout', 1);

        $url = 'http://127.0.0.1:'.$port.'/packages.json';
        $downloader->download(
            static function (): void {
            },
            static function (): void {
            },
            '127.0.0.1:'.$port,
            $url,
            []
        );

        // the request must be given up on once nothing arrived for the stall timeout, not held for the whole
        // 300s transfer timeout
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline && false === strpos($io->getOutput(), 'Retrying (1)')) {
            $downloader->tick();
        }
        // the retry runs under a new job id, so abort whatever is still in flight
        foreach (array_keys($this->readProperty($downloader, 'jobs')) as $jobId) {
            $downloader->abortRequest((int) $jobId);
        }
        fclose($server);

        self::assertStringContainsString('Retrying (1) '.$url.' due to curl error 28', $io->getOutput());
    }

    /**
     * @dataProvider provideAccessCallableOptions
     */
    public function testAccessCallableOptionWhichIsNotAClosureIsRejected(string $option): void
    {
        $downloader = $this->createDownloader();

        self::expectException(\InvalidArgumentException::class);
        self::expectExceptionMessage('The "'.$option.'" transport option must be a Closure, got string.');

        $downloader->download(static function (): void {
        }, static function (): void {
        }, 'example.org', 'https://example.org/packages.json', [$option => 'is_string']);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideAccessCallableOptions(): iterable
    {
        yield ['prevent_url_access_callable'];
        yield ['prevent_ip_access_callable'];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSendErrorOnGetRetriesUpToMaxRetriesThenRejects(): void
    {
        $this->enableCurlMultiStub();
        CurlMultiStubState::$autoResult = 55;

        $downloader = $this->createDownloader();
        $targetFile = $this->createTempDir().'/send-error-get.zip';
        /** @var \ArrayObject<int, \Throwable> $rejected */
        $rejected = new \ArrayObject();

        $downloader->download(
            static function (): void {
                self::fail('GET failing with CURLE_SEND_ERROR must not resolve');
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
            'example.org',
            'https://example.org/send-error-get.zip',
            [],
            $targetFile
        );

        for ($i = 0; $i < 10 && count($rejected) === 0; $i++) {
            $this->letWaitsRunOut($downloader);
            $downloader->tick();
        }

        self::assertCount(4, CurlMultiStubState::$addedHandles, 'CURLE_SEND_ERROR on GET must run 1 initial attempt + 3 retries');
        self::assertCount(1, $rejected);
        self::assertInstanceOf(TransportException::class, $rejected[0]);
        self::assertStringContainsString('curl error 55 while downloading https://example.org/send-error-get.zip', $rejected[0]->getMessage());
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
        self::assertSame([], $this->readDelayedJobs($downloader));
        self::assertFileDoesNotExist($targetFile.'~');
    }

    /**
     * @dataProvider provideNonRetryableSendErrorOptions
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @param mixed[] $options
     */
    public function testSendErrorDoesNotRetryNonGetOrBodyBearingRequest(array $options): void
    {
        $this->enableCurlMultiStub();
        CurlMultiStubState::$autoResult = 55;

        $downloader = $this->createDownloader();
        $targetFile = $this->createTempDir().'/send-error-non-get.zip';
        /** @var \ArrayObject<int, \Throwable> $rejected */
        $rejected = new \ArrayObject();

        $downloader->download(
            static function (): void {
                self::fail('Non-GET or body-bearing request failing with CURLE_SEND_ERROR must not resolve');
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
            'example.org',
            'https://example.org/send-error-non-get.zip',
            $options,
            $targetFile
        );

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        $job = reset($jobs);
        self::assertIsArray($job);
        $headerHandle = $job['headerHandle'];
        $bodyHandle = $job['bodyHandle'];

        $downloader->tick();

        self::assertCount(1, CurlMultiStubState::$addedHandles, 'non-GET or body-bearing request must not be retried on CURLE_SEND_ERROR');
        self::assertCount(1, $rejected);
        self::assertInstanceOf(TransportException::class, $rejected[0]);
        self::assertStringContainsString('curl error 55 while downloading https://example.org/send-error-non-get.zip', $rejected[0]->getMessage());
        self::assertFalse(is_resource($headerHandle));
        self::assertFalse(is_resource($bodyHandle));
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
        self::assertSame([], $this->readDelayedJobs($downloader));
        self::assertFileDoesNotExist($targetFile.'~');
    }

    /**
     * @return iterable<string, array{mixed[]}>
     */
    public static function provideNonRetryableSendErrorOptions(): iterable
    {
        yield 'POST' => [['http' => ['method' => 'POST']]];
        yield 'PUT' => [['http' => ['method' => 'PUT']]];
        yield 'DELETE' => [['http' => ['method' => 'DELETE']]];
        yield 'lowercase get' => [['http' => ['method' => 'get']]];
        yield 'mixed-case gEt' => [['http' => ['method' => 'gEt']]];
        yield 'padded GET' => [['http' => ['method' => ' GET ']]];
        yield 'implicit POST with content' => [['http' => ['content' => 'a=1']]];
        yield 'implicit POST with empty content' => [['http' => ['content' => '']]];
        yield 'GET with content body' => [['http' => ['method' => 'GET', 'content' => 'a=1']]];
    }

    /**
     * @dataProvider provideNonExactGetMethods
     */
    public function testNonExactCaseGetMethodIsNotRetriedOnStatusCode(string $method): void
    {
        $job = $this->createJob();
        $job['options'] = ['http' => ['method' => $method]];

        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($job, $this->createResponse(503, []))
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNonExactGetMethods(): iterable
    {
        yield 'lowercase get' => ['get'];
        yield 'mixed-case gEt' => ['gEt'];
        yield 'padded GET' => [' GET '];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNonStringMethodIsNeverRetriedWithoutCrash(): void
    {
        $this->enableCurlMultiStub();
        CurlMultiStubState::$autoResult = 55;

        $nonStringOptions = ['http' => ['method' => new \stdClass()]];
        self::assertFalse(self::callPrivate(CurlDownloader::class, 'isGetRequestOptions', $nonStringOptions));

        $statusJob = $this->createJob();
        $statusJob['options'] = $nonStringOptions;
        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($statusJob, $this->createResponse(503, []))
        );

        $downloader = $this->createDownloader();
        /** @var \ArrayObject<int, \Throwable> $rejected */
        $rejected = new \ArrayObject();
        $downloader->download(
            static function (): void {
                self::fail('Non-string method must not resolve');
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
            'example.org',
            'https://example.org/non-string-method',
            []
        );

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        $handleId = array_keys($jobs)[0];
        $jobs[$handleId]['options'] = $nonStringOptions;
        unset($jobs[$handleId]['isGetRequest']);
        $this->writeProperty($downloader, 'jobs', $jobs);

        $downloader->tick();

        self::assertCount(1, CurlMultiStubState::$addedHandles);
        self::assertCount(1, $rejected);
        self::assertInstanceOf(TransportException::class, $rejected[0]);
        self::assertStringContainsString('curl error 55 while downloading https://example.org/non-string-method', $rejected[0]->getMessage());
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
        self::assertSame([], $this->readDelayedJobs($downloader));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testReferenceMutationOfMethodFromPostToGetDoesNotAllowRetry(): void
    {
        $this->enableCurlMultiStub();
        CurlMultiStubState::$autoResult = 55;

        $downloader = $this->createDownloader();
        /** @var \ArrayObject<int, \Throwable> $rejected */
        $rejected = new \ArrayObject();

        $method = 'POST';
        $options = ['http' => ['method' => &$method]];
        $downloader->download(
            static function (): void {
                self::fail('Mutated POST request must not resolve');
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
            'example.org',
            'https://example.org/ref-mutated',
            $options
        );

        // Mutate the caller's referenced method after cURL options were configured
        $method = 'GET';

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        $job = reset($jobs);
        self::assertIsArray($job);
        self::assertSame('POST', $job['options']['http']['method'], 'initDownload() must break caller references in $options[http]');
        self::assertFalse($job['isGetRequest'], 'isGetRequest snapshot must remain false even after reference mutation');
        self::assertSame(
            ['retry' => false, 'delay' => null],
            $this->decideRetry($job, $this->createResponse(503, []))
        );

        $downloader->tick();

        self::assertCount(1, CurlMultiStubState::$addedHandles, 'POST mutated to GET via reference must not retry on CURLE_SEND_ERROR');
        self::assertCount(1, $rejected);
        self::assertInstanceOf(TransportException::class, $rejected[0]);
        self::assertStringContainsString('curl error 55 while downloading https://example.org/ref-mutated', $rejected[0]->getMessage());
        self::assertSame([], $this->readProperty($downloader, 'jobs'));
        self::assertSame([], $this->readDelayedJobs($downloader));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testReferenceMutationOfGetToPostOrBodyDoesNotMutateRetriedRequest(): void
    {
        $this->enableCurlMultiStub();

        // 1. Mutating referenced method from GET -> POST and referenced content from null -> payload after download()
        $downloader = $this->createDownloader();
        $method = 'GET';
        $content = null;
        $options = ['http' => ['method' => &$method, 'content' => &$content]];
        $downloader->download(
            static function (): void {
            },
            static function (): void {
            },
            'example.org',
            'https://example.org/ref-get-to-post',
            $options
        );

        $method = 'POST';
        $content = 'payload';

        CurlMultiStubState::queueCompletion(CurlMultiStubState::$addedHandles[0], 55);
        $downloader->tick();

        self::assertCount(2, CurlMultiStubState::$addedHandles);
        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        self::assertCount(1, $jobs);
        $retryJob = reset($jobs);
        self::assertIsArray($retryJob);
        self::assertSame(1, $retryJob['attributes']['retries']);
        self::assertSame('GET', $retryJob['options']['http']['method'], 'retried job must keep original GET method');
        self::assertNull($retryJob['options']['http']['content'], 'retried job must keep original null content');
        self::assertTrue($retryJob['isGetRequest']);
        $downloader->abortRequest((int) $retryJob['curlHandle']);

        // 2. Mutating outer referenced $options['http'] array after download()
        $this->enableCurlMultiStub();
        $downloader2 = $this->createDownloader();
        $http = ['method' => 'GET'];
        $outerOptions = ['http' => &$http];
        $downloader2->download(
            static function (): void {
            },
            static function (): void {
            },
            'example.org',
            'https://example.org/ref-outer-http',
            $outerOptions
        );

        $http = ['method' => 'POST', 'content' => 'payload'];

        CurlMultiStubState::queueCompletion(CurlMultiStubState::$addedHandles[0], 55);
        $downloader2->tick();

        self::assertCount(2, CurlMultiStubState::$addedHandles);
        $jobs2 = $this->readProperty($downloader2, 'jobs');
        self::assertIsArray($jobs2);
        self::assertCount(1, $jobs2);
        $retryJob2 = reset($jobs2);
        self::assertIsArray($retryJob2);
        self::assertSame('GET', $retryJob2['options']['http']['method']);
        self::assertArrayNotHasKey('content', $retryJob2['options']['http']);
        self::assertTrue($retryJob2['isGetRequest']);
        $downloader2->abortRequest((int) $retryJob2['curlHandle']);

        // 3. Mutating null-valued outer referenced $options['http'] to POST + content after download() (errno 55 path)
        $this->enableCurlMultiStub();
        $downloader3 = $this->createDownloader();
        $nullHttp = null;
        $nullHttpOptions = ['http' => &$nullHttp];
        $downloader3->download(
            static function (): void {
            },
            static function (): void {
            },
            'example.org',
            'https://example.org/ref-null-http-55',
            $nullHttpOptions
        );

        $nullHttp = ['method' => 'POST', 'content' => 'payload'];

        CurlMultiStubState::queueCompletion(CurlMultiStubState::$addedHandles[0], 55);
        $downloader3->tick();

        self::assertCount(2, CurlMultiStubState::$addedHandles);
        $jobs3 = $this->readProperty($downloader3, 'jobs');
        self::assertIsArray($jobs3);
        self::assertCount(1, $jobs3);
        $retryJob3 = reset($jobs3);
        self::assertIsArray($retryJob3);
        self::assertNull($retryJob3['options']['http'], 'errno 55 retry must not observe mutated POST/content on a detached null http reference');
        self::assertTrue($retryJob3['isGetRequest']);
        $downloader3->abortRequest((int) $retryJob3['curlHandle']);

        // 4. Same null-valued outer referenced $options['http'] on HTTP 503 status-code retry path
        $this->enableCurlMultiStub();
        $downloader4 = $this->createDownloader();
        $nullHttp503 = null;
        $nullHttp503Options = ['http' => &$nullHttp503];
        $downloader4->download(
            static function (): void {
            },
            static function (): void {
            },
            'example.org',
            'https://example.org/ref-null-http-503',
            $nullHttp503Options
        );

        $nullHttp503 = ['method' => 'POST', 'content' => 'payload'];

        $jobs4Before = $this->readProperty($downloader4, 'jobs');
        self::assertIsArray($jobs4Before);
        $job4 = reset($jobs4Before);
        self::assertIsArray($job4);
        self::assertNull($job4['options']['http']);
        self::assertSame(['retry' => true, 'delay' => null], $this->decideRetry($job4, $this->createResponse(503, [])));
        $downloader4->abortRequest((int) $job4['curlHandle']);

        self::callPrivate($downloader4, 'restartJobWithDelay', $job4, $job4['url'], ['retries' => 1], null, 503);
        $jobs4After = $this->readProperty($downloader4, 'jobs');
        self::assertIsArray($jobs4After);
        self::assertCount(1, $jobs4After);
        $retryJob4 = reset($jobs4After);
        self::assertIsArray($retryJob4);
        self::assertNull($retryJob4['options']['http'], 'HTTP 503 retry must not observe mutated POST/content on a detached null http reference');
        self::assertTrue($retryJob4['isGetRequest']);
        $downloader4->abortRequest((int) $retryJob4['curlHandle']);
    }

    /**
     * @dataProvider provideRetryableCurlErrors
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCurlErrorRetryClosesHandlesBeforeImmediateAndDelayedRetries(int $errno): void
    {
        $this->enableCurlMultiStub();

        $downloader = $this->createDownloader();
        $targetFile = $this->createTempDir().'/retry-'.$errno.'.zip';

        $downloader->download(
            static function (): void {
            },
            static function (): void {
            },
            'example.org',
            'https://example.org/retry-'.$errno.'.zip',
            [],
            $targetFile
        );

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        self::assertCount(1, $jobs);
        $firstJob = reset($jobs);
        self::assertIsArray($firstJob);
        $firstHeader = $firstJob['headerHandle'];
        $firstBody = $firstJob['bodyHandle'];
        self::assertTrue(is_resource($firstHeader));
        self::assertTrue(is_resource($firstBody));

        // 1st failure retries immediately (delay = 0.0)
        CurlMultiStubState::queueCompletion(CurlMultiStubState::$addedHandles[0], $errno);
        $downloader->tick();

        self::assertFalse(is_resource($firstHeader), 'headerHandle must be closed before immediate retry');
        self::assertFalse(is_resource($firstBody), 'bodyHandle must be closed before immediate retry');

        $jobs = $this->readProperty($downloader, 'jobs');
        self::assertIsArray($jobs);
        self::assertCount(1, $jobs);
        $secondJob = reset($jobs);
        self::assertIsArray($secondJob);
        self::assertSame(1, $secondJob['attributes']['retries']);
        $secondHeader = $secondJob['headerHandle'];
        $secondBody = $secondJob['bodyHandle'];
        self::assertTrue(is_resource($secondHeader));
        self::assertTrue(is_resource($secondBody));

        // 2nd failure parks in delayedJobs (delay = 0.1s) with both handles already closed
        CurlMultiStubState::queueCompletion(CurlMultiStubState::$addedHandles[1], $errno);
        $downloader->tick();

        self::assertSame([], $this->readProperty($downloader, 'jobs'));
        $delayedJobs = $this->readDelayedJobs($downloader);
        self::assertCount(1, $delayedJobs);
        $parked = reset($delayedJobs);
        self::assertIsArray($parked);
        self::assertFalse(is_resource($secondHeader), 'headerHandle must be closed before parking in delayedJobs');
        self::assertFalse(is_resource($secondBody), 'bodyHandle must be closed before parking in delayedJobs');
        self::assertFalse(is_resource($parked['job']['headerHandle']));
        self::assertFalse(is_resource($parked['job']['bodyHandle']));

        $downloader->abortRequest((int) $parked['job']['curlHandle']);
        self::assertSame([], $this->readDelayedJobs($downloader));
        self::assertFileDoesNotExist($targetFile.'~');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideRetryableCurlErrors(): iterable
    {
        yield 'CURLE_SEND_ERROR (55)' => [55];
        yield 'CURLE_OPERATION_TIMEDOUT (28)' => [28];
        yield 'CURLE_COULDNT_CONNECT (7)' => [7];
    }

    public function testRestartJobAndAbortRequestCloseHandlesBeforeUnlinkingPartialFile(): void
    {
        $wrapper = new class {
            /** @var resource|null */
            public $context;
            /** @var callable|null */
            public static $onUnlink;

            public function unlink(string $path): bool
            {
                if (null !== self::$onUnlink) {
                    (self::$onUnlink)($path);
                }

                return true;
            }
        };

        $scheme = 'composer-test-unlink-'.bin2hex(random_bytes(4));
        stream_wrapper_register($scheme, get_class($wrapper));

        try {
            // 1. restartJob() must close handles before unlinking filename~
            $headerHandle = fopen('php://temp/maxmemory:32768', 'w+b');
            $bodyHandle = fopen('php://temp/maxmemory:32768', 'w+b');
            self::assertIsResource($headerHandle);
            self::assertIsResource($bodyHandle);

            /** @var \ArrayObject<string, mixed> $observed */
            $observed = new \ArrayObject();
            $wrapper::$onUnlink = static function (string $path) use ($headerHandle, $bodyHandle, $observed): void {
                $observed['path'] = $path;
                $observed['headerOpen'] = is_resource($headerHandle);
                $observed['bodyOpen'] = is_resource($bodyHandle);
            };

            $downloader = $this->createDownloader();
            $job = $this->createJob();
            $job['filename'] = $scheme.'://restart.zip';
            $job['headerHandle'] = $headerHandle;
            $job['bodyHandle'] = $bodyHandle;
            $job['options'] = ['prevent_url_access_callable' => static function (): bool {
                return true;
            }];

            try {
                self::callPrivate($downloader, 'restartJob', $job, $job['url'], ['retries' => 1]);
                self::fail('Expected prevent_url_access_callable to stop initDownload after unlink');
            } catch (TransportException $e) {
                self::assertStringContainsString('is blocked', $e->getMessage());
            }

            self::assertSame($scheme.'://restart.zip~', $observed['path']);
            self::assertFalse($observed['headerOpen'], 'headerHandle must be closed before restartJob() unlinks filename~');
            self::assertFalse($observed['bodyOpen'], 'bodyHandle must be closed before restartJob() unlinks filename~');

            // 2. abortRequest() on a delayed job must close any open handles before unlinking filename~
            $delayedHeader = fopen('php://temp/maxmemory:32768', 'w+b');
            $delayedBody = fopen('php://temp/maxmemory:32768', 'w+b');
            self::assertIsResource($delayedHeader);
            self::assertIsResource($delayedBody);

            /** @var \ArrayObject<string, mixed> $observed2 */
            $observed2 = new \ArrayObject();
            $wrapper::$onUnlink = static function (string $path) use ($delayedHeader, $delayedBody, $observed2): void {
                $observed2['path'] = $path;
                $observed2['headerOpen'] = is_resource($delayedHeader);
                $observed2['bodyOpen'] = is_resource($delayedBody);
            };

            $delayedJob = $this->createJob(1);
            $delayedJob['filename'] = $scheme.'://aborted.zip';
            $delayedJob['headerHandle'] = $delayedHeader;
            $delayedJob['bodyHandle'] = $delayedBody;
            $this->writeProperty($downloader, 'delayedJobs', [
                ['job' => $delayedJob, 'url' => $delayedJob['url'], 'attributes' => ['retries' => 2], 'at' => microtime(true) + 30.0],
            ]);

            $downloader->abortRequest((int) $delayedJob['curlHandle']);

            self::assertSame($scheme.'://aborted.zip~', $observed2['path']);
            self::assertFalse($observed2['headerOpen'], 'headerHandle must be closed before abortRequest() unlinks filename~');
            self::assertFalse($observed2['bodyOpen'], 'bodyHandle must be closed before abortRequest() unlinks filename~');
            self::assertSame([], $this->readDelayedJobs($downloader));
        } finally {
            stream_wrapper_unregister($scheme);
            $wrapper::$onUnlink = null;
            if (isset($headerHandle) && is_resource($headerHandle)) {
                fclose($headerHandle);
            }
            if (isset($bodyHandle) && is_resource($bodyHandle)) {
                fclose($bodyHandle);
            }
            if (isset($delayedHeader) && is_resource($delayedHeader)) {
                fclose($delayedHeader);
            }
            if (isset($delayedBody) && is_resource($delayedBody)) {
                fclose($delayedBody);
            }
        }
    }

    public function testAbortRequestOnDelayedJobClosesHandlesEvenIfFirstCloseThrowsAndUnlinksFile(): void
    {
        $throwingWrapper = new class {
            /** @var resource|null */
            public $context;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return true;
            }

            public function stream_close(): void
            {
                throw new \RuntimeException('header close failed');
            }
        };
        $scheme = 'composer-test-close-fail-'.bin2hex(random_bytes(4));
        stream_wrapper_register($scheme, get_class($throwingWrapper));

        try {
            $targetFile = $this->createTempDir().'/delayed-abort.zip';
            $headerHandle = fopen($scheme.'://headers', 'rb');
            $bodyHandle = fopen($targetFile.'~', 'w+b');
            self::assertIsResource($headerHandle);
            self::assertIsResource($bodyHandle);

            $downloader = $this->createDownloader();
            $job = $this->createJob(1);
            $job['filename'] = $targetFile;
            $job['headerHandle'] = $headerHandle;
            $job['bodyHandle'] = $bodyHandle;
            $this->writeProperty($downloader, 'delayedJobs', [
                ['job' => $job, 'url' => $job['url'], 'attributes' => ['retries' => 2], 'at' => microtime(true) + 30.0],
            ]);

            $downloader->abortRequest((int) $job['curlHandle']);

            self::assertFalse(is_resource($bodyHandle), 'bodyHandle must still be closed even when headerHandle::stream_close() throws');
            self::assertFileDoesNotExist($targetFile.'~');
            self::assertSame([], $this->readDelayedJobs($downloader));
        } finally {
            stream_wrapper_unregister($scheme);
            if (isset($bodyHandle) && is_resource($bodyHandle)) {
                fclose($bodyHandle);
            }
        }
    }

    public function testInitDownloadFopenFailureClosesHeaderRestoresErrorHandlerAndDoesNotUnlink(): void
    {
        $wrapper = new class {
            /** @var resource|null */
            public $context;
            /** @var bool */
            public static $throwOnOpen = false;
            /** @var bool */
            public static $unlinked = false;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                if (self::$throwOnOpen) {
                    throw new \RuntimeException('fopen threw');
                }
                trigger_error('Permission denied', E_USER_WARNING);

                return false;
            }

            public function unlink(string $path): bool
            {
                self::$unlinked = true;

                return true;
            }
        };
        $scheme = 'composer-test-fopen-fail-'.bin2hex(random_bytes(4));
        stream_wrapper_register($scheme, get_class($wrapper));

        /** @var \ArrayObject<int, string> $sentinelHits */
        $sentinelHits = new \ArrayObject();
        set_error_handler(static function (int $code, string $msg) use ($sentinelHits): bool {
            $sentinelHits->append($msg);

            return true;
        });

        try {
            $downloader = $this->createDownloader();

            // 1. fopen() returning false: must throw TransportException, close headerHandle, restore error handler, and NOT unlink target~
            $wrapper::$throwOnOpen = false;
            $wrapper::$unlinked = false;
            $streamsBefore = count(get_resources('stream'));
            try {
                $downloader->download(
                    static function (): void {
                    },
                    static function (): void {
                    },
                    'example.org',
                    'https://example.org/unwritable.zip',
                    [],
                    $scheme.'://unwritable'
                );
                self::fail('Expected TransportException when fopen() returns false');
            } catch (TransportException $e) {
                self::assertStringContainsString('Permission denied', $e->getMessage());
            }

            trigger_error('sentinel-1', E_USER_NOTICE);
            self::assertSame(['sentinel-1'], $sentinelHits->getArrayCopy());
            self::assertSame($streamsBefore, count(get_resources('stream')), 'headerHandle must be closed when fopen() returns false');
            self::assertFalse($wrapper::$unlinked, 'pre-existing unwritable filename~ must not be unlinked when fopen() failed');
            self::assertSame([], $this->readProperty($downloader, 'jobs'));

            // 2. fopen() throwing exception: must restore error handler, close headerHandle, and NOT unlink target~
            $wrapper::$throwOnOpen = true;
            $wrapper::$unlinked = false;
            $streamsBefore2 = count(get_resources('stream'));
            try {
                $downloader->download(
                    static function (): void {
                    },
                    static function (): void {
                    },
                    'example.org',
                    'https://example.org/throwing-fopen.zip',
                    [],
                    $scheme.'://throwing'
                );
                self::fail('Expected RuntimeException when stream_open() throws');
            } catch (\RuntimeException $e) {
                self::assertSame('fopen threw', $e->getMessage());
            }

            trigger_error('sentinel-2', E_USER_NOTICE);
            self::assertSame(['sentinel-1', 'sentinel-2'], $sentinelHits->getArrayCopy());
            self::assertSame($streamsBefore2, count(get_resources('stream')), 'headerHandle must be closed when fopen() throws');
            self::assertFalse($wrapper::$unlinked, 'filename~ must not be unlinked when fopen() threw before succeeding');
            self::assertSame([], $this->readProperty($downloader, 'jobs'));
        } finally {
            restore_error_handler();
            stream_wrapper_unregister($scheme);
            $wrapper::$throwOnOpen = false;
            $wrapper::$unlinked = false;
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitDownloadFailureAfterFopenClosesBothHandlesAndUnlinksPartialFile(): void
    {
        $this->enableCurlMultiStub();

        $wrapper = new class {
            /** @var resource|null */
            public $context;
            /** @var list<string> */
            public static $events = [];
            /** @var int|null */
            private static $streamsAtUnlink = null;
            /** @var bool */
            public static $throwOnUnlink = false;
            /** @var string */
            private $path = '';
            /** @var resource|null */
            private $backing = null;

            public static function reset(): void
            {
                self::$events = [];
                self::$streamsAtUnlink = null;
                self::$throwOnUnlink = false;
            }

            public static function getStreamsAtUnlink(): ?int
            {
                return self::$streamsAtUnlink;
            }

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                $backing = tmpfile();
                if (false === $backing) {
                    return false;
                }
                $this->backing = $backing;
                $this->path = $path;
                self::$events[] = 'open:'.$path;

                return true;
            }

            /**
             * Windows ext/curl requires stream_cast(STREAM_CAST_AS_STREAM) for CURLOPT_FILE
             *
             * @return resource|false
             */
            public function stream_cast(int $castAs)
            {
                return is_resource($this->backing) ? $this->backing : false;
            }

            public function stream_close(): void
            {
                if (is_resource($this->backing)) {
                    fclose($this->backing);
                    $this->backing = null;
                }
                self::$events[] = 'close:'.$this->path;
            }

            public function unlink(string $path): bool
            {
                self::$events[] = 'unlink:'.$path;
                self::$streamsAtUnlink = count(get_resources('stream'));
                if (self::$throwOnUnlink) {
                    throw new \Error('unlink fatal');
                }

                return true;
            }
        };
        $scheme = 'composer-test-post-fopen-'.bin2hex(random_bytes(4));
        stream_wrapper_register($scheme, get_class($wrapper));

        try {
            // 1. Failure in curl_multi_add_handle() after fopen() succeeds
            $wrapper::reset();
            CurlMultiStubState::$addHandleResult = CURLM_INTERNAL_ERROR;
            $downloader = $this->createDownloader();
            $targetFile = $scheme.'://multi-add-fail.zip';
            $streamsBefore = count(get_resources('stream'));

            try {
                $downloader->download(
                    static function (): void {
                    },
                    static function (): void {
                    },
                    'example.org',
                    'https://example.org/multi-add-fail.zip',
                    [],
                    $targetFile
                );
                self::fail('Expected RuntimeException when curl_multi_add_handle() fails');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('CURLM_INTERNAL_ERROR', $e->getMessage());
            }

            self::assertSame(
                ['open:'.$targetFile.'~', 'close:'.$targetFile.'~', 'unlink:'.$targetFile.'~'],
                $wrapper::$events,
                'bodyHandle must be closed before unlinking filename~ on curl_multi_add_handle failure'
            );
            self::assertSame($streamsBefore, $wrapper::getStreamsAtUnlink(), 'both headerHandle and bodyHandle must be closed before unlink() runs');
            self::assertSame($streamsBefore, count(get_resources('stream')));
            self::assertSame([], $this->readProperty($downloader, 'jobs'));

            // 2. Failure in IOInterface::writeError() after $this->jobs[$id] was registered
            $wrapper::reset();
            CurlMultiStubState::$addHandleResult = null;
            $io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
            $io->expects(self::once())
                ->method('writeError')
                ->willThrowException(new \RuntimeException('io write failed'));

            $downloader2 = $this->createDownloader($io);
            $targetFile2 = $scheme.'://io-fail.zip';
            $streamsBefore2 = count(get_resources('stream'));

            try {
                $downloader2->download(
                    static function (): void {
                    },
                    static function (): void {
                    },
                    'example.org',
                    'https://example.org/io-fail.zip',
                    [],
                    $targetFile2
                );
                self::fail('Expected RuntimeException from IOInterface::writeError()');
            } catch (\RuntimeException $e) {
                self::assertSame('io write failed', $e->getMessage());
            }

            self::assertSame(
                ['open:'.$targetFile2.'~', 'close:'.$targetFile2.'~', 'unlink:'.$targetFile2.'~'],
                $wrapper::$events,
                'bodyHandle must be closed before unlinking filename~ on IO failure'
            );
            self::assertSame($streamsBefore2, $wrapper::getStreamsAtUnlink(), 'both headerHandle and bodyHandle must be closed before unlink() runs');
            self::assertSame($streamsBefore2, count(get_resources('stream')));
            self::assertSame([], $this->readProperty($downloader2, 'jobs'));

            // 3. Throwing unlink() during rollback must not mask the original setup exception
            $wrapper::reset();
            $wrapper::$throwOnUnlink = true;
            CurlMultiStubState::$addHandleResult = CURLM_INTERNAL_ERROR;
            $downloader3 = $this->createDownloader();
            $targetFile3 = $scheme.'://unlink-throw.zip';
            $streamsBefore3 = count(get_resources('stream'));

            try {
                $downloader3->download(
                    static function (): void {
                    },
                    static function (): void {
                    },
                    'example.org',
                    'https://example.org/unlink-throw.zip',
                    [],
                    $targetFile3
                );
                self::fail('Expected original RuntimeException when unlink() throws during rollback');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('CURLM_INTERNAL_ERROR', $e->getMessage());
            }

            self::assertSame(
                ['open:'.$targetFile3.'~', 'close:'.$targetFile3.'~', 'unlink:'.$targetFile3.'~'],
                $wrapper::$events
            );
            self::assertSame($streamsBefore3, $wrapper::getStreamsAtUnlink());
            self::assertSame($streamsBefore3, count(get_resources('stream')));
            self::assertSame([], $this->readProperty($downloader3, 'jobs'));
        } finally {
            stream_wrapper_unregister($scheme);
            $wrapper::reset();
        }
    }

    public function testRestartDueJobsSkipsLaterDelayedJobAbortedByEarlierCallback(): void
    {
        $downloader = $this->createDownloader();
        /** @var \ArrayObject<int, \Throwable> $rejected */
        $rejected = new \ArrayObject();

        $job2 = $this->createJob(1, 'other.org');
        $job1 = $this->createJob(1, 'example.org');
        $job1['options'] = ['prevent_url_access_callable' => static function (): bool {
            return true;
        }];
        $job1['reject'] = static function (\Throwable $e) use ($downloader, $job2, $rejected): void {
            $rejected->append($e);
            $downloader->abortRequest((int) $job2['curlHandle']);
        };

        $this->scheduleRetry($downloader, $job1, 1.0);
        $this->scheduleRetry($downloader, $job2, 1.0);
        $this->letWaitsRunOut($downloader);

        self::callPrivate($downloader, 'restartDueJobs');

        self::assertCount(1, $rejected);
        self::assertSame([], $this->readProperty($downloader, 'jobs'), 'a due retry canceled by an earlier callback in the same loop must not be restarted');
        self::assertSame([], $this->readDelayedJobs($downloader));
    }

    /**
     * @param list<string> $headers
     */
    private function createResponse(int $statusCode, array $headers): Response
    {
        array_unshift($headers, 'HTTP/1.1 '.$statusCode.' Status');

        return new Response(['url' => 'https://example.org/packages.json'], $statusCode, $headers, '');
    }

    /**
     * @return mixed[]
     */
    private function createJob(int $retries = 0, string $origin = 'example.org'): array
    {
        return [
            'url' => 'https://'.$origin.'/packages.json',
            'origin' => $origin,
            'attributes' => ['retryAuthFailure' => false, 'redirects' => 0, 'retries' => $retries, 'authRetries' => 0, 'storeAuth' => false, 'ipResolve' => null],
            'options' => [],
            'filename' => null,
            'curlHandle' => curl_init(),
            'resolve' => static function (): void {
            },
            'reject' => static function (): void {
            },
        ];
    }

    private function createDownloader(?IOInterface $io = null): CurlDownloader
    {
        $config = $this->getMockBuilder('Composer\Config')->getMock();
        $config->expects($this->any())
            ->method('get')
            ->will($this->returnCallback(static function ($key) {
                if ($key === 'github-domains' || $key === 'gitlab-domains') {
                    return [];
                }

                return null;
            }));

        return new CurlDownloader($io ?? $this->getMockBuilder('Composer\IO\IOInterface')->getMock(), $config);
    }

    private function createAuthenticatedIO(): IOInterface
    {
        $io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
        $io->method('isInteractive')->willReturn(true);
        $io->method('hasAuthentication')->willReturn(true);

        return $io;
    }

    /**
     * @param mixed[] $job
     */
    private function scheduleRetry(CurlDownloader $downloader, array $job, ?float $delay, int $statusCode = 429): void
    {
        self::callPrivate($downloader, 'restartJobWithDelay', $job, $job['url'], $job['attributes'], $delay, $statusCode);
    }

    private function announceRetryAfterWaits(CurlDownloader $downloader): void
    {
        self::callPrivate($downloader, 'announceRetryAfterWaits');
    }

    /**
     * @param  mixed[] $job
     * @return mixed
     */
    private function decideRetry(array $job, Response $response)
    {
        return self::callPrivate($this->createDownloader(), 'isStatusCodeRetryNeeded', $job, $response);
    }

    /**
     * @return mixed
     */
    private static function parseRetryAfter(Response $response)
    {
        return self::callPrivate(CurlDownloader::class, 'getRetryAfterDelay', $response);
    }

    /**
     * @param  object|class-string $target
     * @param  mixed               ...$args
     * @return mixed
     */
    private static function callPrivate($target, string $method, ...$args)
    {
        $reflection = new \ReflectionMethod($target, $method);
        if (\PHP_VERSION_ID < 80100) {
            $reflection->setAccessible(true);
        }

        return $reflection->invoke(is_object($target) ? $target : null, ...$args);
    }

    /**
     * @return mixed[]
     */
    private function readDelayedJobs(CurlDownloader $downloader): array
    {
        $delayedJobs = $this->readProperty($downloader, 'delayedJobs');
        self::assertIsArray($delayedJobs);

        return $delayedJobs;
    }

    /**
     * @return mixed
     */
    private function readProperty(CurlDownloader $downloader, string $name)
    {
        $property = new \ReflectionProperty($downloader, $name);
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property->getValue($downloader);
    }

    /**
     * Moves every delayed retry and origin hold into the past, as if their wait had run out
     */
    private function letWaitsRunOut(CurlDownloader $downloader): void
    {
        $delayedJobs = $this->readDelayedJobs($downloader);
        foreach (array_keys($delayedJobs) as $i) {
            $delayedJobs[$i]['at'] = 0.0;
        }
        $this->writeProperty($downloader, 'delayedJobs', $delayedJobs);

        $origins = $this->readProperty($downloader, 'retryAfterOrigins');
        self::assertIsArray($origins);
        foreach (array_keys($origins) as $origin) {
            $origins[$origin]['until'] = 0.0;
        }
        $this->writeProperty($downloader, 'retryAfterOrigins', $origins);
    }

    /**
     * @param mixed $value
     */
    private function writeProperty(CurlDownloader $downloader, string $name, $value): void
    {
        $property = new \ReflectionProperty($downloader, $name);
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($downloader, $value);
    }

    private function createTempDir(): string
    {
        $dir = self::getUniqueTmpDirectory();
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function enableCurlMultiStub(): void
    {
        require_once __DIR__.'/../../Fixtures/Util/Http/curl_multi_stub.php';
        CurlMultiStubState::reset();
        CurlMultiStubState::$enabled = true;
    }

    /**
     * @return resource
     */
    private function createLocalServer()
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $server) {
            self::markTestSkipped('Could not open a local socket: '.$errstr);
        }
        $this->sockets[] = $server;

        return $server;
    }

    /**
     * @param  resource      $server
     * @return resource|null the connection which was waiting, if any
     */
    private function acceptClient($server)
    {
        $client = @stream_socket_accept($server, 0);
        if (false === $client) {
            return null;
        }
        $this->sockets[] = $client;

        return $client;
    }

    /**
     * @param callable(): bool $condition
     */
    private function tickUntil(CurlDownloader $downloader, callable $condition): void
    {
        // the local server never finishes its responses, so do not let curl_multi_select() wait for them
        $this->writeProperty($downloader, 'selectTimeout', 0.01);
        $deadline = microtime(true) + 5;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                self::fail('Timed out waiting for the transfer');
            }
            $downloader->tick();
        }
        // let any further progress of the rejected transfer surface
        for ($i = 0; $i < 10; $i++) {
            $downloader->tick();
        }
    }
}
