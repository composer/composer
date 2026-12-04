<?php declare(strict_types=1);

use Composer\DependencyResolver\DefaultPolicy;
use Composer\DependencyResolver\Pool;
use Composer\Package\Package;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require dirname(__DIR__, 5).'/vendor/autoload.php';

function checkSelection(DefaultPolicy $policy, Pool $pool, array $literals, array $expected): void
{
    $actual = $policy->selectPreferredPackages($pool, $literals);
    if ($actual !== $expected) {
        throw new RuntimeException('Expected '.json_encode($expected).' for '.json_encode($literals).', got '.json_encode($actual));
    }
}

function versionedPackages(): array
{
    return [new Package('a/pkg', '1.0.0.0', '1.0.0'), new Package('a/pkg', '2.0.0.0', '2.0.0')];
}

[, $setting, $disabled] = $argv;
if (ini_get($setting) !== $disabled) {
    throw new RuntimeException('Expected '.$setting.'='.$disabled);
}

if ($disabled === 'method_exists') {
    $policy = new DefaultPolicy();
    $firstPool = new Pool(versionedPackages());
    $secondPool = new Pool(array_reverse(versionedPackages()));
    checkSelection($policy, $firstPool, [1, 2], [2]);
    checkSelection($policy, $secondPool, [1, 2], [1]);
} else {
    $policy = new class extends DefaultPolicy {
        public $groupCalls = 0;

        protected function groupLiteralsByName(Pool $pool, array $literals): array
        {
            ++$this->groupCalls;

            return parent::groupLiteralsByName($pool, $literals);
        }
    };
    $destroyed = false;
    if ($setting === 'disable_classes') {
        $pool = new class(versionedPackages()) extends Pool {
            public $destroyed = false;

            public function __destruct()
            {
                $this->destroyed = true;
            }
        };
        $pool->destroyed = &$destroyed;
    } else {
        $pool = new Pool(versionedPackages());
    }

    checkSelection($policy, $pool, [1, 2], [2]);
    checkSelection($policy, $pool, [2, 1], [2]);
    if ($setting === 'disable_classes' || PHP_VERSION_ID >= 70400) {
        $expectedCalls = PHP_VERSION_ID >= 70400 && !in_array('WeakReference', explode(',', $disabled), true) ? 1 : 2;
        if ($policy->groupCalls !== $expectedCalls) {
            throw new RuntimeException('Expected '.$expectedCalls.' grouping calls, got '.$policy->groupCalls);
        }
    }

    if ($setting === 'disable_classes') {
        unset($pool);
        if (!$destroyed) {
            throw new RuntimeException('The outgoing pool was retained');
        }
        $pool = new Pool(array_reverse(versionedPackages()));
        checkSelection($policy, $pool, [1, 2], [1]);

        $plain = new DefaultPolicy(false, true);
        checkSelection($plain, $pool, [1, 2], [2]);
        $restored = unserialize(serialize($plain), ['allowed_classes' => [DefaultPolicy::class]]);
        if (!$restored instanceof DefaultPolicy) {
            throw new RuntimeException('Could not restore the serialized policy');
        }
        checkSelection($restored, $pool, [1, 2], [2]);
    }
}

echo "OK\n";
