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

/**
 * @return float|string
 */
function microtime(bool $asFloat = false)
{
    if ($asFloat && isset($GLOBALS['__composer_curl_probe']['now'])) {
        return (float) $GLOBALS['__composer_curl_probe']['now'];
    }

    return \microtime($asFloat);
}

function usleep(int $microseconds): void
{
    $GLOBALS['__composer_curl_probe']['usleepCalls'][] = $microseconds;
    if (!empty($GLOBALS['__composer_curl_probe']['passthroughUsleep'])) {
        \usleep($microseconds);
    }
}

/**
 * @param mixed $mh
 * @param mixed $stillRunning
 */
function curl_multi_exec($mh, &$stillRunning): int
{
    if (isset($GLOBALS['__composer_curl_probe']['execHandler']) && is_callable($GLOBALS['__composer_curl_probe']['execHandler'])) {
        return (int) ($GLOBALS['__composer_curl_probe']['execHandler'])($mh, $stillRunning);
    }

    return \curl_multi_exec($mh, $stillRunning);
}

/**
 * @param mixed $mh
 */
function curl_multi_select($mh, float $timeout = 1.0): int
{
    $GLOBALS['__composer_curl_probe']['selectTimeouts'][] = $timeout;
    if (isset($GLOBALS['__composer_curl_probe']['selectHandler']) && is_callable($GLOBALS['__composer_curl_probe']['selectHandler'])) {
        return (int) ($GLOBALS['__composer_curl_probe']['selectHandler'])($mh, $timeout);
    }

    return \curl_multi_select($mh, $timeout);
}
