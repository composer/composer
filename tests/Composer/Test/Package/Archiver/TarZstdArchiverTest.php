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

use Composer\Package\Archiver\TarZstdArchiver;
use Composer\Util\Platform;
use Composer\Zstd\Extractor;

class TarZstdArchiverTest extends ArchiverTestCase
{
    /** @var string */
    private $targetDir;

    public function setUp(): void
    {
        parent::setUp();
        $this->targetDir = self::getUniqueTmpDirectory();
        if (!(new TarZstdArchiver())->supports('tar.zst', null)) {
            $this->markTestSkipped('The zstd command is not available');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->filesystem->removeDirectory($this->targetDir);
    }

    public function testSupportsOnlyTarZst(): void
    {
        $archiver = new TarZstdArchiver();
        self::assertTrue($archiver->supports('tar.zst', 'git'));
        self::assertFalse($archiver->supports('tar', 'git'));
        self::assertFalse($archiver->supports('zip', null));
    }

    public function testArchiveHoldsTheFilteredFilesAtItsRoot(): void
    {
        $this->writeFile('file.txt', 'content');
        $this->writeFile('foo/bar/baz', 'kept by negation');
        $this->writeFile('foo/bar/ignoreme', 'excluded');
        $this->writeFile('x/includeme', 'content');
        $this->writeFile('bin/tool', '#!/bin/sh');
        chmod($this->testDir.'/bin/tool', 0755);
        mkdir($this->testDir.'/empty');
        if (!Platform::isWindows()) {
            symlink('file.txt', $this->testDir.'/link');
        }

        $target = $this->targetDir.'/test.tar.zst';
        // an existing archive is replaced
        file_put_contents($target, 'old');
        self::assertSame($target, (new TarZstdArchiver())->archive($this->testDir, $target, 'tar.zst', ['foo/bar', '!/foo/bar/baz']));

        $dest = $this->targetDir.'/extracted';
        (new Extractor())->extract($target, $dest);

        $expected = ['bin/tool', 'empty', 'file.txt', 'foo/bar/baz', 'x/includeme'];
        if (!Platform::isWindows()) {
            $expected[] = 'link';
            // archived as the file it points to
            self::assertFalse(is_link($dest.'/link'));
            self::assertSame('content', file_get_contents($dest.'/link'));
            self::assertTrue(is_executable($dest.'/bin/tool'));
            self::assertFalse(is_executable($dest.'/file.txt'));
        }
        sort($expected);
        self::assertSame($expected, $this->listTree($dest));
        self::assertSame('kept by negation', file_get_contents($dest.'/foo/bar/baz'));
    }

    public function testNamesDifferingByCaseNeedTheCaseSensitiveFlag(): void
    {
        $this->writeFile('Readme', 'upper');
        if (false !== @file_get_contents($this->testDir.'/readme')) {
            $this->markTestSkipped('The filesystem is not case sensitive');
        }
        $this->writeFile('readme', 'lower');

        $archiver = new TarZstdArchiver();
        $target = $this->targetDir.'/test.tar.zst';
        try {
            $archiver->archive($this->testDir, $target, 'tar.zst');
            self::fail('Expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('"readme": differs only by case from "Readme"', $e->getMessage());
            self::assertStringContainsString('--case-sensitive', $e->getMessage());
        }
        self::assertFileDoesNotExist($target);

        $archiver->setCaseSensitive(true);
        $archiver->archive($this->testDir, $target, 'tar.zst');
        self::assertFileExists($target);
    }

    private function writeFile(string $path, string $content): void
    {
        $path = $this->testDir.'/'.$path;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }

    /**
     * @return list<string> files and empty directories
     */
    private function listTree(string $dir, string $prefix = ''): array
    {
        $result = [];
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $name) {
            if (is_dir($dir.'/'.$name) && !is_link($dir.'/'.$name)) {
                $children = $this->listTree($dir.'/'.$name, $prefix.$name.'/');
                $result = array_merge($result, $children === [] ? [$prefix.$name] : $children);
            } else {
                $result[] = $prefix.$name;
            }
        }
        sort($result);

        return $result;
    }
}
