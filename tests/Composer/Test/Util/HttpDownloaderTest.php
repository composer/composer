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

use Composer\IO\BufferIO;
use Composer\Util\Http\CurlDownloader;
use Composer\Util\HttpDownloader;
use PHPUnit\Framework\TestCase;

class HttpDownloaderTest extends TestCase
{
    /**
     * @return \PHPUnit\Framework\MockObject\MockObject&\Composer\Config
     */
    private function getConfigMock()
    {
        $config = $this->getMockBuilder('Composer\Config')->getMock();
        $config->expects($this->any())
            ->method('get')
            ->will($this->returnCallback(static function ($key) {
                if ($key === 'github-domains' || $key === 'gitlab-domains') {
                    return [];
                }
            }));

        return $config;
    }

    /**
     * @group slow
     */
    public function testCaptureAuthenticationParamsFromUrl(): void
    {
        $io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
        $io->expects($this->once())
            ->method('setAuthentication')
            ->with($this->equalTo('github.com'), $this->equalTo('user'), $this->equalTo('pass'));

        $fs = new HttpDownloader($io, $this->getConfigMock());
        try {
            $fs->get('https://user:pass@github.com/composer/composer/404');
        } catch (\Composer\Downloader\TransportException $e) {
            self::assertNotEquals(200, $e->getCode());
        }
    }

    public function testPreventUrlAccessCallableBlocksDownload(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $this->withNetworkEnabled(function (): void {
            $io = $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
            $downloader = new HttpDownloader($io, $this->getConfigMock());

            $this->expectException(\Composer\Downloader\TransportException::class);
            $this->expectExceptionMessage('Access to "https://example.org/blocked" is blocked.');

            $downloader->get('https://example.org/blocked', [
                'prevent_url_access_callable' => static function (string $url): bool {
                    return true;
                },
            ]);
        });
    }

    public function testParkedRetriesDoNotHoldUpQueuedRequests(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $this->withNetworkEnabled(function (): void {
            $downloader = new HttpDownloader(new BufferIO(), $this->getConfigMock());
            $downloader->enableAsync();
            $this->setProperty($downloader, 'maxJobs', 1);

            // only one request fits in the slot
            $curl = $this->createCurlMock(0);
            $curl->expects(self::once())->method('download');
            $this->setProperty($downloader, 'curl', $curl);
            $downloader->add('https://example.org/a');
            $downloader->add('https://example.org/b');
            $downloader->countActiveJobs();

            // the first request is parked on a Retry-After, which frees its slot for the second one
            $curl = $this->createCurlMock(1);
            $curl->expects(self::once())->method('download');
            $this->setProperty($downloader, 'curl', $curl);
            $downloader->countActiveJobs();
        });
    }

    public function testNoRequestIsStartedToAnOriginWhichAskedToBeLeftAlone(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('curl extension is required');
        }

        $this->withNetworkEnabled(function (): void {
            $downloader = new HttpDownloader(new BufferIO(), $this->getConfigMock());
            $downloader->enableAsync();
            $this->setProperty($downloader, 'maxJobs', 2);

            // the origin asked to be left alone, so only the request to the other one is sent
            $curl = $this->createCurlMock(0, 'example.org');
            $curl->expects(self::once())->method('download')->with(self::anything(), self::anything(), 'other.org', 'https://other.org/b');
            $this->setProperty($downloader, 'curl', $curl);
            $downloader->add('https://example.org/a');
            $downloader->add('https://other.org/b');
            $downloader->countActiveJobs();

            // once the hold has run out the queued request is sent
            $curl = $this->createCurlMock(0);
            $curl->expects(self::once())->method('download')->with(self::anything(), self::anything(), 'example.org', 'https://example.org/a');
            $this->setProperty($downloader, 'curl', $curl);
            $downloader->countActiveJobs();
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
            $downloader = new class(new BufferIO(), $this->getConfigMock()) extends HttpDownloader {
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
            $downloader->enableAsync();

            $curlProperty = new \ReflectionProperty(HttpDownloader::class, 'curl');
            if (\PHP_VERSION_ID < 80100) {
                $curlProperty->setAccessible(true);
            }
            $curl = $curlProperty->getValue($downloader);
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
            $downloader->onPoll = static function (int $pollCount) use ($curl, $originsProperty): void {
                if ($pollCount === 15) {
                    $origins = $originsProperty->getValue($curl);
                    if (is_array($origins) && isset($origins['example.org'])) {
                        $origins['example.org']['until'] = 0.0;
                        $originsProperty->setValue($curl, $origins);
                    }
                }
            };

            $blockedAtPoll = null;
            $promise = $downloader->add('https://example.org/queued', [
                'prevent_url_access_callable' => static function () use ($downloader, &$blockedAtPoll): bool {
                    $blockedAtPoll = $downloader->pollCount;

                    return true;
                },
            ]);
            $caught = null;
            $promise->then(static function (): void {
            }, static function (\Throwable $e) use (&$caught): void {
                $caught = $e;
            });

            $this->resetUtilUsleepProbe();
            $downloader->wait();

            self::assertInstanceOf(\Composer\Downloader\TransportException::class, $caught);
            self::assertSame(16, $downloader->pollCount);
            self::assertSame(16, $blockedAtPoll);
            self::assertSame(array_fill(0, 15, 1000), $this->getUtilUsleepProbeCalls());
        });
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

    /**
     * @return \PHPUnit\Framework\MockObject\MockObject&CurlDownloader
     */
    private function createCurlMock(int $delayedJobs, ?string $originOnHold = null)
    {
        $curl = $this->getMockBuilder(CurlDownloader::class)->disableOriginalConstructor()->getMock();
        $curl->method('countDelayedJobs')->willReturn($delayedJobs);
        $curl->method('isOriginOnHold')->willReturnCallback(static function (string $origin) use ($originOnHold): bool {
            return $origin === $originOnHold;
        });

        return $curl;
    }

    /**
     * @param mixed $value
     */
    private function setProperty(HttpDownloader $downloader, string $name, $value): void
    {
        $property = new \ReflectionProperty($downloader, $name);
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($downloader, $value);
    }

    /**
     * @param callable(): void $callback
     */
    private function withNetworkEnabled(callable $callback): void
    {
        $hadServer = array_key_exists('COMPOSER_DISABLE_NETWORK', $_SERVER);
        $previousServer = $_SERVER['COMPOSER_DISABLE_NETWORK'] ?? null;
        $_SERVER['COMPOSER_DISABLE_NETWORK'] = '0';
        try {
            $callback();
        } finally {
            if ($hadServer) {
                $_SERVER['COMPOSER_DISABLE_NETWORK'] = $previousServer;
            } else {
                unset($_SERVER['COMPOSER_DISABLE_NETWORK']);
            }
        }
    }
}
