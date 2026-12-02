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

namespace Composer\Util\Http;

use Composer\Test\Util\Http\CurlMultiStubState;

/**
 * @param mixed $mh
 * @param mixed $ch
 */
function curl_multi_add_handle($mh, $ch): int
{
    if (null !== CurlMultiStubState::$addHandleResult) {
        return CurlMultiStubState::$addHandleResult;
    }
    CurlMultiStubState::$addedHandles[] = $ch;
    if (null !== CurlMultiStubState::$autoResult) {
        CurlMultiStubState::queueCompletion($ch, CurlMultiStubState::$autoResult);
    }

    return \curl_multi_add_handle($mh, $ch);
}

/**
 * @param mixed $mh
 * @param int|bool $stillRunning
 */
function curl_multi_exec($mh, &$stillRunning): int
{
    $stillRunning = 0;

    return CURLM_OK;
}

/**
 * @param mixed $mh
 */
function curl_multi_select($mh, float $timeout = 1.0): int
{
    return 0;
}

/**
 * @param mixed $mh
 * @param int|null $msgsInQueue
 * @return array{msg: int, result: int, handle: mixed}|false
 */
function curl_multi_info_read($mh, &$msgsInQueue = null)
{
    $completion = array_shift(CurlMultiStubState::$queuedCompletions);
    $msgsInQueue = count(CurlMultiStubState::$queuedCompletions);

    return $completion ?? false;
}
