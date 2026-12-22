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

namespace Composer\Config;

use Composer\Json\JsonFile;
use Composer\Json\JsonManipulator;
use Composer\Json\JsonValidationException;
use Composer\Pcre\Preg;
use Composer\Util\Filesystem;
use Composer\Util\Silencer;

/**
 * JSON Configuration Source
 *
 * @author Jordi Boggiano <j.boggiano@seld.be>
 * @author Beau Simensen <beau@dflydev.com>
 */
class JsonConfigSource implements ConfigSourceInterface
{
    /**
     * @var JsonFile
     */
    private $file;

    /**
     * @var bool
     */
    private $authConfig;

    /**
     * Constructor
     */
    public function __construct(JsonFile $file, bool $authConfig = false)
    {
        $this->file = $file;
        $this->authConfig = $authConfig;
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return $this->file->getPath();
    }

    /**
     * @inheritDoc
     */
    public function addRepository(string $name, $config, bool $append = true): void
    {
        $this->manipulateJson('addRepository', static function (&$config, $repo, $repoConfig) use ($append): void {
            if (!array_is_list($config['repositories'] ?? [])) {
                $list = [];

                foreach ($config['repositories'] as $repositoryIndex => $repository) {
                    if (is_string($repositoryIndex) && is_array($repository)) {
                        // convert to list entry with name
                        if (!isset($repository['name'])) {
                            $repository = ['name' => $repositoryIndex] + $repository;
                        }
                        $list[] = $repository;
                    } elseif (is_string($repositoryIndex)) {
                        // keep boolean entries (e.g. 'packagist.org' => false)
                        $list[] = [$repositoryIndex => $repository];
                    } else {
                        $list[] = $repository;
                    }
                }

                $config['repositories'] = $list;
            }

            if ($repoConfig === false) {
                if (isset($config['repositories'])) {
                    foreach ($config['repositories'] as &$repository) {
                        if (($repository['name'] ?? null) === $repo) {
                            $repository = [$repo => $repoConfig];

                            return;
                        }

                        if ($repository === [$repo => false]) {
                            return;
                        }
                    }

                    unset($repository);
                } else {
                    $config['repositories'] = [];
                }

                $config['repositories'][] = [$repo => $repoConfig];

                return;
            }

            if (is_array($repoConfig) && $repo !== '' && !isset($repoConfig['name'])) {
                $repoConfig = ['name' => $repo] + $repoConfig;
            }

            // ensure uniqueness by removing any existing entries which use the same name
            $config['repositories'] = array_values(array_filter($config['repositories'] ?? [], static function ($val) use ($repo): bool {
                return !isset($val['name']) || $val['name'] !== $repo || $val !== [$repo => false];
            }));

            if ($append) {
                $config['repositories'][] = $repoConfig;
            } else {
                array_unshift($config['repositories'], $repoConfig);
            }
        }, $name, $config, $append);
    }

    /**
     * @inheritDoc
     */
    public function insertRepository(string $name, $config, string $referenceName, int $offset = 0): void
    {
        $this->manipulateJson('insertRepository', static function (&$config, string $name, $repoConfig, string $referenceName, int $offset): void {
            if (!array_is_list($config['repositories'] ?? [])) {
                $list = [];

                foreach ($config['repositories'] as $repositoryIndex => $repository) {
                    if (is_string($repositoryIndex) && is_array($repository)) {
                        // convert to list entry with name
                        if (!isset($repository['name'])) {
                            $repository = ['name' => $repositoryIndex] + $repository;
                        }
                        $list[] = $repository;
                    } elseif (is_string($repositoryIndex)) {
                        // keep boolean entries (e.g. 'packagist.org' => false)
                        $list[] = [$repositoryIndex => $repository];
                    } else {
                        $list[] = $repository;
                    }
                }

                $config['repositories'] = $list;
            }

            // ensure uniqueness by removing any existing entries which use the same name
            $config['repositories'] = array_values(array_filter($config['repositories'] ?? [], static function ($val) use ($name): bool {
                return !isset($val['name']) || $val['name'] !== $name || $val !== [$name => false];
            }));

            $indexToInsert = null;

            foreach ($config['repositories'] as $repositoryIndex => $repository) {
                if (($repository['name'] ?? null) === $referenceName) {
                    $indexToInsert = $repositoryIndex;
                    break;
                }

                if ([$referenceName => false] === $repository) {
                    $indexToInsert = $repositoryIndex;
                    break;
                }
            }

            if ($indexToInsert === null) {
                throw new \RuntimeException(sprintf('The referenced repository "%s" does not exist.', $referenceName));
            }

            if (is_array($repoConfig) && $name !== '' && !isset($repoConfig['name'])) {
                $repoConfig = ['name' => $name] + $repoConfig;
            }

            array_splice($config['repositories'], $indexToInsert + $offset, 0, [$repoConfig]);
        }, $name, $config, $referenceName, $offset);
    }

    /**
     * @inheritDoc
     */
    public function setRepositoryUrl(string $name, string $url): void
    {
        $this->manipulateJson('setRepositoryUrl', static function (&$config, $name, $url): void {
            foreach ($config['repositories'] ?? [] as $index => $repository) {
                if ($name === $index) {
                    $config['repositories'][$index]['url'] = $url;

                    return;
                }

                if ($name === ($repository['name'] ?? null)) {
                    $config['repositories'][$index]['url'] = $url;

                    return;
                }
            }
        }, $name, $url);
    }

    /**
     * @inheritDoc
     */
    public function removeRepository(string $name): void
    {
        $this->manipulateJson('removeRepository', static function (&$config, $repo): void {
            if (!array_is_list($config['repositories'] ?? []) && array_key_exists($repo, $config['repositories'])) {
                unset($config['repositories'][$repo]);
            } else {
                $config['repositories'] = array_values(array_filter($config['repositories'] ?? [], static function ($val) use ($repo): bool {
                    return ($val['name'] ?? null) !== $repo && $val !== [$repo => false];
                }));
            }

            if ([] === $config['repositories']) {
                unset($config['repositories']);
            }
        }, $name);
    }

    /**
     * @inheritDoc
     */
    public function addConfigSetting(string $name, $value): void
    {
        $authConfig = $this->authConfig;
        $this->manipulateJson('addConfigSetting', static function (&$config, $key, $val) use ($authConfig): void {
            if (Preg::isMatch('{^(bitbucket-oauth|github-oauth|gitlab-oauth|gitlab-token|bearer|http-basic|custom-headers|forgejo-token|platform)\.}', $key)) {
                [$key, $host] = explode('.', $key, 2);
                if ($authConfig) {
                    $config[$key][$host] = $val;
                } else {
                    $config['config'][$key][$host] = $val;
                }
            } elseif (strpos($key, 'policy.') === 0) {
                if (!isset($config['config']) || !is_array($config['config'])) {
                    $config['config'] = [];
                }

                $bits = explode('.', $key);
                $last = array_pop($bits);
                $arr = &$config['config'];
                foreach ($bits as $bit) {
                    if (!isset($arr[$bit]) || !is_array($arr[$bit])) {
                        $arr[$bit] = [];
                    }
                    $arr = &$arr[$bit];
                }
                $arr[$last] = $val;
            } else {
                $config['config'][$key] = $val;
            }
        }, $name, $value);
    }

    /**
     * @inheritDoc
     */
    public function removeConfigSetting(string $name): void
    {
        $authConfig = $this->authConfig;
        $this->manipulateJson('removeConfigSetting', static function (&$config, $key) use ($authConfig): void {
            if (Preg::isMatch('{^(bitbucket-oauth|github-oauth|gitlab-oauth|gitlab-token|bearer|http-basic|custom-headers|forgejo-token|platform)\.}', $key)) {
                [$key, $host] = explode('.', $key, 2);
                if ($authConfig) {
                    unset($config[$key][$host]);
                } else {
                    unset($config['config'][$key][$host]);
                }
            } elseif (strpos($key, 'policy.') === 0) {
                if (!isset($config['config']) || !is_array($config['config'])) {
                    return;
                }
                $bits = explode('.', $key);
                $last = array_pop($bits);
                $arr = &$config['config'];
                foreach ($bits as $bit) {
                    if (!isset($arr[$bit]) || !is_array($arr[$bit])) {
                        return;
                    }
                    $arr = &$arr[$bit];
                }
                unset($arr[$last]);
                unset($arr);

                // cascade: drop now-empty ancestors within the policy subtree (stops before config itself)
                while (count($bits) > 0) {
                    $leafKey = array_pop($bits);
                    $parent = &$config['config'];
                    foreach ($bits as $bit) {
                        if (!isset($parent[$bit])) {
                            break 2;
                        }
                        $parent = &$parent[$bit];
                    }
                    if (isset($parent[$leafKey]) && $parent[$leafKey] === []) {
                        unset($parent[$leafKey]);
                    } else {
                        break;
                    }
                    unset($parent);
                }
            } else {
                unset($config['config'][$key]);
            }
        }, $name);
    }

    /**
     * @inheritDoc
     */
    public function addProperty(string $name, $value): void
    {
        $this->manipulateJson('addProperty', static function (&$config, $key, $val): void {
            if (Preg::isMatch('{^(suggest|extra|scripts)\.}', $key)) {
                $bits = self::splitPropertyKey($key);
                $last = array_pop($bits);
                $arr = &$config;
                foreach ($bits as $bit) {
                    if (!isset($arr[$bit]) || !is_array($arr[$bit])) {
                        $arr[$bit] = [];
                    }
                    $arr = &$arr[$bit];
                }
                $arr[$last] = $val;
            } else {
                $config[$key] = $val;
            }
        }, $name, $value);
    }

    /**
     * @inheritDoc
     */
    public function removeProperty(string $name): void
    {
        $this->manipulateJson('removeProperty', static function (&$config, $key): void {
            if (Preg::isMatch('{^(suggest|extra|scripts|autoload|autoload-dev)\.}', $key)) {
                $bits = self::splitPropertyKey($key);
                $last = array_pop($bits);
                $arr = &$config;
                foreach ($bits as $bit) {
                    if (!isset($arr[$bit]) || !is_array($arr[$bit])) {
                        return;
                    }
                    $arr = &$arr[$bit];
                }
                $wasList = array_is_list($arr);
                unset($arr[$last]);
                // keep lists as lists and emptied objects as objects, as JsonManipulator does
                if ($wasList) {
                    $arr = array_values($arr);
                } elseif ($arr === []) {
                    $arr = new \stdClass;
                }
            } else {
                unset($config[$key]);
            }
        }, $name);
    }

    /**
     * @inheritDoc
     */
    public function addLink(string $type, string $name, string $value): void
    {
        $this->manipulateJson('addLink', static function (&$config, $type, $name, $value): void {
            $config[$type][$name] = $value;
        }, $type, $name, $value);
    }

    /**
     * @inheritDoc
     */
    public function removeLink(string $type, string $name): void
    {
        $this->manipulateJson('removeLink', static function (&$config, $type, $name): void {
            if (is_array($config[$type] ?? null) && array_key_exists($name, $config[$type])) {
                unset($config[$type][$name]);
                if ($config[$type] === []) {
                    unset($config[$type]);
                }
            }
        }, $type, $name);
    }

    /**
     * Turns empty arrays back into objects for composer.json keys that must be objects
     *
     * @internal
     * @param array<mixed> $config
     */
    public static function restoreEmptyObjects(array &$config): void
    {
        // apply bottom-up so parent coercion to stdClass doesn't hide deeper sub-keys
        if (isset($config['config']['policy']) && is_array($config['config']['policy'])) {
            foreach ($config['config']['policy'] as $listName => $listValue) {
                if ($listValue === []) {
                    $config['config']['policy'][$listName] = new \stdClass;
                }
            }
            if ($config['config']['policy'] === []) {
                $config['config']['policy'] = new \stdClass;
            }
        }
        foreach (['platform', 'http-basic', 'bearer', 'gitlab-token', 'gitlab-oauth', 'github-oauth', 'custom-headers', 'forgejo-token', 'preferred-install'] as $prop) {
            if (isset($config['config'][$prop]) && $config['config'][$prop] === []) {
                $config['config'][$prop] = new \stdClass;
            }
        }
        foreach (['psr-0', 'psr-4'] as $prop) {
            if (isset($config['autoload'][$prop]) && $config['autoload'][$prop] === []) {
                $config['autoload'][$prop] = new \stdClass;
            }
            if (isset($config['autoload-dev'][$prop]) && $config['autoload-dev'][$prop] === []) {
                $config['autoload-dev'][$prop] = new \stdClass;
            }
        }
        foreach (['require', 'require-dev', 'conflict', 'provide', 'replace', 'suggest', 'config', 'autoload', 'autoload-dev', 'scripts', 'scripts-descriptions', 'scripts-aliases', 'support'] as $prop) {
            if (isset($config[$prop]) && $config[$prop] === []) {
                $config[$prop] = new \stdClass;
            }
        }
    }

    /**
     * @param mixed ...$args
     */
    private function manipulateJson(string $method, callable $fallback, ...$args): void
    {
        if ($this->file->exists()) {
            if (!is_writable($this->file->getPath())) {
                throw new \RuntimeException(sprintf('The file "%s" is not writable.', $this->file->getPath()));
            }

            if (!Filesystem::isReadable($this->file->getPath())) {
                throw new \RuntimeException(sprintf('The file "%s" is not readable.', $this->file->getPath()));
            }

            $contents = (string) file_get_contents($this->file->getPath());
        } elseif ($this->authConfig) {
            $contents = "{\n}\n";
        } else {
            $contents = "{\n    \"config\": {\n    }\n}\n";
        }

        $manipulator = new JsonManipulator($contents);

        $newFile = !$this->file->exists();

        // override manipulator method for auth config files
        if ($this->authConfig && $method === 'addConfigSetting') {
            $method = 'addSubNode';
            [$mainNode, $name] = explode('.', $args[0], 2);
            $args = [$mainNode, $name, $args[1]];
        } elseif ($this->authConfig && $method === 'removeConfigSetting') {
            $method = 'removeSubNode';
            [$mainNode, $name] = explode('.', $args[0], 2);
            $args = [$mainNode, $name];
        }

        // try to update cleanly
        if (call_user_func_array([$manipulator, $method], $args)) {
            Filesystem::safeFilePutContents($this->file->getPath(), $manipulator->getContents());
        } else {
            // on failed clean update, call the fallback and rewrite the whole file
            $config = $this->file->read();
            $this->arrayUnshiftRef($args, $config);
            $fallback(...$args);
            self::restoreEmptyObjects($config);
            $this->file->write($config);
        }

        try {
            $this->file->validateSchema(JsonFile::LAX_SCHEMA);
        } catch (JsonValidationException $e) {
            // restore contents to the original state
            Filesystem::safeFilePutContents($this->file->getPath(), $contents);
            throw new \RuntimeException('Failed to update composer.json with a valid format, reverting to the original content. Please report an issue to us with details (command you run and a copy of your composer.json). '.PHP_EOL.implode(PHP_EOL, $e->getErrors()), 0, $e);
        }

        if ($newFile) {
            Silencer::call('chmod', $this->file->getPath(), 0600);
        }
    }

    /**
     * Mirrors JsonManipulator's key handling: extra/scripts nest at most two levels deep, the rest stays a literal dotted key
     *
     * @return non-empty-list<string>
     */
    private static function splitPropertyKey(string $key): array
    {
        [$mainNode, $name] = explode('.', $key, 2);
        if (in_array($mainNode, ['extra', 'scripts'], true)) {
            return array_merge([$mainNode], explode('.', $name, 2));
        }

        return [$mainNode, $name];
    }

    /**
     * Prepend a reference to an element to the beginning of an array.
     *
     * @param  mixed[] $array
     * @param  mixed $value
     */
    private function arrayUnshiftRef(array &$array, &$value): int
    {
        $return = array_unshift($array, '');
        $array[0] = &$value;

        return $return;
    }
}
