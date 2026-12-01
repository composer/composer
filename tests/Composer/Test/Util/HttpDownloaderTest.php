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
