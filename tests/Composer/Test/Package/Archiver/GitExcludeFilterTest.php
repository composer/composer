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

namespace Composer\Test\Package\Archiver;

use Composer\Package\Archiver\GitExcludeFilter;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;

class GitExcludeFilterTest extends TestCase
{
    /**
     * @dataProvider providePatterns
     *
     * @param mixed[]|null $expected
     */
    public function testPatternEscape(string $ignore, ?array $expected): void
    {
        $filter = new GitExcludeFilter('/');

        self::assertEquals($expected, $filter->parseGitAttributesLine($ignore));
    }

    public static function providePatterns(): array
    {
        return [
            ['app/config/parameters.yml export-ignore', ['{^/app/config/parameters\.yml$}D', false, false]],
            ['app/config/parameters.yml -export-ignore', ['{^/app/config/parameters\.yml$}D', true, false]],
            ['!x export-ignore text', null],
            ['!x export-ignore', null],
            ['[attr]m export-ignore text', null],
            ['[attr] export-ignore', ['{/[attr]$}D', false, false]],
        ];
    }

    /**
     * @dataProvider provideExportIgnoreRules
     *
     * @param array<string, bool> $expected
     */
    public function testExportIgnoreRules(string $attributes, array $expected): void
    {
        $source = self::getUniqueTmpDirectory();
        try {
            file_put_contents($source.'/.gitattributes', $attributes);
            $filter = new GitExcludeFilter($source);

            foreach ($expected as $path => $exclude) {
                self::assertSame($exclude, $filter->filter($path, false), $path);
            }
        } finally {
            (new Filesystem())->removeDirectory($source);
        }
    }

    public static function provideExportIgnoreRules(): array
    {
        return [
            'set alongside another attribute' => [
                "phpstan-baseline.neon export-ignore linguist-generated=true\nfile text export-ignore\n",
                ['/phpstan-baseline.neon' => true, '/file' => true],
            ],
            'later attributes override earlier attributes' => [
                "file export-ignore -export-ignore text\nfile2 -export-ignore export-ignore text\nreset export-ignore !export-ignore\nvalue export-ignore export-ignore=false\n",
                ['/file' => false, '/file2' => true, '/reset' => false, '/value' => false],
            ],
            'later matching lines override each export-ignore state' => [
                "*.txt export-ignore\nunset.txt -export-ignore text\nreset.txt !export-ignore text\nvalue.txt export-ignore=false text\npreserve.txt text linguist-generated=true\n",
                ['/unset.txt' => false, '/reset.txt' => false, '/value.txt' => false, '/preserve.txt' => true],
            ],
            'reset as the only attribute' => [
                "*.txt export-ignore\nkeep.txt !export-ignore\n",
                ['/keep.txt' => false, '/other.txt' => true],
            ],
            'value as the only attribute' => [
                "*.txt export-ignore\nkeep.txt export-ignore=x\n",
                ['/keep.txt' => false, '/other.txt' => true],
            ],
            'quoted paths use Git escapes' => [
                '"quoted file" text export-ignore'."\n".'"escaped\040file" export-ignore text',
                ['/quoted file' => true, '/quoted' => false, '/escaped file' => true],
            ],
            'quoted word with a single attribute' => [
                '"plain" export-ignore',
                ['/plain' => true, '/"plain"' => false],
            ],
            'escaped space with a single attribute' => [
                '"escaped\040file" export-ignore',
                ['/escaped file' => true],
            ],
            'quoted path without a space before the attributes' => [
                '"plain"export-ignore',
                ['/plain' => true],
            ],
            'nothing below an excluded directory is re-included' => [
                "docs export-ignore\ndocs/sub -export-ignore\ndocs/sub/keep.md !export-ignore\n*.md export-ignore\nREADME.md -export-ignore\n",
                ['/docs/sub/keep.md' => true, '/docs/sub' => true, '/src/README.md' => false, '/src/other.md' => true],
            ],
            'a slash in the middle anchors to the root' => [
                "docs/api export-ignore\nbuild/ export-ignore\nplain export-ignore\n",
                ['/docs/api' => true, '/docs/api/a.md' => true, '/src/docs/api' => false, '/my-docs/api' => false, '/src/build/a' => true, '/src/plain' => true, '/src/my-plain' => false],
            ],
            'wildcards match a leading dot' => [
                "/*.yml export-ignore\n?env export-ignore\n/src/* export-ignore\n",
                ['/.travis.yml' => true, '/a.yml' => true, '/src/a.yml' => true, '/lib/.travis.yml' => false, '/lib/.env' => true, '/src/.env.dist' => true],
            ],
            'everything ignored but a few paths' => [
                "/* export-ignore\n/src -export-ignore\n/src/** -export-ignore\n/composer.json -export-ignore\n",
                ['/.github' => true, '/.github/workflows/ci.yml' => true, '/tests/a.php' => true, '/src/a.php' => false, '/src/.a/b.php' => false, '/composer.json' => false],
            ],
            'a re-included directory does not re-include the paths below it' => [
                "*.yml export-ignore\n/* -export-ignore\n",
                ['/a.yml' => false, '/.github' => false, '/.github/ci.yml' => true, '/src/a.yml' => true],
            ],
            'negated character classes' => [
                "/[!.]* export-ignore\n/src/[^a]b export-ignore\n/src -export-ignore\n",
                ['/.env' => false, '/a.php' => true, '/src/ab' => false, '/src/bb' => true],
            ],
            'double wildcards match any number of directories' => [
                "/lib/**/*Test.php export-ignore\n/**/*Bench.php export-ignore\n**/fixtures/a export-ignore\nall/** export-ignore\n",
                ['/lib/ATest.php' => true, '/lib/a/.b/CTest.php' => true, '/src/ATest.php' => false, '/ABench.php' => true, '/a/b/CBench.php' => true, '/fixtures/a' => true, '/x/y/fixtures/a' => true, '/x/fixtures/b' => false, '/all' => false, '/all/.a/b' => true],
            ],
            'macros expand in place' => [
                "a dist-ignore\n[attr]dist-ignore export-ignore\n[attr]nested text dist-ignore\n[attr]keep -export-ignore\n[attr]loop loop export-ignore\nb nested\nc export-ignore keep\nd keep dist-ignore\ne export-ignore -dist-ignore\nf !nested\ng loop\n",
                ['/a' => true, '/b' => true, '/c' => false, '/d' => true, '/e' => true, '/f' => false, '/g' => true],
            ],
        ];
    }
}
