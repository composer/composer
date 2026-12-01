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

/**
 * State container for tests/Composer/Test/Fixtures/Util/Http/curl_multi_stub.php.
 */
final class CurlMultiStubState
{
    /** @var bool */
    public static $enabled = false;
    /** @var list<mixed> */
    public static $addedHandles = [];
    /** @var list<array{msg: int, result: int, handle: mixed}> */
    public static $queuedCompletions = [];
    /** @var int|null */
    public static $autoResult = null;
    /** @var int|null */
    public static $addHandleResult = null;

    public static function reset(): void
    {
        self::$enabled = false;
        self::$addedHandles = [];
        self::$queuedCompletions = [];
        self::$autoResult = null;
        self::$addHandleResult = null;
    }

    /**
     * @param mixed $handle
     */
    public static function queueCompletion($handle, int $result): void
    {
        self::$queuedCompletions[] = [
            'msg' => CURLMSG_DONE,
            'result' => $result,
            'handle' => $handle,
        ];
    }
}
