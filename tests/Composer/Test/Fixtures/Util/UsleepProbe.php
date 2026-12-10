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

function usleep(int $microseconds): void
{
    if (isset($GLOBALS['__composer_util_usleep_probe']['enabled']) && true === $GLOBALS['__composer_util_usleep_probe']['enabled']) {
        $GLOBALS['__composer_util_usleep_probe']['calls'][] = $microseconds;
    }

    \usleep($microseconds);
}
