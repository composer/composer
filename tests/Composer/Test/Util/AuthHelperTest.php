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

use Composer\IO\IOInterface;
use Composer\Test\TestCase;
use Composer\Util\AuthHelper;
use Composer\Util\Bitbucket;

/**
 * @author Michael Chekin <mchekin@gmail.com>
 */
class AuthHelperTest extends TestCase
{
    /** @var IOInterface&\PHPUnit\Framework\MockObject\MockObject */
    private $io;

    /** @var \Composer\Config&\PHPUnit\Framework\MockObject\MockObject */
    private $config;

    /** @var AuthHelper */
    private $authHelper;

    protected function setUp(): void
    {
        $this->io = $this
            ->getMockBuilder('Composer\IO\IOInterface')
            ->disableOriginalConstructor()
            ->getMock();

        $this->config = $this->getMockBuilder('Composer\Config')->getMock();

        $this->authHelper = new AuthHelper($this->io, $this->config);
    }

    public function testAddAuthenticationHeaderWithoutAuthCredentials(): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];
        $origin = 'http://example.org';
        $url = 'file://' . __FILE__;

        $this->io->expects($this->once())
            ->method('hasAuthentication')
            ->with($origin)
            ->willReturn(false);

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($headers, $options['http']['header']);
    }

    public function testAddAuthenticationHeaderWithBearerPassword(): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];
        $origin = 'http://example.org';
        $url = 'file://' . __FILE__;
        $auth = [
            'username' => 'my_username',
            'password' => 'bearer',
        ];

        $this->expectsAuthentication($origin, $auth);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with('Using Bearer token authentication', true, IOInterface::DEBUG);

        $expectedHeaders = array_merge($headers, ['Authorization: Bearer ' . $auth['username']]);

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($expectedHeaders, $options['http']['header']);
    }

    public function testAddAuthenticationHeaderWithGithubToken(): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];
        $origin = 'github.com';
        $url = 'https://api.github.com/';
        $auth = [
            'username' => 'my_username',
            'password' => 'x-oauth-basic',
        ];

        $this->expectsAuthentication($origin, $auth);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with('Using GitHub token authentication', true, IOInterface::DEBUG);

        $expectedHeaders = array_merge($headers, ['Authorization: token ' . $auth['username']]);
        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($expectedHeaders, $options['http']['header']);
    }

    public function testAddAuthenticationOptionsForClientCertificate(): void
    {
        $options = [];
        $origin = 'example.org';
        $url = 'file://' . __FILE__;
        $certificateConfiguration = [
            'local_cert' => 'certificate value',
            'local_pk' => 'key value',
            'passphrase' => 'passphrase value',
        ];
        $this->config->method('get')->willReturnMap([
            ['client-certificate', 0, [$origin => $certificateConfiguration]],
        ]);
        $this->io->method('hasAuthentication')->willReturn(false);
        $this->io->expects($this->once())
            ->method('writeError')
            ->with('Using SSL client certificate', true, IOInterface::DEBUG);

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);
        self::assertArrayHasKey('ssl', $options);

        self::assertSame($certificateConfiguration, $options['ssl']);
        self::assertSame([], $options['http']['header']);
    }

    public function testAddAuthenticationOptionsAppliesCanonicalDomainClientCertificateToApiDomain(): void
    {
        $certificateConfiguration = ['local_cert' => '/path/to/certificate.pem'];
        $this->config->method('get')->willReturnMap([
            ['client-certificate', 0, ['github.com' => $certificateConfiguration]],
        ]);
        $this->io->method('hasAuthentication')->willReturn(false);

        $options = $this->authHelper->addAuthenticationOptions([], 'api.github.com', 'https://api.github.com/repos/acme/repo');

        self::assertSame($certificateConfiguration, $options['ssl']);
    }

    public function testPromptAuthIfNeededAsksForCredentialsWhenOnlyAClientCertificateIsConfigured(): void
    {
        $origin = 'example.org';
        $this->config->method('get')->willReturnMap([
            ['github-domains', 0, []],
            ['gitlab-domains', 0, []],
            ['client-certificate', 0, [$origin => ['local_cert' => '/path/to/certificate.pem']]],
            ['store-auths', 0, 'prompt'],
        ]);
        $this->io->method('isInteractive')->willReturn(true);
        $this->io->method('hasAuthentication')->willReturn(false);
        $this->io->expects($this->once())->method('ask')->willReturn('user');
        $this->io->expects($this->once())->method('askAndHideAnswer')->willReturn('pass');
        $this->io->expects($this->once())->method('setAuthentication')->with($origin, 'user', 'pass');

        $result = $this->authHelper->promptAuthIfNeeded('https://example.org/packages.json', $origin, 401, 'Unauthorized');

        self::assertSame(['retry' => true, 'storeAuth' => 'prompt'], $result);
    }

    public function testAddAuthenticationOptionsForClientCertificateAndGitlabToken(): void
    {
        $options = [];
        $origin = 'gitlab.example.org';
        $url = 'https://gitlab.example.org/api/v4/group/acme/-/packages/composer/packages.json';
        $certificateConfiguration = [
            'local_cert' => '/path/to/certificate.pem',
            'local_pk' => '/path/to/key.pem',
        ];
        $this->config->method('get')->willReturnMap([
            ['client-certificate', 0, [$origin => $certificateConfiguration]],
            ['gitlab-domains', 0, [$origin]],
        ]);
        $this->expectsAuthentication($origin, ['username' => 'my-token', 'password' => 'private-token']);

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($certificateConfiguration, $options['ssl']);
        self::assertSame(['PRIVATE-TOKEN: my-token'], $options['http']['header']);
    }

    public function testAddAuthenticationOptionsIgnoresClientCertificateWithoutLocalCert(): void
    {
        $origin = 'example.org';
        $url = 'https://example.org/packages.json';
        $this->config->method('get')->willReturnMap([
            ['client-certificate', 0, [$origin => ['local_pk' => '/path/to/key.pem']]],
        ]);
        $this->io->method('hasAuthentication')->willReturn(false);
        $this->io->expects($this->once())
            ->method('writeError')
            ->with('<warning>Warning: Client certificate configuration is missing key `local_cert` for example.org.</warning>');

        $options = $this->authHelper->addAuthenticationOptions([], $origin, $url);
        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertArrayNotHasKey('ssl', $options);
    }

    /**
     * @return array<string, array{array{username: string, password: string}, string, string, string}>
     */
    public static function gitlabAuthenticationProvider(): array
    {
        return [
            'oauth token' => [['username' => 'my_token', 'password' => 'oauth2'], 'Using GitLab OAuth token authentication', 'Authorization: Bearer my_token', 'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=abc'],
            'private token' => [['username' => 'my_token', 'password' => 'private-token'], 'Using GitLab private token authentication', 'PRIVATE-TOKEN: my_token', 'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=abc'],
            // GitLab's Composer package registry only accepts job tokens via basic auth
            'CI job token, registry' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using HTTP basic authentication with username "gitlab-ci-token"', 'Authorization: Basic Z2l0bGFiLWNpLXRva2VuOm15X3Rva2Vu', 'https://gitlab.com/api/v4/group/123/-/packages/composer/packages.json'],
            // GitLab::authorizeOAuth swaps the slots, so both orderings must work
            'CI job token, slots swapped, registry' => [['username' => 'my_token', 'password' => 'gitlab-ci-token'], 'Using HTTP basic authentication with username "gitlab-ci-token"', 'Authorization: Basic Z2l0bGFiLWNpLXRva2VuOm15X3Rva2Vu', 'https://gitlab.com/api/v4/projects/123/packages/composer/archives/foo/bar.zip?sha=abc'],
            'CI job token, registry on sub-path install' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using HTTP basic authentication with username "gitlab-ci-token"', 'Authorization: Basic Z2l0bGFiLWNpLXRva2VuOm15X3Rva2Vu', 'https://gitlab.com/gitlab/api/v4/group/123/-/packages/composer/p2/foo/bar.json'],
            'CI job token, project registry root' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using HTTP basic authentication with username "gitlab-ci-token"', 'Authorization: Basic Z2l0bGFiLWNpLXRva2VuOm15X3Rva2Vu', 'https://gitlab.com/api/v4/projects/123/packages/composer'],
            // everywhere else GitLab accepts job tokens via the JOB-TOKEN header
            'CI job token, repository API' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using GitLab CI job token authentication', 'JOB-TOKEN: my_token', 'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/archive.zip?sha=abc'],
            'CI job token, slots swapped, repository API' => [['username' => 'my_token', 'password' => 'gitlab-ci-token'], 'Using GitLab CI job token authentication', 'JOB-TOKEN: my_token', 'https://gitlab.com/api/v4/projects/foo%2Fbar/repository/files/composer%2Ejson/raw?ref=abc'],
            'CI job token, repository API on sub-path install' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using GitLab CI job token authentication', 'JOB-TOKEN: my_token', 'https://gitlab.com/gitlab/api/v4/projects/123/repository/tags?per_page=100'],
            'CI job token, job artifacts' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using GitLab CI job token authentication', 'JOB-TOKEN: my_token', 'https://gitlab.com/api/v4/projects/123/jobs/artifacts/main/download?job=build'],
            'CI job token, registry-like query string' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using GitLab CI job token authentication', 'JOB-TOKEN: my_token', 'https://gitlab.com/api/v4/projects/123/repository/files/foo/raw?ref=/api/v4/projects/x/packages/composer/'],
            'CI job token, project root' => [['username' => 'gitlab-ci-token', 'password' => 'my_token'], 'Using GitLab CI job token authentication', 'JOB-TOKEN: my_token', 'https://gitlab.com/api/v4/projects/foo%2Fbar'],
        ];
    }

    /**
     * @dataProvider gitlabAuthenticationProvider
     *
     * @param array<string, string> $auth
     *
     * @phpstan-param array{username: string, password: string} $auth
     */
    public function testAddAuthenticationHeaderWithGitlabToken(array $auth, string $expectedMessage, string $expectedHeader, string $url): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];
        $origin = 'gitlab.com';

        $this->expectsAuthentication($origin, $auth);

        $this->config->method('get')->willReturnMap([
            ['client-certificate', 0, []],
            ['gitlab-domains', 0, [$origin]],
        ]);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with($expectedMessage, true, IOInterface::DEBUG);

        $expectedHeaders = array_merge($headers, [$expectedHeader]);
        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($expectedHeaders, $options['http']['header']);
    }

    public function testAddAuthenticationHeaderWithBitbucketOathToken(): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];
        $origin = 'bitbucket.org';
        $url = 'https://bitbucket.org/site/oauth2/authorize';
        $auth = [
            'username' => 'x-token-auth',
            'password' => 'my_password',
        ];

        $this->expectsAuthentication($origin, $auth);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with('Using Bitbucket OAuth token authentication', true, IOInterface::DEBUG);

        $expectedHeaders = array_merge($headers, ['Authorization: Bearer ' . $auth['password']]);
        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($expectedHeaders, $options['http']['header']);
    }

    public static function bitbucketPublicUrlProvider(): array
    {
        return [
            ['https://bitbucket.org/user/repo/downloads/whatever'],
            ['https://bbuseruploads.s3.amazonaws.com/9421ee72-638e-43a9-82ea-39cfaae2bfaa/downloads/b87c59d9-54f3-4922-b711-d89059ec3bcf'],
        ];
    }

    /**
     * @dataProvider bitbucketPublicUrlProvider
     */
    public function testAddAuthenticationHeaderWithBitbucketPublicUrl(string $url): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];
        $origin = 'bitbucket.org';
        $auth = [
            'username' => 'x-token-auth',
            'password' => 'my_password',
        ];

        $this->expectsAuthentication($origin, $auth);

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);
        self::assertSame($headers, $options['http']['header']);
    }

    public static function basicHttpAuthenticationProvider(): array
    {
        return [
            [
                Bitbucket::OAUTH2_ACCESS_TOKEN_URL,
                'bitbucket.org',
                [
                    'username' => 'x-token-auth',
                    'password' => 'my_password',
                ],
            ],
            [
                'https://some-api.url.com',
                'some-api.url.com',
                [
                    'username' => 'my_username',
                    'password' => 'my_password',
                ],
            ],
            [
                'https://gitlab.com',
                'gitlab.com',
                [
                    'username' => 'my_username',
                    'password' => 'my_password',
                ],
            ],
        ];
    }

    /**
     * @dataProvider basicHttpAuthenticationProvider
     *
     * @param array<string, string|null>                                  $auth
     *
     * @phpstan-param array{username: string|null, password: string|null} $auth
     */
    public function testAddAuthenticationHeaderWithBasicHttpAuthentication(string $url, string $origin, array $auth): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $options = ['http' => ['header' => $headers]];

        $this->expectsAuthentication($origin, $auth);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with(
                'Using HTTP basic authentication with username "' . $auth['username'] . '"',
                true,
                IOInterface::DEBUG
            );

        $expectedHeaders = array_merge(
            $headers,
            ['Authorization: Basic ' . base64_encode($auth['username'] . ':' . $auth['password'])]
        );

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, $url);

        self::assertSame($expectedHeaders, $options['http']['header']);
    }

    public function testAddAuthenticationHeaderWithBasicHttpAuthenticationMasksTokenUsername(): void
    {
        $origin = 'some-api.url.com';
        $auth = [
            'username' => 'ghp_1234567890abcdefghijklmnopqrstuvwxyzAB',
            'password' => 'x-oauth-basic',
        ];

        $options = ['http' => ['header' => []]];

        $this->expectsAuthentication($origin, $auth);

        // the displayed username must be obfuscated so a token in the user slot does not leak to verbose logs
        // (only the first 3 chars are kept, enough to tell which kind of token is in use)
        $this->io->expects($this->once())
            ->method('writeError')
            ->with(
                'Using HTTP basic authentication with username "ghp***"',
                true,
                IOInterface::DEBUG
            );

        $options = $this->authHelper->addAuthenticationOptions($options, $origin, 'https://some-api.url.com');

        // the actual auth header must still contain the real, un-obfuscated credentials
        self::assertSame(
            ['Authorization: Basic ' . base64_encode($auth['username'] . ':' . $auth['password'])],
            $options['http']['header']
        );
    }

    /**
     * Tests that custom HTTP headers are correctly added to the request when using
     * the 'custom-headers' authentication type.
     */
    public function testAddAuthenticationHeaderWithCustomHeaders(): void
    {
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];
        $origin = 'example.org';
        $url = 'https://example.org/packages.json';
        $customHeaders = [
            'API-TOKEN: abc123',
            'X-CUSTOM-HEADER: value',
        ];
        $headersJson = json_encode($customHeaders);
        // Ensure we have a string, not false from json_encode failure
        $auth = [
            'username' => $headersJson !== false ? $headersJson : null,
            'password' => 'custom-headers',
        ];

        $this->expectsAuthentication($origin, $auth);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with('Using custom HTTP headers for authentication', true, IOInterface::DEBUG);

        $expectedHeaders = array_merge($headers, $customHeaders);

        self::assertSame(
            $expectedHeaders,
            $this->authHelper->addAuthenticationHeader($headers, $origin, $url)
        );
    }

    public function testAddAuthenticationOptionsWarnsAndIgnoresNonStringCustomHeaders(): void
    {
        $origin = 'example.org';
        $this->io->expects($this->exactly(2))
            ->method('hasAuthentication')
            ->with($origin)
            ->willReturn(true);
        $this->io->expects($this->exactly(2))
            ->method('getAuthentication')
            ->with($origin)
            ->willReturn(['username' => '{"X-Foo": 1, "X-Bar": ["a"]}', 'password' => 'custom-headers']);

        $this->io->expects($this->once())
            ->method('writeError')
            ->with('<warning>Ignoring custom-headers authentication for example.org as it is not a list of header strings</warning>');

        $options = $this->authHelper->addAuthenticationOptions([], $origin, 'https://example.org/packages.json');
        $this->authHelper->addAuthenticationOptions([], $origin, 'https://example.org/p2/foo/bar.json');

        self::assertSame([], $options['http']['header']);
    }

    /**
     * @dataProvider bitbucketPublicUrlProvider
     */
    public function testIsPublicBitBucketDownloadWithBitbucketPublicUrl(string $url): void
    {
        self::assertTrue($this->authHelper->isPublicBitBucketDownload($url));
    }

    public function testIsPublicBitBucketDownloadWithNonBitbucketPublicUrl(): void
    {
        self::assertFalse(
            $this->authHelper->isPublicBitBucketDownload(
                'https://bitbucket.org/site/oauth2/authorize'
            )
        );
    }

    public function testStoreAuthAutomatically(): void
    {
        $origin = 'github.com';
        $storeAuth = true;
        $auth = [
            'username' => 'my_username',
            'password' => 'my_password',
        ];

        /** @var \Composer\Config\ConfigSourceInterface&\PHPUnit\Framework\MockObject\MockObject $configSource */
        $configSource = $this
            ->getMockBuilder('Composer\Config\ConfigSourceInterface')
            ->disableOriginalConstructor()
            ->getMock();

        $this->config->expects($this->once())
            ->method('getAuthConfigSource')
            ->willReturn($configSource);

        $this->io->expects($this->once())
            ->method('getAuthentication')
            ->with($origin)
            ->willReturn($auth);

        $configSource->expects($this->once())
            ->method('addConfigSetting')
            ->with('http-basic.'.$origin, $auth);

        $this->authHelper->storeAuth($origin, $storeAuth);
    }

    public function testStoreAuthWithPromptYesAnswer(): void
    {
        $origin = 'github.com';
        $storeAuth = 'prompt';
        $auth = [
            'username' => 'my_username',
            'password' => 'my_password',
        ];
        $answer = 'y';
        $configSourceName = 'https://api.gitlab.com/source';

        /** @var \Composer\Config\ConfigSourceInterface&\PHPUnit\Framework\MockObject\MockObject $configSource */
        $configSource = $this
            ->getMockBuilder('Composer\Config\ConfigSourceInterface')
            ->disableOriginalConstructor()
            ->getMock();

        $this->config->expects($this->once())
            ->method('getAuthConfigSource')
            ->willReturn($configSource);

        $configSource->expects($this->once())
            ->method('getName')
            ->willReturn($configSourceName);

        $this->io->expects($this->once())
            ->method('askAndValidate')
            ->with(
                'Do you want to store credentials for '.$origin.' in '.$configSourceName.' ? [Yn] ',
                $this->anything(),
                null,
                'y'
            )
            ->willReturnCallback(static function ($question, $validator, $attempts, $default) use ($answer): string {
                $validator($answer);

                return $answer;
            });

        $this->io->expects($this->once())
            ->method('getAuthentication')
            ->with($origin)
            ->willReturn($auth);

        $configSource->expects($this->once())
            ->method('addConfigSetting')
            ->with('http-basic.'.$origin, $auth);

        $this->authHelper->storeAuth($origin, $storeAuth);
    }

    public function testStoreAuthWithPromptNoAnswer(): void
    {
        $origin = 'github.com';
        $storeAuth = 'prompt';
        $answer = 'n';
        $configSourceName = 'https://api.gitlab.com/source';

        /** @var \Composer\Config\ConfigSourceInterface&\PHPUnit\Framework\MockObject\MockObject $configSource */
        $configSource = $this
            ->getMockBuilder('Composer\Config\ConfigSourceInterface')
            ->disableOriginalConstructor()
            ->getMock();

        $this->config->expects($this->once())
            ->method('getAuthConfigSource')
            ->willReturn($configSource);

        $configSource->expects($this->once())
            ->method('getName')
            ->willReturn($configSourceName);

        $this->io->expects($this->once())
            ->method('askAndValidate')
            ->with(
                'Do you want to store credentials for '.$origin.' in '.$configSourceName.' ? [Yn] ',
                $this->anything(),
                null,
                'y'
            )
            ->willReturnCallback(static function ($question, $validator, $attempts, $default) use ($answer): string {
                $validator($answer);

                return $answer;
            });

        $this->authHelper->storeAuth($origin, $storeAuth);
    }

    public function testStoreAuthWithPromptInvalidAnswer(): void
    {
        self::expectException('RuntimeException');

        $origin = 'github.com';
        $storeAuth = 'prompt';
        $answer = 'invalid';
        $configSourceName = 'https://api.gitlab.com/source';

        /** @var \Composer\Config\ConfigSourceInterface&\PHPUnit\Framework\MockObject\MockObject $configSource */
        $configSource = $this
            ->getMockBuilder('Composer\Config\ConfigSourceInterface')
            ->disableOriginalConstructor()
            ->getMock();

        $this->config->expects($this->once())
            ->method('getAuthConfigSource')
            ->willReturn($configSource);

        $configSource->expects($this->once())
            ->method('getName')
            ->willReturn($configSourceName);

        $this->io->expects($this->once())
            ->method('askAndValidate')
            ->with(
                'Do you want to store credentials for '.$origin.' in '.$configSourceName.' ? [Yn] ',
                $this->anything(),
                null,
                'y'
            )
            ->willReturnCallback(static function ($question, $validator, $attempts, $default) use ($answer): string {
                $validator($answer);

                return $answer;
            });

        $this->authHelper->storeAuth($origin, $storeAuth);
    }

    public function testPromptAuthIfNeededGitLabNoAuthChange(): void
    {
        self::expectException('Composer\Downloader\TransportException');

        $origin = 'gitlab.com';

        $this->io
            ->method('hasAuthentication')
            ->with($origin)
            ->willReturn(true);

        $this->io
            ->method('getAuthentication')
            ->with($origin)
            ->willReturn([
                'username' => 'gitlab-user',
                'password' => 'gitlab-password',
            ]);

        $this->io
            ->expects($this->once())
            ->method('setAuthentication')
            ->with('gitlab.com', 'gitlab-user', 'gitlab-password');

        $this->config
            ->method('get')
            ->willReturnMap([
                ['github-domains', 0, []],
                ['gitlab-domains', 0, ['gitlab.com']],
                ['gitlab-token', 0, ['gitlab.com' => ['username' => 'gitlab-user', 'token' => 'gitlab-password']]],
            ]);

        $this->authHelper->promptAuthIfNeeded('https://gitlab.com/acme/archive.zip', $origin, 404, 'GitLab requires authentication and it was not provided');
    }

    public function testPromptAuthIfNeededGitLabCiJobTokenAbortsImmediately(): void
    {
        self::expectException('Composer\Downloader\TransportException');
        self::expectExceptionMessage("Invalid credentials for 'https://gitlab.com/acme/archive.zip', aborting.");

        $origin = 'gitlab.com';

        $this->io
            ->method('hasAuthentication')
            ->with($origin)
            ->willReturn(true);

        $this->io
            ->method('getAuthentication')
            ->with($origin)
            ->willReturn([
                'username' => 'gitlab-ci-token',
                'password' => 'expired-job-token',
            ]);

        // a job token cannot be renewed, so we must abort before GitLab::authorizeOAuth swaps the slots
        $this->io
            ->expects($this->never())
            ->method('setAuthentication');

        $this->config
            ->method('get')
            ->willReturnMap([
                ['github-domains', 0, []],
                ['gitlab-domains', 0, ['gitlab.com']],
                ['gitlab-token', 0, ['gitlab.com' => ['username' => 'gitlab-ci-token', 'token' => 'expired-job-token']]],
            ]);

        $this->authHelper->promptAuthIfNeeded('https://gitlab.com/acme/archive.zip', $origin, 404, 'GitLab requires authentication and it was not provided');
    }

    public function testPromptAuthIfNeededMultipleBitbucketDownloads(): void
    {
        $origin = 'bitbucket.org';

        $expectedResult = [
            'retry' => true,
            'storeAuth' => false,
        ];

        $authConfig = [
            'bitbucket.org' => [
                'access-token' => 'bitbucket_access_token',
                'access-token-expiration' => time() + 1800,
            ],
        ];

        $this->config
            ->method('get')
            ->willReturnMap([
                ['github-domains', 0, []],
                ['gitlab-domains', 0, []],
                ['bitbucket-oauth', 0, $authConfig],
                ['github-domains', 0, []],
                ['gitlab-domains', 0, []],
            ]);

        $this->io
            ->expects($this->exactly(2))
            ->method('hasAuthentication')
            ->with($origin)
            ->willReturn(true);

        $getAuthenticationReturnValues = [
            ['username' => 'bitbucket_client_id', 'password' => 'bitbucket_client_secret'],
            ['username' => 'x-token-auth', 'password' => 'bitbucket_access_token'],
        ];

        $this->io
            ->expects($this->exactly(2))
            ->method('getAuthentication')
            ->willReturnCallback(
                static function ($repositoryName) use (&$getAuthenticationReturnValues) {
                    return array_shift($getAuthenticationReturnValues);
                }
            );

        $this->io
            ->expects($this->once())
            ->method('setAuthentication')
            ->with($origin, 'x-token-auth', 'bitbucket_access_token');

        $result1 = $this->authHelper->promptAuthIfNeeded('https://bitbucket.org/workspace/repo1/get/hash1.zip', $origin, 401, 'HTTP/2 401 ');
        $result2 = $this->authHelper->promptAuthIfNeeded('https://bitbucket.org/workspace/repo2/get/hash2.zip', $origin, 401, 'HTTP/2 401 ');

        self::assertSame(
            $expectedResult,
            $result1
        );

        self::assertSame(
            $expectedResult,
            $result2
        );
    }

    /**
     * @dataProvider basicHttpAuthenticationProvider
     * @param array<string, string|null>                                  $auth
     * @phpstan-param array{username: string|null, password: string|null} $auth
     */
    public function testAddAuthenticationHeaderIsWorking(string $url, string $origin, array $auth): void
    {
        set_error_handler(
            static function (): bool {
                return true;
            },
            E_USER_DEPRECATED
        );

        $this->expectsAuthentication($origin, $auth);
        $headers = [
            'Accept-Encoding: gzip',
            'Connection: close',
        ];

        $this->expectsAuthentication($origin, $auth);

        try {
            $updatedHeaders = $this->authHelper->addAuthenticationHeader($headers, $origin, $url);
        } finally {
            restore_error_handler();
        }
        $this->assertIsArray($updatedHeaders);

    }

    public function testAddAuthenticationHeaderDeprecation(): void
    {
        set_error_handler(
            static function (int $errno, string $errstr): void {
                throw new \RuntimeException($errstr);
            },
            E_USER_DEPRECATED
        );

        $headers = [];
        $origin = 'example.org';
        $url = 'file://' . __FILE__;

        $expectedException = new \RuntimeException('AuthHelper::addAuthenticationHeader is deprecated since Composer 2.9 use addAuthenticationOptions instead.');
        $this->expectExceptionObject($expectedException);
        try {
            $this->authHelper->addAuthenticationHeader($headers, $origin, $url);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string, string|null> $auth
     *
     * @phpstan-param array{username: string|null, password: string|null} $auth
     */
    private function expectsAuthentication(string $origin, array $auth): void
    {
        $this->io->expects($this->once())
            ->method('hasAuthentication')
            ->with($origin)
            ->willReturn(true);

        $this->io->expects($this->once())
            ->method('getAuthentication')
            ->with($origin)
            ->willReturn($auth);
    }

    /**
     * @dataProvider findAuthOriginProvider
     */
    public function testFindAuthOrigin(string $origin, bool $originResult, string $originToPass, bool $originToPassResult, ?string $expectedResult = null): void
    {
        $this->io->method('hasAuthentication')
            ->willReturnCallback(function ($originInTheCall) use ($origin, $originResult, $originToPass, $originToPassResult): bool {
               if ($origin === $originInTheCall) {
                   return $originResult;
               }
               if ($originToPass === $originInTheCall) {
                   return $originToPassResult;
               }
               return false;
            });
        $authOrigin = AuthHelper::findAuthOrigin($this->io, $originToPass);
        self::assertSame($expectedResult, $authOrigin);
    }

    public function testPromptAuthIfNeededMultipleGithubDownloads(): void
    {
        $origin = 'github.com';

        $this->config->method('get')->willReturnMap([
            ['github-domains', 0, ['github.com']],
            ['gitlab-domains', 0, []],
        ]);

        // a parallel request already obtained and stored the token
        $this->io->method('hasAuthentication')->with($origin)->willReturn(true);
        // therefore no interactive prompt must happen
        $this->io->expects($this->never())->method('ask');
        $this->io->expects($this->never())->method('askAndHideAnswer');
        $this->io->expects($this->never())->method('setAuthentication');

        $result = $this->authHelper->promptAuthIfNeeded(
            'https://api.github.com/repos/symfony/process/zipball/abc',
            $origin,
            403,
            'HTTP/2 403 ',
            [],
            0 // retryCount === 0 → sibling should silently retry
        );

        self::assertSame(['retry' => true, 'storeAuth' => false], $result);
    }

    public function testPromptAuthIfNeededReportsWhyGitHubRefusedTheTokenWhenNotInteractive(): void
    {
        $this->config->method('get')->willReturnMap([
            ['github-domains', 0, ['github.com']],
            ['gitlab-domains', 0, []],
        ]);
        $this->io->method('hasAuthentication')->with('github.com')->willReturn(true);
        $this->io->method('isInteractive')->willReturn(false);

        self::expectException('Composer\Downloader\TransportException');
        self::expectExceptionMessage('Could not authenticate against github.com: Could not fetch https://api.github.com/repos/acme/sdk/zipball/abc: `acme` forbids access via a personal access token (classic).');

        $this->authHelper->promptAuthIfNeeded(
            'https://api.github.com/repos/acme/sdk/zipball/abc',
            'github.com',
            403,
            'HTTP/2 403 ',
            [],
            1,
            '{"message":"`acme` forbids access via a personal access token (classic).","status":"403"}'
        );
    }

    public static function findAuthOriginProvider() : array
    {
        return [
            [
                'github.com',
                true,
                'github.com',
                true,
                'github.com',
            ],
            [
                'github.com',
                true,
                'api.github.com',
                false,
                'github.com'
            ],
            [
                'bitbucket.org',
                true,
                'bitbucket.org',
                false,
                'bitbucket.org'
            ],
            [
                'bitbucket.org',
                true,
                'api.bitbucket.org',
                false,
                'bitbucket.org',
            ],
            [
                'bitbucket.org',
                false,
                'bitbucket.org',
                false,
                null,
            ],
            [
                'gitlab.com',
                true,
                'api.gitlab.com',
                false,
                null,
            ]
        ];
    }

    public function testStripCredentialHeadersOnRedirect(): void
    {
        $options = ['http' => ['header' => ['Authorization: Bearer abc', 'Proxy-Authorization: Basic xyz', 'Cookie: a=b', 'Accept: */*', 'X-Api-Key: secret', 'Private-Token: secret', 'User-Agent: Composer', 'If-Modified-Since: Mon, 09 Nov 2026 00:00:00 GMT']]];

        self::assertSame($options, AuthHelper::stripCredentialHeadersOnRedirect($options, 'https://example.org/a', 'https://EXAMPLE.org:443/b'));
        self::assertSame(['Proxy-Authorization: Basic xyz', 'Accept: */*', 'User-Agent: Composer', 'If-Modified-Since: Mon, 09 Nov 2026 00:00:00 GMT'], AuthHelper::stripCredentialHeadersOnRedirect($options, 'https://example.org/a', 'https://example.net/b')['http']['header']);

        $stringHeaders = ['http' => ['header' => "Accept: */*\nAuthorization: Bearer abc"]];
        self::assertSame(['Accept: */*'], AuthHelper::stripCredentialHeadersOnRedirect($stringHeaders, 'https://example.org/a', 'http://example.org/b')['http']['header']);
    }
}
