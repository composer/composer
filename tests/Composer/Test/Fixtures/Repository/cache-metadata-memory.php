<?php declare(strict_types=1);

use Composer\Cache;
use Composer\Config;
use Composer\IO\BufferIO;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\BasePackage;
use Composer\Repository\ComposerRepository;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

$measure = static function (string $mode, string $cacheDir, array $statuses): array {
    $root = 'https://example.org/packages.json';
    $config = new Config(false);
    $config->merge(['config' => ['home' => dirname($cacheDir)]]);
    $io = new BufferIO();

    $http = new class($io, $config) extends HttpDownloader {
        public $statuses = [];
        public $options = [];
        public $pending = [];
        public $dispatchPeak = 0;
        public $dispatchMemory = 0;
        public $sampled = 0;
        public $rootFetches = 0;

        public function get($url, $options = []): Response
        {
            if ($url !== 'https://example.org/packages.json' || ++$this->rootFetches !== 1) {
                throw new RuntimeException('Unexpected root fetch: '.$url);
            }

            return new Response(['url' => $url], 200, [], JsonFile::encode(['metadata-url' => 'https://example.org/p2/%package%.json']));
        }

        public function add(string $url, array $options = []): PromiseInterface
        {
            if (!preg_match('{^https://example\.org/p2/([^/]+/[^/]+)\.json$}D', $url, $match)
                || !isset($this->statuses[$match[1]]) || isset($this->options[$match[1]])
            ) {
                throw new RuntimeException('Unexpected metadata fetch: '.$url);
            }
            $this->options[$match[1]] = $options;
            $deferred = new Deferred();
            $this->pending[$match[1]] = $deferred;

            return $deferred->promise();
        }

        public function countActiveJobs(?int $index = null): int
        {
            if (count($this->pending) !== count($this->statuses)) {
                return 0;
            }

            gc_collect_cycles();
            $this->sampled = count($this->pending);
            $this->dispatchMemory = memory_get_usage(false);
            $this->dispatchPeak = memory_get_peak_usage(false);
            foreach ($this->pending as $name => $deferred) {
                $url = 'https://example.org/p2/'.$name.'.json';
                $status = $this->statuses[$name];
                $body = $status === 200 ? JsonFile::encode(['packages' => [$name => [['name' => $name, 'version' => '2.0.0']]]]) : '';
                $headers = $status === 200 ? ['Last-Modified: Wed, 02 Jan 2030 00:00:00 GMT'] : [];
                $deferred->resolve(new Response(['url' => $url], $status, $headers, $body));
            }
            $this->pending = [];

            return 0;
        }
    };
    $http->statuses = $statuses;
    $repo = new ComposerRepository(['url' => $root], $io, $config, $http);
    $cache = new Cache(new NullIO(), $cacheDir, 'a-z0-9.$~_');
    $property = new ReflectionProperty($repo, 'cache');
    if (PHP_VERSION_ID < 80100) {
        $property->setAccessible(true);
    }
    $property->setValue($repo, $cache);
    $stability = ['stable' => BasePackage::STABILITY_STABLE];
    $repo->loadPackages([], $stability, []);

    gc_collect_cycles();
    $before = memory_get_usage(false);
    $allocation = str_repeat('x', 262144);
    $metrics = ['zendAlloc' => getenv('USE_ZEND_ALLOC') !== '0' && memory_get_usage(false) > $before];
    unset($allocation);
    gc_collect_cycles();
    $basePeak = memory_get_peak_usage(false);
    $baseMemory = memory_get_usage(false);

    if ($mode === 'decode') {
        $trees = [];
        $metrics['decodedBytes'] = 0;
        foreach ($statuses as $name => $status) {
            $json = $cache->read('provider-'.strtr($name, '/', '~').'.json');
            if (!is_string($json)) {
                throw new RuntimeException('Missing cached metadata for '.$name);
            }
            $before = memory_get_usage(false);
            $trees[$name] = json_decode($json, true);
            $metrics['decodedBytes'] += memory_get_usage(false) - $before;
        }
        $metrics['peak'] = memory_get_peak_usage(false);
        foreach ($trees as $name => $tree) {
            $metrics['counts'][$name] = count($tree['packages'][$name]);
        }
    } else {
        $result = $repo->loadPackages(array_fill_keys(array_keys($statuses), null), $stability, []);
        $metrics['peak'] = memory_get_peak_usage(false);
        $metrics['dispatchDelta'] = $http->dispatchPeak - $basePeak;
        $metrics['pendingBytes'] = $http->dispatchMemory - $baseMemory;
        $metrics['sampled'] = $http->sampled;
        $metrics['options'] = $http->options;
        $metrics['namesFound'] = $result['namesFound'];
        $metrics['output'] = $io->getOutput();
        $metrics['rootFetches'] = $http->rootFetches;
        foreach ($result['packages'] as $package) {
            $metrics['versions'][$package->getName()][] = $package->getVersion();
        }
    }
    $metrics['peakDelta'] = $metrics['peak'] - $basePeak;

    return $metrics;
};

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require dirname(__DIR__, 5).'/vendor/autoload.php';
    echo json_encode($measure($argv[1], $argv[2], json_decode($argv[3], true)));
}

return $measure;
