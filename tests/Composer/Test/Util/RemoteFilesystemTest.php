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
use Composer\Downloader\TransportException;
use Composer\IO\IOInterface;
use Composer\Util\AuthHelper;
use Composer\Util\RemoteFilesystem;
use Composer\Test\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;
use ReflectionProperty;

final class RemoteFilesystemTest extends TestCase
{
    public function testGetOptionsForUrl(): void
    {
        $io = $this->getIOInterfaceMock();
        $io
            ->expects($this->once())
            ->method('hasAuthentication')
            ->willReturn(false)
        ;

        $res = $this->callGetOptionsForUrl($io, ['http://example.org', []]);
        self::assertTrue(isset($res['http']['header']) && is_array($res['http']['header']), 'getOptions must return an array with headers');
    }

    public function testGetOptionsForUrlWithAuthorization(): void
    {
        $io = $this->getIOInterfaceMock();
        $io
            ->expects($this->once())
            ->method('hasAuthentication')
            ->willReturn(true)
        ;
        $io
            ->expects($this->once())
            ->method('getAuthentication')
            ->willReturn(['username' => 'login', 'password' => 'password'])
        ;

        $options = $this->callGetOptionsForUrl($io, ['http://example.org', []]);

        $found = false;
        foreach ($options['http']['header'] as $header) {
            if (0 === strpos($header, 'Authorization: Basic')) {
                $found = true;
            }
        }
        self::assertTrue($found, 'getOptions must have an Authorization header');
    }

    public function testGetOptionsForUrlWithStreamOptions(): void
    {
        $io = $this->getIOInterfaceMock();
        $io
            ->expects($this->once())
            ->method('hasAuthentication')
            ->willReturn(true)
        ;

        $io
            ->expects($this->once())
            ->method('getAuthentication')
            ->willReturn(['username' => null, 'password' => null])
        ;

        $streamOptions = ['ssl' => [
            'allow_self_signed' => true,
        ]];

        $res = $this->callGetOptionsForUrl($io, ['https://example.org', []], $streamOptions);
        self::assertTrue(
            isset($res['ssl'], $res['ssl']['allow_self_signed']) && true === $res['ssl']['allow_self_signed'],
            'getOptions must return an array with a allow_self_signed set to true'
        );
    }

    public function testGetOptionsForUrlWithCallOptionsKeepsHeader(): void
    {
        $io = $this->getIOInterfaceMock();
        $io
            ->expects($this->once())
            ->method('hasAuthentication')
            ->willReturn(true)
        ;

        $io
            ->expects($this->once())
            ->method('getAuthentication')
            ->willReturn(['username' => null, 'password' => null])
        ;

        $streamOptions = ['http' => [
            'header' => 'Foo: bar',
        ]];

        $res = $this->callGetOptionsForUrl($io, ['https://example.org', $streamOptions]);
        self::assertTrue(isset($res['http']['header']), 'getOptions must return an array with a http.header key');

        $found = false;
        foreach ($res['http']['header'] as $header) {
            if ($header === 'Foo: bar') {
                $found = true;
            }
        }

        self::assertTrue($found, 'getOptions must have a Foo: bar header');
        self::assertGreaterThan(1, count($res['http']['header']));
    }

    public function testCallbackGetFileSize(): void
    {
        $fs = new RemoteFilesystem($this->getIOInterfaceMock(), $this->getConfigMock());
        $this->callCallbackGet($fs, STREAM_NOTIFY_FILE_SIZE_IS, 0, '', 0, 0, 20);
        self::assertAttributeEqualsCustom(20, 'bytesMax', $fs);
    }

    public function testCallbackGetNotifyProgress(): void
    {
        $io = $this->getIOInterfaceMock();
        $io
            ->expects($this->once())
            ->method('overwriteError')
        ;

        $fs = new RemoteFilesystem($io, $this->getConfigMock());
        $this->setAttribute($fs, 'bytesMax', 20);
        $this->setAttribute($fs, 'progress', true);

        $this->callCallbackGet($fs, STREAM_NOTIFY_PROGRESS, 0, '', 0, 10, 20);
        self::assertAttributeEqualsCustom(50, 'lastProgress', $fs);
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testCallbackGetPassesThrough404(): void
    {
        $fs = new RemoteFilesystem($this->getIOInterfaceMock(), $this->getConfigMock());

        $this->callCallbackGet($fs, STREAM_NOTIFY_FAILURE, 0, 'HTTP/1.1 404 Not Found', 404, 0, 0);
    }

    public function testGetContents(): void
    {
        $fs = new RemoteFilesystem($this->getIOInterfaceMock(), $this->getConfigMock());

        self::assertStringContainsString('testGetContents', (string) $fs->getContents('http://example.org', 'file://'.__FILE__));
    }

    public function testCopy(): void
    {
        $fs = new RemoteFilesystem($this->getIOInterfaceMock(), $this->getConfigMock());

        $file = $this->createTempFile();
        self::assertTrue($fs->copy('http://example.org', 'file://'.__FILE__, $file));
        self::assertFileExists($file);
        self::assertStringContainsString('testCopy', (string) file_get_contents($file));
        unlink($file);
    }

    public function testCopyWithNoRetryOnFailure(): void
    {
        self::expectException('Composer\Downloader\TransportException');
        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents']);

        $fs->expects($this->once())->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header): string {
                $http_response_header = ['http/1.1 401 unauthorized'];

                return '';
            });

        $file = $this->createTempFile();
        unlink($file);

        $fs->copy(
            'http://example.org',
            'file://' . __FILE__,
            $file,
            true,
            ['retry-auth-failure' => false]
        );
    }

    public function testCopyWithSuccessOnRetry(): void
    {
        $authHelper = $this->getAuthHelperWithMockedMethods(['promptAuthIfNeeded']);
        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents'], $authHelper);

        $authHelper->expects($this->once())
            ->method('promptAuthIfNeeded')
            ->willReturn([
                'storeAuth' => true,
                'retry' => true,
            ]);

        $counter = 0;
        $fs->expects($this->exactly(2))
            ->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header) use (&$counter): string {
                if ($counter++ === 0) {
                    $http_response_header = ['http/1.1 401 unauthorized'];

                    return '';
                } else {
                    $http_response_header = ['http/1.1 200 OK'];

                    return '<?php $copied = "Copied"; ';
                }
            });

        $file = $this->createTempFile();

        $copyResult = $fs->copy(
            'http://example.org',
            'file://' . __FILE__,
            $file,
            true,
            ['retry-auth-failure' => true]
        );

        self::assertTrue($copyResult);
        self::assertFileExists($file);
        self::assertStringContainsString('Copied', (string) file_get_contents($file));

        unlink($file);
    }

    /**
     * @dataProvider provideDisallowedRedirectSchemes
     */
    public function testRedirectToDisallowedSchemeIsRejected(string $location): void
    {
        self::expectException('Composer\Downloader\TransportException');
        self::expectExceptionMessage('only http and https redirects are supported');

        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents']);
        $fs->expects($this->once())->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header) use ($location): string {
                $http_response_header = ['HTTP/1.1 302 Found', 'Location: '.$location];

                return '';
            });

        $fs->getContents('http://example.org', 'http://example.org/packages.json', false);
    }

    /**
     * @dataProvider provideFailedResponseHeaders
     * @param string[] $responseHeaders
     */
    public function testErrorMessagesDoNotContainUrlCredentials(array $responseHeaders): void
    {
        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents']);
        $fs->expects($this->once())->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header) use ($responseHeaders): string {
                $http_response_header = $responseHeaders;

                return '';
            });

        try {
            $fs->getContents('example.org', 'https://user:secret@example.org/packages.json', false);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertStringContainsString('https://user:***@example.org/packages.json', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string[]}>
     */
    public static function provideFailedResponseHeaders(): array
    {
        return [
            'not found' => [['HTTP/1.1 404 Not Found']],
            'redirect without location' => [['HTTP/1.1 302 Found']],
        ];
    }

    /**
     * @dataProvider provideRedirectHeaderCases
     */
    public function testCredentialHeadersAreOnlyKeptOnSameOriginRedirects(string $location, bool $expectAuthHeader): void
    {
        $sentHeaders = [];
        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents']);
        $fs->expects($this->exactly(2))->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header) use ($location, &$sentHeaders): string {
                $sentHeaders[] = implode("\n", (array) stream_context_get_options($ctx)['http']['header']);
                $http_response_header = count($sentHeaders) === 1 ? ['HTTP/1.1 302 Found', 'Location: '.$location] : ['HTTP/1.1 200 OK'];

                return 'ok';
            });

        $fs->getContents('example.org', 'https://example.org/packages.json', false, ['http' => ['header' => ['Authorization: Bearer abc', 'X-Custom: 1']]]);

        self::assertStringContainsString('Authorization: Bearer abc', $sentHeaders[0]);
        self::assertSame($expectAuthHeader, str_contains($sentHeaders[1], 'Authorization: Bearer abc'));
        self::assertSame($expectAuthHeader, str_contains($sentHeaders[1], 'X-Custom: 1'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideRedirectHeaderCases(): array
    {
        return [
            'same origin, absolute path' => ['/other.json', true],
            'same origin, absolute url' => ['https://example.org:443/other.json', true],
            'other host' => ['https://example.net/other.json', false],
            'other scheme' => ['http://example.org/other.json', false],
            'other port' => ['https://example.org:8443/other.json', false],
        ];
    }

    /**
     * @dataProvider provideRedirectOrigins
     */
    public function testRedirectTargetOriginIncludesPort(string $location, string $expectedOrigin): void
    {
        $origins = [];
        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents']);
        $fs->expects($this->exactly(2))->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header) use ($location, &$origins): string {
                $origins[] = $originUrl;
                $http_response_header = count($origins) === 1 ? ['HTTP/1.1 302 Found', 'Location: '.$location] : ['HTTP/1.1 200 OK'];

                return 'ok';
            });

        $fs->getContents('example.org:8443', 'https://example.org:8443/packages.json', false);

        self::assertSame(['example.org:8443', $expectedOrigin], $origins);
    }

    public function testRelativeRedirectIsResolvedAgainstTheRequestedUrl(): void
    {
        $urls = [];
        $fs = $this->getRemoteFilesystemWithMockedMethods(['getRemoteContents']);
        $fs->expects($this->exactly(2))->method('getRemoteContents')
            ->willReturnCallback(static function ($originUrl, $fileUrl, $ctx, &$http_response_header) use (&$urls): string {
                $urls[] = $fileUrl;
                $http_response_header = count($urls) === 1 ? ['HTTP/1.1 302 Found', 'Location: 1.0.0.zip'] : ['HTTP/1.1 200 OK'];

                return 'ok';
            });

        $fs->getContents('example.org', 'https://example.org/dist/latest.zip?sig=ab/cd', false);

        self::assertSame(['https://example.org/dist/latest.zip?sig=ab/cd', 'https://example.org/dist/1.0.0.zip'], $urls);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideRedirectOrigins(): array
    {
        return [
            'same origin' => ['/other.json', 'example.org:8443'],
            'other port' => ['https://example.org:9443/other.json', 'example.org:9443'],
            'default port' => ['https://example.org/other.json', 'example.org'],
            'other host' => ['https://example.net:8443/other.json', 'example.net:8443'],
        ];
    }

    /**
     * @return string[][]
     */
    public static function provideDisallowedRedirectSchemes(): array
    {
        return [
            ['file://localhost/etc/passwd'],
            ['phar://archive.phar/file'],
            ['data://text/plain;base64,Zm9v'],
        ];
    }

    /**
     * @group TLS
     */
    public function testGetOptionsForUrlCreatesSecureTlsDefaults(): void
    {
        $io = $this->getIOInterfaceMock();

        $res = $this->callGetOptionsForUrl($io, ['example.org', ['ssl' => ['cafile' => '/some/path/file.crt']]], [], 'http://www.example.org');

        self::assertTrue(isset($res['ssl']['ciphers']));
        self::assertMatchesRegularExpression('|!aNULL:!eNULL:!EXPORT:!DES:!3DES:!RC4:!MD5:!PSK:!aECDH:!EDH-DSS-DES-CBC3-SHA:!EDH-RSA-DES-CBC3-SHA:!KRB5-DES-CBC3-SHA|', $res['ssl']['ciphers']);
        self::assertTrue($res['ssl']['verify_peer']);
        self::assertTrue($res['ssl']['SNI_enabled']);
        self::assertEquals(7, $res['ssl']['verify_depth']);
        self::assertEquals('/some/path/file.crt', $res['ssl']['cafile']);
        if (version_compare(PHP_VERSION, '5.4.13') >= 0) {
            self::assertTrue($res['ssl']['disable_compression']);
        } else {
            self::assertFalse(isset($res['ssl']['disable_compression']));
        }
    }

    /**
     * Provides URLs to public downloads at BitBucket.
     *
     * @return string[][]
     */
    public static function provideBitbucketPublicDownloadUrls(): array
    {
        return [
            ['https://bitbucket.org/seldaek/composer-live-test-repo/raw/master/composer-unit-test-download-me.txt', '1234'],
        ];
    }

    /**
     * Tests that a BitBucket public download is correctly retrieved.
     *
     * @dataProvider provideBitbucketPublicDownloadUrls
     * @param non-empty-string $url
     * @requires PHP 7.4.17
     */
    public function testBitBucketPublicDownload(string $url, string $contents): void
    {
        $io = $this
            ->getMockBuilder('Composer\IO\ConsoleIO')
            ->disableOriginalConstructor()
            ->getMock();

        $rfs = new RemoteFilesystem($io, $this->getConfigMock());
        $hostname = parse_url($url, PHP_URL_HOST);

        try {
            $result = $rfs->getContents($hostname, $url, false);
        } catch (\Exception $e) {
            if (str_contains($e->getMessage(), 'Connection timed out')) {
                $this->markTestSkipped('Bitbucket unreliability skip');
            }

            throw $e;
        }

        self::assertEquals($contents, $result);
    }

    /**
     * @param mixed[] $args
     * @param mixed[] $options
     *
     * @return mixed[]
     */
    private function callGetOptionsForUrl(IOInterface $io, array $args = [], array $options = [], string $fileUrl = ''): array
    {
        $fs = new RemoteFilesystem($io, $this->getConfigMock(), $options);
        $ref = new ReflectionMethod($fs, 'getOptionsForUrl');
        $prop = new ReflectionProperty($fs, 'fileUrl');
        (\PHP_VERSION_ID < 80100) and $ref->setAccessible(true);
        (\PHP_VERSION_ID < 80100) and $prop->setAccessible(true);

        $prop->setValue($fs, $fileUrl);

        return $ref->invokeArgs($fs, $args);
    }

    /**
     * @return MockObject|Config
     */
    private function getConfigMock()
    {
        $config = $this->getMockBuilder('Composer\Config')->getMock();
        $config
            ->method('get')
            ->willReturnCallback(static function ($key): ?array {
                if ($key === 'github-domains' || $key === 'gitlab-domains') {
                    return [];
                }

                return null;
            });

        return $config;
    }

    private function callCallbackGet(RemoteFilesystem $fs, int $notificationCode, int $severity, string $message, int $messageCode, int $bytesTransferred, int $bytesMax): void
    {
        $ref = new ReflectionMethod($fs, 'callbackGet');
        (\PHP_VERSION_ID < 80100) and $ref->setAccessible(true);
        $ref->invoke($fs, $notificationCode, $severity, $message, $messageCode, $bytesTransferred, $bytesMax);
    }

    /**
     * @param object|string $object
     * @param mixed         $value
     */
    private function setAttribute($object, string $attribute, $value): void
    {
        $attr = new ReflectionProperty($object, $attribute);
        (\PHP_VERSION_ID < 80100) and $attr->setAccessible(true);
        $attr->setValue($object, $value);
    }

    /**
     * @param mixed         $value
     * @param object|string $object
     */
    private function assertAttributeEqualsCustom($value, string $attribute, $object): void
    {
        $attr = new ReflectionProperty($object, $attribute);
        (\PHP_VERSION_ID < 80100) and $attr->setAccessible(true);
        self::assertSame($value, $attr->getValue($object));
    }

    /**
     * @return MockObject|IOInterface
     */
    private function getIOInterfaceMock()
    {
        return $this->getMockBuilder('Composer\IO\IOInterface')->getMock();
    }

    /**
     * @param string[] $mockedMethods
     *
     * @return RemoteFilesystem|MockObject
     */
    private function getRemoteFilesystemWithMockedMethods(array $mockedMethods, ?AuthHelper $authHelper = null)
    {
        return $this->getMockBuilder('Composer\Util\RemoteFilesystem')
            ->setConstructorArgs([
                $this->getIOInterfaceMock(),
                $this->getConfigMock(),
                [],
                false,
                $authHelper,
            ])
            ->onlyMethods($mockedMethods)
            ->getMock();
    }

    /**
     * @param string[] $mockedMethods
     *
     * @return AuthHelper|MockObject
     */
    private function getAuthHelperWithMockedMethods(array $mockedMethods)
    {
        return $this->getMockBuilder('Composer\Util\AuthHelper')
            ->setConstructorArgs([
                $this->getIOInterfaceMock(),
                $this->getConfigMock(),
            ])
            ->onlyMethods($mockedMethods)
            ->getMock();
    }
}
