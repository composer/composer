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
    /**
     * Parses .gitattributes if it exists
     */
    public function __construct(string $sourcePath)
    {
        parent::__construct($sourcePath);

        if (file_exists($sourcePath.'/.gitattributes')) {
            $this->excludePatterns = array_merge(
                $this->excludePatterns,
                $this->parseLines(
                    file($sourcePath.'/.gitattributes'),
                    [$this, 'parseGitAttributesLine']
                )
            );
        }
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
        $parts = Preg::split('#\s+#', $line, 2);

        if (!isset($parts[1])) {
            return null;
        }

        [$pattern, $attributeList] = $parts;
        if (Preg::isMatch('~^"((?:[^"\\\\]|\\\\(?:[abfnrtv"\\\\]|[0-3][0-7]{2}))*)"\s*(.*)$~D', $line, $matches)) {
            $pattern = stripcslashes($matches[1]);
            $attributeList = $matches[2];
        }

        if ($pattern === '' || $pattern[0] === '!' || (strlen($pattern) > strlen('[attr]') && 0 === strpos($pattern, '[attr]'))) {
            return null;
        }

        $exportIgnore = null;
        foreach (Preg::split('#\s+#', $attributeList, -1, PREG_SPLIT_NO_EMPTY) as $attribute) {
            if (!Preg::isMatch('{^([!-]?)(?!builtin_)([A-Za-z0-9_.][A-Za-z0-9_.-]*)(=.*)?$}D', $attribute, $matches)) {
                return null;
            }

            if ($matches[2] === 'export-ignore') {
                $exportIgnore = $matches[1] === '' && !isset($matches[3]);
            }
        }

        if ($exportIgnore === null) {
            return null;
        }

        return $this->generatePattern(($exportIgnore ? '' : '!').$pattern);
    }
}
