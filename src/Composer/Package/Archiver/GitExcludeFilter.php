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

namespace Composer\Package\Archiver;

use Composer\Pcre\Preg;

/**
 * An exclude filter that processes gitattributes
 *
 * It respects export-ignore git attributes
 *
 * @author Nils Adermann <naderman@naderman.de>
 */
class GitExcludeFilter extends BaseExcludeFilter
{
    private const ATTRIBUTE_NAME = '(?!builtin_)[A-Za-z0-9_.][A-Za-z0-9_.-]*';

    /**
     * @var array<string, bool>
     */
    private $excludedDirs = [];

    /**
     * @var array<string, list<array{0: non-empty-string, 1: bool, 2: bool}>> patterns from .gitattributes files below the root, by directory
     */
    private $nestedPatterns = [];

    /**
     * @var array<string, list<array{string, bool}>> macro name => [attribute name, whether it is set]
     */
    private $macros = [];

    /**
     * Parses the root .gitattributes if it exists, nested ones are read as their directories get filtered
     */
    public function __construct(string $sourcePath)
    {
        parent::__construct($sourcePath);

        if (file_exists($sourcePath.'/.gitattributes')) {
            $lines = file($sourcePath.'/.gitattributes');
            if ($lines === false) {
                throw new \RuntimeException('Could not read '.$sourcePath.'/.gitattributes');
            }

            // macros apply to every line, wherever they are defined
            foreach ($lines as $line) {
                $parsed = $this->parseLine(trim($line));
                if ($parsed !== null && null !== ($name = $this->getMacroName($parsed[0]))) {
                    $this->macros[$name] = $parsed[1];
                }
            }

            $this->excludePatterns = array_merge(
                $this->excludePatterns,
                $this->parseLines($lines, [$this, 'parseGitAttributesLine'])
            );
        }
    }

    /**
     * git archive skips export-ignored directories without looking inside,
     * so a later rule cannot re-include anything below them
     */
    public function filter(string $relativePath, bool $exclude): bool
    {
        $pos = strrpos($relativePath, '/');
        if ($pos > 0 && $this->isExcludedDir(substr($relativePath, 0, $pos))) {
            return true;
        }

        return $this->applyPatterns($relativePath, $exclude);
    }

    private function isExcludedDir(string $dir): bool
    {
        if (!isset($this->excludedDirs[$dir])) {
            $pos = strrpos($dir, '/');
            $this->excludedDirs[$dir] = ($pos > 0 && $this->isExcludedDir(substr($dir, 0, $pos))) || $this->applyPatterns($dir, false);
        }

        return $this->excludedDirs[$dir];
    }

    /**
     * Applies the root .gitattributes, then those of each parent directory from the top down,
     * each matching paths relative to its own directory so deeper files take precedence
     */
    private function applyPatterns(string $relativePath, bool $exclude): bool
    {
        $exclude = parent::filter($relativePath, $exclude);

        $pos = 0;
        while (false !== ($pos = strpos($relativePath, '/', $pos + 1))) {
            $dir = substr($relativePath, 0, $pos);
            $path = substr($relativePath, $pos);
            foreach ($this->getNestedPatterns($dir) as [$pattern, $negate]) {
                if (Preg::isMatch($pattern, $path)) {
                    $exclude = !$negate;
                }
            }
        }

        return $exclude;
    }

    /**
     * @return list<array{0: non-empty-string, 1: bool, 2: bool}>
     */
    private function getNestedPatterns(string $dir): array
    {
        if (!isset($this->nestedPatterns[$dir])) {
            $file = $this->sourcePath.$dir.'/.gitattributes';
            $lines = is_file($file) ? file($file) : [];
            if ($lines === false) {
                throw new \RuntimeException('Could not read '.$file);
            }

            // macro definitions are only allowed in the root file, which parseGitAttributesLine skips anyway
            $this->nestedPatterns[$dir] = $this->parseLines($lines, [$this, 'parseGitAttributesLine']);
        }

        return $this->nestedPatterns[$dir];
    }

    /**
     * Callback parser which finds export-ignore rules in git attribute lines
     *
     * @param string $line A line from .gitattributes
     *
     * @return array{0: string, 1: bool, 2: bool}|null An exclude pattern for filter()
     */
    public function parseGitAttributesLine(string $line): ?array
    {
        $parsed = $this->parseLine($line);
        if ($parsed === null) {
            return null;
        }

        [$pattern, $attributes] = $parsed;
        if ($pattern[0] === '!' || (strlen($pattern) > strlen('[attr]') && 0 === strpos($pattern, '[attr]'))) {
            return null;
        }

        $exportIgnore = $this->resolveExportIgnore($attributes, []);
        if ($exportIgnore === null) {
            return null;
        }

        return $this->generatePattern(($exportIgnore ? '' : '!').$pattern);
    }

    /**
     * @return array{non-empty-string, list<array{string, bool}>}|null
     */
    private function parseLine(string $line): ?array
    {
        if (Preg::isMatch('~^"((?:[^"\\\\]|\\\\(?:[abfnrtv"\\\\]|[0-3][0-7]{2}))*)"(.*)$~D', $line, $matches)) {
            $pattern = stripcslashes($matches[1]);
            $attributeList = $matches[2];
        } else {
            $parts = Preg::split('#\s+#', $line, 2);
            $pattern = $parts[0];
            $attributeList = $parts[1] ?? '';
        }

        if ($pattern === '') {
            return null;
        }

        $attributes = [];
        foreach (Preg::split('#\s+#', $attributeList, -1, PREG_SPLIT_NO_EMPTY) as $attribute) {
            if (!Preg::isMatch('{^([!-]?)('.self::ATTRIBUTE_NAME.')(=.*)?$}D', $attribute, $matches)) {
                return null;
            }

            $attributes[] = [$matches[2], $matches[1] === '' && !isset($matches[3])];
        }

        return [$pattern, $attributes];
    }

    private function getMacroName(string $pattern): ?string
    {
        if (Preg::isMatch('{^\[attr\]('.self::ATTRIBUTE_NAME.')$}D', $pattern, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Applies attributes in order, expanding set macros in place
     *
     * @param list<array{string, bool}> $attributes
     * @param array<string, true> $expanding
     */
    private function resolveExportIgnore(array $attributes, array $expanding): ?bool
    {
        $exportIgnore = null;
        foreach ($attributes as [$name, $set]) {
            if ($name === 'export-ignore') {
                $exportIgnore = $set;
            } elseif ($set && isset($this->macros[$name]) && !isset($expanding[$name])) {
                $exportIgnore = $this->resolveExportIgnore($this->macros[$name], $expanding + [$name => true]) ?? $exportIgnore;
            }
        }

        return $exportIgnore;
    }
}
