<?php declare(strict_types=1);

namespace Composer\Test\Fixtures\Repository {
    function decode($json, $assoc, $depth, $options)
    {
        if (is_string($json) && isset($GLOBALS['composerDecodeProbe']->seeded[$json])) {
            ++$GLOBALS['composerDecodeProbe']->cacheCalls;
        }

        return \json_decode($json, $assoc, $depth, $options);
    }
}

namespace Composer\Repository {
    function json_decode($json, $assoc = false, $depth = 512, $options = 0)
    {
        ++$GLOBALS['composerDecodeProbe']->repositoryCalls;

        return \Composer\Test\Fixtures\Repository\decode($json, $assoc, $depth, $options);
    }
}

namespace Composer\Json {
    function json_decode($json, $assoc = false, $depth = 512, $options = 0)
    {
        ++$GLOBALS['composerDecodeProbe']->jsonCalls;

        return \Composer\Test\Fixtures\Repository\decode($json, $assoc, $depth, $options);
    }
}

namespace {
    return $GLOBALS['composerDecodeProbe'] = (object) [
        'seeded' => [],
        'repositoryCalls' => 0,
        'jsonCalls' => 0,
        'cacheCalls' => 0,
        'decodeFromRepository' => static function (string $payload): void {
            \Composer\Repository\json_decode($payload, true);
        },
    ];
}
