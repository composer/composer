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
use Symfony\Component\Finder;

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
     * @var array<string, list<array{string, bool}>> macro name => [attribute name, whether it is set]
     */
    private $macros = [];

    /**
     * Parses .gitattributes if it exists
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

        return parent::filter($relativePath, $exclude);
    }

    private function isExcludedDir(string $dir): bool
    {
        if (!isset($this->excludedDirs[$dir])) {
            $pos = strrpos($dir, '/');
            $this->excludedDirs[$dir] = ($pos > 0 && $this->isExcludedDir(substr($dir, 0, $pos))) || parent::filter($dir, false);
        }

        return $this->excludedDirs[$dir];
    }

    /**
     * Callback parser which finds export-ignore rules in git attribute lines
     *
     * @param string $line A line from .gitattributes
     *
     * @return array{0: non-empty-string, 1: bool, 2: bool}|null An exclude pattern for filter()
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

        return [$this->patternToRegex($pattern), !$exportIgnore, false];
    }

    /**
     * Unlike in archive.exclude rules, a slash anywhere but at the end anchors the pattern
     * to the directory of the .gitattributes file, wildcards match a leading dot, and the
     * pattern only applies to the path itself as filter() takes care of the paths below it
     *
     * @return non-empty-string
     */
    private function patternToRegex(string $pattern): string
    {
        $anchor = strpos(rtrim($pattern, '/'), '/') !== false ? '^' : '';

        // keep the leading slash in the glob so that it recognizes a leading **/, then remove the delimiters, ^ and $
        $regex = substr(Finder\Glob::toRegex('/'.trim($pattern, '/'), false), 2, -2);

        // Glob does not support negated character classes
        $regex = str_replace(['[!', '[\\^'], '[^/', $regex);

        return '{'.$anchor.$regex.'$}D';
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
