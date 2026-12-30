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

use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Downloader\TransportException;
use Composer\Pcre\Preg;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class AuthHelper
{
    private const GITLAB_COMPOSER_REGISTRY_URL_REGEX = '{/api/v4/(?:group/[^/]+/-|projects/[^/]+)/packages/composer(?:/|$)}i';

    /** @var IOInterface */
    protected $io;
    /** @var Config */
    protected $config;
    /** @var array<string, string> Map of origins to message displayed */
    private $displayedOriginAuthentications = [];
    /** @var array<string, true> Map of origins already warned about invalid custom headers */
    private $warnedInvalidCustomHeaders = [];
    /** @var array<string, true> Map of origins whose client certificate was already reported */
    private $reportedClientCertificates = [];
    /** @var array<string, bool> Map of URLs and whether they already retried with authentication from Bitbucket */
    private $bitbucketRetry = [];

    public function __construct(IOInterface $io, Config $config)
    {
        $this->io = $io;
        $this->config = $config;
    }

    /**
     * @param 'prompt'|bool $storeAuth
     */
    public function storeAuth(string $origin, $storeAuth): void
    {
        $store = false;
        $configSource = $this->config->getAuthConfigSource();
        if ($storeAuth === true) {
            $store = $configSource;
        } elseif ($storeAuth === 'prompt') {
            $answer = $this->io->askAndValidate(
                'Do you want to store credentials for '.$origin.' in '.$configSource->getName().' ? [Yn] ',
                static function ($value): string {
                    $input = strtolower(substr(trim($value), 0, 1));
                    if (in_array($input, ['y','n'])) {
                        return $input;
                    }
                    throw new \RuntimeException('Please answer (y)es or (n)o');
                },
                null,
                'y'
            );

            if ($answer === 'y') {
                $store = $configSource;
            }
        }
        if ($store) {
            $store->addConfigSetting(
                'http-basic.'.$origin,
                $this->io->getAuthentication($origin)
            );
        }
    }

    /**
     * @param  int         $statusCode HTTP status code that triggered this call
     * @param  string|null $reason     a message/description explaining why this was called
     * @param  string[]    $headers
     * @param  int         $retryCount the amount of authentication retries already done on this URL, network retries do not count
     * @return array       containing retry (bool) and storeAuth (string|bool) keys, if retry is true the request should be
     *                                retried, if storeAuth is true then on a successful retry the authentication should be persisted to auth.json
     * @phpstan-return array{retry: bool, storeAuth: 'prompt'|bool}
     */
    public function promptAuthIfNeeded(string $url, string $origin, int $statusCode, ?string $reason = null, array $headers = [], int $retryCount = 0, ?string $responseBody = null): array
    {
        $storeAuth = false;

        if (in_array($origin, $this->config->get('github-domains'), true)) {
            // if two or more requests are started together for the same GitHub origin, the first one
            // will prompt for and store a token; the others should retry with that token before
            // prompting again, so the user is not asked for the same token multiple times
            // see https://github.com/composer/composer/issues/12905
            if ($this->io->hasAuthentication($origin) && $retryCount === 0) {
                return ['retry' => true, 'storeAuth' => false];
            }
            $gitHubUtil = new GitHub($this->io, $this->config, null);
            $message = "\n";

            $rateLimited = $gitHubUtil->isRateLimited($headers);
            $requiresSso = $gitHubUtil->requiresSso($headers);

            if ($requiresSso) {
                $ssoUrl = $gitHubUtil->getSsoUrl($headers);
                $message = 'GitHub API token requires SSO authorization. Authorize this token at ' . Url::sanitize($ssoUrl ?? '') . "\n";
                $this->io->writeError($message);
                if (!$this->io->isInteractive()) {
                    throw new TransportException('Could not authenticate against ' . $origin, 403);
                }
                $this->io->ask('After authorizing your token, confirm that you would like to retry the request');

                return ['retry' => true, 'storeAuth' => $storeAuth];
            }

            if ($rateLimited) {
                $rateLimit = $gitHubUtil->getRateLimit($headers);
                if ($this->io->hasAuthentication($origin)) {
                    $message = 'Review your configured GitHub OAuth token or enter a new one to go over the API rate limit.';
                } else {
                    $message = 'Create a GitHub OAuth token to go over the API rate limit.';
                }

                $message = sprintf(
                    'GitHub API limit (%d calls/hr) is exhausted, could not fetch '.Url::sanitize($url).'. '.$message.' You can also wait until %s for the rate limit to reset.',
                    $rateLimit['limit'],
                    $rateLimit['reset']
                )."\n";
            } else {
                // Try to extract a more specific error message from GitHub's API response
                $gitHubApiMessage = null;
                if ($responseBody !== null) {
                    $decoded = json_decode($responseBody, true);
                    if (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
                        $gitHubApiMessage = $decoded['message'];
                    }
                }

                if ($gitHubApiMessage !== null) {
                    $message .= 'Could not fetch '.Url::sanitize($url).': '.$gitHubApiMessage;
                } else {
                    $message .= 'Could not fetch '.Url::sanitize($url).', please ';
                    if ($this->io->hasAuthentication($origin)) {
                        $message .= 'review your configured GitHub OAuth token or enter a new one to access private repos';
                    } else {
                        $message .= 'create a GitHub OAuth token to access private repos';
                    }
                }
            }

            if (!$gitHubUtil->authorizeOAuth($origin)) {
                // the message is displayed only when prompting for a token
                if (!$this->io->isInteractive()) {
                    throw new TransportException('Could not authenticate against '.$origin.': '.trim($message), 401);
                }

                if (!$gitHubUtil->authorizeOAuthInteractively($origin, $message)) {
                    throw new TransportException('Could not authenticate against '.$origin, 401);
                }
            }
        } elseif (in_array($origin, $this->config->get('gitlab-domains'), true)) {
            $message = "\n".'Could not fetch '.Url::sanitize($url).', enter your ' . $origin . ' credentials ' .($statusCode === 401 ? 'to access private repos' : 'to go over the API rate limit');
            $gitLabUtil = new GitLab($this->io, $this->config, null);

            $auth = null;
            if ($this->io->hasAuthentication($origin)) {
                $auth = $this->io->getAuthentication($origin);
                if (in_array($auth['password'], ['gitlab-ci-token', 'private-token', 'oauth2'], true)
                    || $auth['username'] === 'gitlab-ci-token'
                ) {
                    throw new TransportException("Invalid credentials for '" . Url::sanitize($url) . "', aborting.", $statusCode);
                }
            }

            if (!$gitLabUtil->authorizeOAuth($origin)
                && (!$this->io->isInteractive() || !$gitLabUtil->authorizeOAuthInteractively(parse_url($url, PHP_URL_SCHEME), $origin, $message))
            ) {
                throw new TransportException('Could not authenticate against '.$origin, 401);
            }

            if ($auth !== null && $this->io->hasAuthentication($origin)) {
                if ($auth === $this->io->getAuthentication($origin)) {
                    throw new TransportException("Invalid credentials for '" . Url::sanitize($url) . "', aborting.", $statusCode);
                }
            }
        } elseif ($origin === 'bitbucket.org' || $origin === 'api.bitbucket.org') {
            $askForOAuthToken = true;
            $origin = 'bitbucket.org';
            if ($this->io->hasAuthentication($origin)) {
                $auth = $this->io->getAuthentication($origin);
                if ($auth['username'] !== 'x-token-auth') {
                    $bitbucketUtil = new Bitbucket($this->io, $this->config);
                    $accessToken = $bitbucketUtil->requestToken($origin, $auth['username'], $auth['password']);
                    if (!empty($accessToken)) {
                        $this->io->setAuthentication($origin, 'x-token-auth', $accessToken);
                        $askForOAuthToken = false;
                    }
                } elseif (!isset($this->bitbucketRetry[$url])) {
                    // when multiple requests fire at the same time, they will all fail and the first one resets the token to be correct above but then the others
                    // reach the code path and without this fallback they would end up throwing below
                    // see https://github.com/composer/composer/pull/11464 for more details
                    $askForOAuthToken = false;
                    $this->bitbucketRetry[$url] = true;
                } else {
                    throw new TransportException('Could not authenticate against ' . $origin, 401);
                }
            }

            if ($askForOAuthToken) {
                $message = "\n".'Could not fetch ' . Url::sanitize($url) . ', please create a bitbucket OAuth token to ' . (($statusCode === 401 || $statusCode === 403) ? 'access private repos' : 'go over the API rate limit');
                $bitBucketUtil = new Bitbucket($this->io, $this->config);
                if (!$bitBucketUtil->authorizeOAuth($origin)
                    && (!$this->io->isInteractive() || !$bitBucketUtil->authorizeOAuthInteractively($origin, $message))
                ) {
                    throw new TransportException('Could not authenticate against ' . $origin, 401);
                }
            }
        } else {
            // 404s are only handled for github
            if ($statusCode === 404) {
                return ['retry' => false, 'storeAuth' => false];
            }

            // fail if the console is not interactive
            if (!$this->io->isInteractive()) {
                if ($statusCode === 401) {
                    $message = "The '" . Url::sanitize($url) . "' URL required authentication (HTTP 401).\nYou must be using the interactive console to authenticate";
                } elseif ($statusCode === 403) {
                    $message = "The '" . Url::sanitize($url) . "' URL could not be accessed (HTTP 403): " . $reason;
                } else {
                    $message = "Unknown error code '" . $statusCode . "', reason: " . $reason;
                }

                throw new TransportException($message, $statusCode);
            }

            // fail if we already have auth
            if ($this->io->hasAuthentication($origin)) {
                // if two or more requests are started together for the same host, and the first
                // received authentication already, we let the others retry before failing them
                if ($retryCount === 0) {
                    return ['retry' => true, 'storeAuth' => false];
                }

                throw new TransportException("Invalid credentials (HTTP $statusCode) for '" . Url::sanitize($url) . "', aborting.", $statusCode);
            }

            $this->io->writeError('    Authentication required (<info>'.$origin.'</info>):');
            $username = $this->io->ask('      Username: ');
            $password = $this->io->askAndHideAnswer('      Password: ');
            $this->io->setAuthentication($origin, $username, $password);
            $storeAuth = $this->config->get('store-auths');
        }

        return ['retry' => true, 'storeAuth' => $storeAuth];
    }

    /**
     * @deprecated use addAuthenticationOptions instead
     *
     * @param string[] $headers
     *
     * @return string[] updated headers array
     */
    public function addAuthenticationHeader(array $headers, string $origin, string $url): array
    {
        trigger_error('AuthHelper::addAuthenticationHeader is deprecated since Composer 2.9 use addAuthenticationOptions instead.', E_USER_DEPRECATED);

        $options = ['http' => ['header' => &$headers]];
        $options = $this->addAuthenticationOptions($options, $origin, $url);

        return $options['http']['header'];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed> updated options
     */
    public function addAuthenticationOptions(array $options, string $origin, string $url): array
    {
        if (!isset($options['http'])) {
            $options['http'] = [];
        }
        if (!isset($options['http']['header'])) {
            $options['http']['header'] = [];
        }
        $sslOptions = $this->getClientCertificateOptions($origin);
        if ($sslOptions !== []) {
            $options['ssl'] = array_merge($options['ssl'] ?? [], $sslOptions);
        }

        $authOrigin = self::findAuthOrigin($this->io, $origin);
        if ($authOrigin === null) {
            return $options;
        }

        $auth = $this->io->getAuthentication($authOrigin);
        $message = $this->applyAuthentication($options, $authOrigin, $url, $auth);
        $this->displayAuthenticationMessage($authOrigin, $message);

        return $options;
    }

    /**
     * Drops headers from request options when a redirect leaves the origin (scheme, host and port) of the
     * previous request, keeping only a known safe set. Custom headers may carry credentials (e.g. API keys), so
     * they are not sent to another origin. Auth configured per origin is re-added for the new URL by addAuthenticationOptions.
     *
     * @internal
     * @param array<string, mixed> $options
     * @return array<string, mixed> updated options
     */
    public static function stripCredentialHeadersOnRedirect(array $options, string $fromUrl, string $toUrl): array
    {
        if (!isset($options['http']['header']) || self::getRedirectOrigin($fromUrl) === self::getRedirectOrigin($toUrl)) {
            return $options;
        }

        $headers = $options['http']['header'];
        if (is_string($headers)) {
            $headers = Preg::split('{\r?\n}', $headers);
        }

        $options['http']['header'] = array_values(array_filter((array) $headers, static function ($header): bool {
            // Proxy-Authorization is kept as the proxy does not change with the redirect target
            return !is_string($header) || Preg::isMatch('{^\s*(?:accept|accept-encoding|accept-language|connection|content-type|if-modified-since|if-none-match|proxy-authorization|user-agent)\s*:}i', $header);
        }));

        return $options;
    }

    private static function getRedirectOrigin(string $url): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : null));

        return $scheme.'://'.strtolower((string) parse_url($url, PHP_URL_HOST)).':'.$port;
    }

    /**
     * @param array{http: array{header: string[]}}&array<string, mixed> $options
     * @param array{username: string|null, password: string|null} $auth
     * @return string|null message describing the authentication in use, if any was added
     */
    private function applyAuthentication(array &$options, string $origin, string $url, array $auth): ?string
    {
        $headers = &$options['http']['header'];

        if ($auth['password'] === 'bearer') {
            $headers[] = 'Authorization: Bearer '.$auth['username'];
            return 'Using Bearer token authentication';
        }

        if ($auth['password'] === 'custom-headers') {
            // Handle custom HTTP headers from auth.json
            return $this->addCustomHeaders($headers, $origin, $auth['username']);
        }

        if ('github.com' === $origin && 'x-oauth-basic' === $auth['password']) {
            // only add the access_token if it is actually a github API URL
            if (!Preg::isMatch('{^https?://api\.github\.com/}', $url)) {
                return null;
            }
            $headers[] = 'Authorization: token '.$auth['username'];
            return 'Using GitHub token authentication';
        }

        if (self::hasGitLabTokenMarker($auth) && in_array($origin, $this->config->get('gitlab-domains'), true)) {
            return $this->addGitLabAuthentication($headers, $url, $auth);
        }

        if (
            'bitbucket.org' === $origin
            && $url !== Bitbucket::OAUTH2_ACCESS_TOKEN_URL
            && 'x-token-auth' === $auth['username']
        ) {
            if ($this->isPublicBitBucketDownload($url)) {
                return null;
            }
            $headers[] = 'Authorization: Bearer ' . $auth['password'];
            return 'Using Bitbucket OAuth token authentication';
        }

        $headers[] = 'Authorization: Basic '.base64_encode($auth['username'].':'.$auth['password']);

        return 'Using HTTP basic authentication with username "'.Url::sanitizeUsername((string) $auth['username']).'"';
    }

    /**
     * Client certificates are read from config rather than the IO credentials so they can be combined with a token
     *
     * @return array<string, string> ssl context options, empty if no usable certificate is configured for the origin
     */
    private function getClientCertificateOptions(string $origin): array
    {
        $certificates = $this->config->get('client-certificate');
        if (!is_array($certificates)) {
            return [];
        }
        // same api.* fallback as findAuthOrigin()
        if (!isset($certificates[$origin]) && in_array($origin, ['api.bitbucket.org', 'api.github.com'], true)) {
            $origin = str_replace('api.', '', $origin);
        }
        if (!isset($certificates[$origin]) || !is_array($certificates[$origin])) {
            return [];
        }

        $cred = $certificates[$origin];
        $sslOptions = array_filter(
            [
                'local_cert' => $cred['local_cert'] ?? null,
                'local_pk' => $cred['local_pk'] ?? null,
                'passphrase' => $cred['passphrase'] ?? null,
            ],
            static function (?string $value): bool {
                return $value !== null;
            }
        );

        if (!isset($sslOptions['local_cert'])) {
            if (!isset($this->reportedClientCertificates[$origin])) {
                $this->io->writeError('<warning>Warning: Client certificate configuration is missing key `local_cert` for '.$origin.'.</warning>');
                $this->reportedClientCertificates[$origin] = true;
            }

            return [];
        }

        if (!isset($this->reportedClientCertificates[$origin])) {
            $this->io->writeError('Using SSL client certificate', true, IOInterface::DEBUG);
            $this->reportedClientCertificates[$origin] = true;
        }

        return $sslOptions;
    }

    /**
     * @param string[] $headers
     * @param-out string[] $headers
     */
    private function addCustomHeaders(array &$headers, string $origin, ?string $encodedHeaders): ?string
    {
        $customHeaders = is_string($encodedHeaders) ? json_decode($encodedHeaders, true) : null;
        if (!is_array($customHeaders) || array_filter($customHeaders, 'is_string') !== $customHeaders) {
            if (!isset($this->warnedInvalidCustomHeaders[$origin])) {
                $this->io->writeError('<warning>Ignoring custom-headers authentication for '.$origin.' as it is not a list of header strings</warning>');
                $this->warnedInvalidCustomHeaders[$origin] = true;
            }

            return null;
        }

        foreach ($customHeaders as $header) {
            $headers[] = $header;
        }

        return 'Using custom HTTP headers for authentication';
    }

    /**
     * @param array{username: string|null, password: string|null} $auth
     */
    private static function hasGitLabTokenMarker(array $auth): bool
    {
        return $auth['username'] === 'gitlab-ci-token'
            || in_array($auth['password'], ['gitlab-ci-token', 'oauth2', 'private-token'], true);
    }

    /**
     * @param string[] $headers
     * @param-out string[] $headers
     * @param array{username: string|null, password: string|null} $auth
     */
    private function addGitLabAuthentication(array &$headers, string $url, array $auth): string
    {
        // the marker ends up in either slot depending on whether GitLab::authorizeOAuth normalized the credentials
        if ($auth['username'] === 'gitlab-ci-token' || $auth['password'] === 'gitlab-ci-token') {
            $jobToken = $auth['password'] === 'gitlab-ci-token' ? $auth['username'] : $auth['password'];
            if (Preg::isMatch(self::GITLAB_COMPOSER_REGISTRY_URL_REGEX, (string) parse_url($url, PHP_URL_PATH))) {
                $headers[] = 'Authorization: Basic '.base64_encode('gitlab-ci-token:'.$jobToken);
                return 'Using HTTP basic authentication with username "gitlab-ci-token"';
            }
            $headers[] = 'JOB-TOKEN: '.$jobToken;
            return 'Using GitLab CI job token authentication';
        }
        if ($auth['password'] === 'oauth2') {
            $headers[] = 'Authorization: Bearer '.$auth['username'];
            return 'Using GitLab OAuth token authentication';
        }
        if ($auth['password'] === 'private-token') {
            $headers[] = 'PRIVATE-TOKEN: '.$auth['username'];
            return 'Using GitLab private token authentication';
        }

        throw new \LogicException('Unhandled GitLab token marker, hasGitLabTokenMarker() and addGitLabAuthentication() are out of sync');
    }

    private function displayAuthenticationMessage(string $origin, ?string $message): void
    {
        if ($message && (!isset($this->displayedOriginAuthentications[$origin]) || $this->displayedOriginAuthentications[$origin] !== $message)) {
            $this->io->writeError($message, true, IOInterface::DEBUG);
            $this->displayedOriginAuthentications[$origin] = $message;
        }
    }

    public static function findAuthOrigin(IOInterface $io, string $origin ): ?string
    {
        if ($io->hasAuthentication($origin)) {
            return $origin;
        }
        if (in_array($origin, ['api.bitbucket.org', 'api.github.com'], true)) {
            $canonical = str_replace('api.', '', $origin);
            if ($io->hasAuthentication($canonical)) {
                return $canonical;
            }
        }
        return null;
    }

    /**
     * @link https://github.com/composer/composer/issues/5584
     *
     * @param string $urlToBitBucketFile URL to a file at bitbucket.org.
     *
     * @return bool Whether the given URL is a public BitBucket download which requires no authentication.
     */
    public function isPublicBitBucketDownload(string $urlToBitBucketFile): bool
    {
        $domain = parse_url($urlToBitBucketFile, PHP_URL_HOST);
        if (strpos($domain, 'bitbucket.org') === false) {
            // Bitbucket downloads are hosted on amazonaws.
            // We do not need to authenticate there at all
            return true;
        }

        $path = parse_url($urlToBitBucketFile, PHP_URL_PATH);

        // Path for a public download follows this pattern /{user}/{repo}/downloads/{whatever}
        // {@link https://blog.bitbucket.org/2009/04/12/new-feature-downloads/}
        $pathParts = explode('/', $path);

        return count($pathParts) >= 4 && $pathParts[3] === 'downloads';
    }
}
