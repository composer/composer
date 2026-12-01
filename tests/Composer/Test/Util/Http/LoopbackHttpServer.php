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

use Composer\Util\Http\ProxyManager;
use PHPUnit\Framework\TestCase;

final class LoopbackHttpServer
{
    /** @var resource */
    private $server;
    /** @var ?resource */
    private $client;
    /** @var string */
    private $request = '';

    public function __construct()
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($server === false) {
            TestCase::markTestSkipped('Could not open a local socket: '.$error);
        }
        $this->server = $server;
    }

    public function url(string $path): string
    {
        return 'http://'.stream_socket_get_name($this->server, false).$path;
    }

    public function readRequest(): ?string
    {
        if (null === $this->client) {
            $client = @stream_socket_accept($this->server, 0);
            if ($client === false) {
                return null;
            }

            stream_set_blocking($client, false);
            $this->client = $client;
        }

        $this->request .= stream_get_contents($this->client);

        return false !== strpos($this->request, "\r\n\r\n") ? $this->request : null;
    }

    public function reply(string $response): void
    {
        if (null === $this->client) {
            throw new \LogicException('No request to reply to');
        }
        fwrite($this->client, $response);
        fclose($this->client);
        $this->client = null;
        $this->request = '';
    }

    /** @param callable(): void $test */
    public static function withEnvironment(callable $test): void
    {
        if (!extension_loaded('curl')) {
            TestCase::markTestSkipped('curl extension is required');
        }

        $overrides = [
            'COMPOSER_DISABLE_NETWORK' => '0', 'COMPOSER_HTTP_STALL_TIMEOUT' => '0', 'COMPOSER_MAX_PARALLEL_HTTP' => '2',
            'http_proxy' => '', 'HTTP_PROXY' => '', 'https_proxy' => '', 'HTTPS_PROXY' => '',
            'cgi_http_proxy' => '', 'CGI_HTTP_PROXY' => '', 'no_proxy' => '127.0.0.1,localhost', 'NO_PROXY' => '127.0.0.1,localhost',
        ];
        $saved = array_intersect_key($_SERVER, $overrides);
        $_SERVER = $overrides + $_SERVER;
        ProxyManager::reset();
        try {
            $test();
        } finally {
            $_SERVER = $saved + array_diff_key($_SERVER, $overrides);
            ProxyManager::reset();
        }
    }
}
