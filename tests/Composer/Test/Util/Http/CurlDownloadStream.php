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

final class CurlDownloadStream
{
    /** @var resource|null */
    public $context;
    /** @var list<string> */
    public static $events = [];
    /** @var int|null */
    public static $streamsAtUnlink;
    /** @var string */
    private static $failure;
    /** @var resource */
    private $backing;
    /** @var string */
    private $path;

    public static function register(string $failure = ''): string
    {
        self::$events = [];
        self::$streamsAtUnlink = null;
        self::$failure = $failure;
        $scheme = 'composer-curl-'.bin2hex(random_bytes(4));
        stream_wrapper_register($scheme, self::class);

        return $scheme;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$events[] = 'open:'.$path;
        if (self::$failure === 'throw on open') {
            throw new \RuntimeException('fopen threw');
        }
        if (self::$failure === 'fail to open') {
            trigger_error('Permission denied', E_USER_WARNING);

            return false;
        }

        $stream = tmpfile();
        if (false === $stream) {
            return false;
        }
        $this->backing = $stream;
        $this->path = $path;

        return true;
    }

    /**
     * Windows ext/curl casts the CURLOPT_FILE stream to a file descriptor.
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
        }
        self::$events[] = 'close:'.$this->path;
        if (self::$failure === 'throw on close') {
            throw new \RuntimeException('body close failed');
        }
    }

    public function unlink(string $path): bool
    {
        self::$events[] = 'unlink:'.$path;
        self::$streamsAtUnlink = count(get_resources('stream'));
        if (self::$failure === 'throw on unlink') {
            throw new \Error('unlink fatal');
        }

        return true;
    }
}
