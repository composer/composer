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

use Composer\Package\Archiver\ArchivableFilesFinder;
use Composer\Pcre\Preg;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Symfony\Component\Process\Process;

class ArchivableFilesFinderTest extends TestCase
{
    /**
     * @var string
     */
    protected $sources;
    /**
     * @var ArchivableFilesFinder
     */
    protected $finder;
    /**
     * @var Filesystem
     */
    protected $fs;

    protected function setUp(): void
    {
        $fs = new Filesystem;
        $this->fs = $fs;

        $this->sources = $fs->normalizePath(
            self::getUniqueTmpDirectory()
        );

        $fileTree = [
            '.foo',
            'A/prefixA.foo',
            'A/prefixB.foo',
            'A/prefixC.foo',
            'A/prefixD.foo',
            'A/prefixE.foo',
            'A/prefixF.foo',
            'B/sub/prefixA.foo',
            'B/sub/prefixB.foo',
            'B/sub/prefixC.foo',
            'B/sub/prefixD.foo',
            'B/sub/prefixE.foo',
            'B/sub/prefixF.foo',
            'C/prefixA.foo',
            'C/prefixB.foo',
            'C/prefixC.foo',
            'C/prefixD.foo',
            'C/prefixE.foo',
            'C/prefixF.foo',
            'D/prefixA',
            'D/prefixB',
            'D/prefixC',
            'D/prefixD',
            'D/prefixE',
            'D/prefixF',
            'E/subtestA.foo',
            'F/subtestA.foo',
            'G/subtestA.foo',
            'H/subtestA.foo',
            'I/J/subtestA.foo',
            'K/dirJ/subtestA.foo',
            'toplevelA.foo',
            'toplevelB.foo',
            'prefixA.foo',
            'prefixB.foo',
            'prefixC.foo',
            'prefixD.foo',
            'prefixE.foo',
            'prefixF.foo',
            'parameters.yml',
            'parameters.yml.dist',
            '!important!.txt',
            '!important_too!.txt',
            '#weirdfile',
        ];

        foreach ($fileTree as $relativePath) {
            $path = $this->sources.'/'.$relativePath;
            $fs->ensureDirectoryExists(dirname($path));
            file_put_contents($path, '');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $fs = new Filesystem;
        $fs->removeDirectory($this->sources);
    }

    public function testManualExcludes(): void
    {
        $excludes = [
            'prefixB.foo',
            '!/prefixB.foo',
            '/prefixA.foo',
            'prefixC.*',
            '!*/*/*/prefixC.foo',
            '.*',
        ];

        $this->finder = new ArchivableFilesFinder($this->sources, $excludes);

        self::assertArchivableFiles([
            '/!important!.txt',
            '/!important_too!.txt',
            '/#weirdfile',
            '/A/prefixA.foo',
            '/A/prefixD.foo',
            '/A/prefixE.foo',
            '/A/prefixF.foo',
            '/B/sub/prefixA.foo',
            '/B/sub/prefixC.foo',
            '/B/sub/prefixD.foo',
            '/B/sub/prefixE.foo',
            '/B/sub/prefixF.foo',
            '/C/prefixA.foo',
            '/C/prefixD.foo',
            '/C/prefixE.foo',
            '/C/prefixF.foo',
            '/D/prefixA',
            '/D/prefixB',
            '/D/prefixC',
            '/D/prefixD',
            '/D/prefixE',
            '/D/prefixF',
            '/E/subtestA.foo',
            '/F/subtestA.foo',
            '/G/subtestA.foo',
            '/H/subtestA.foo',
            '/I/J/subtestA.foo',
            '/K/dirJ/subtestA.foo',
            '/parameters.yml',
            '/parameters.yml.dist',
            '/prefixB.foo',
            '/prefixD.foo',
            '/prefixE.foo',
            '/prefixF.foo',
            '/toplevelA.foo',
            '/toplevelB.foo',
        ]);
    }

    public function testGitExcludes(): void
    {
        $this->skipIfNotExecutable('git');

        foreach (['quotedA.foo', 'L/keep.foo', 'L/drop.foo', 'M/sub/keep.foo', 'M/other.foo', 'N/test.foo', 'macroA.foo', 'macroB.foo', 'macroC.foo', 'macroD.foo', 'Q/anchored.foo', 'R/Q/anchored.foo', 'R/.hidden.bar', 'S/a.bar', 'S/sub/.b.bar', 'S/.sub/c.bar', 'T/any.foo', 'U/sub/T/any.foo'] as $relativePath) {
            $this->fs->ensureDirectoryExists(dirname($this->sources.'/'.$relativePath));
            file_put_contents($this->sources.'/'.$relativePath, '');
        }

        file_put_contents($this->sources.'/.gitattributes', implode("\n", [
            '',
            '# gitattributes rules with comments and blank lines',
            'prefixB.foo export-ignore',
            '/prefixA.foo export-ignore',
            'prefixC.* export-ignore',
            '',
            'prefixE.foo export-ignore',
            '# and more',
            '# comments',
            '',
            '/prefixE.foo -export-ignore',
            '/prefixD.foo export-ignore',
            'prefixF.* export-ignore',
            '/*/*/prefixF.foo -export-ignore',
            '',
            'refixD.foo export-ignore',
            '/C export-ignore',
            'D/prefixA export-ignore',
            'E export-ignore',
            'F/ export-ignore',
            'G/* export-ignore',
            'H/** export-ignore',
            'J/ export-ignore',
            'parameters.yml export-ignore',
            '\!important!.txt export-ignore',
            '\#* export-ignore',
            '"quotedA.foo"export-ignore',
            '/L export-ignore',
            '/L/keep.foo -export-ignore',
            'M export-ignore',
            'M/sub -export-ignore',
            'M/sub/keep.foo !export-ignore',
            'macroA.foo dist-ignore',
            '[attr]dist-ignore export-ignore',
            '[attr]nested dist-ignore text',
            '[attr]keep -export-ignore',
            'macroB.foo nested',
            'macroC.foo export-ignore keep',
            'macroD.foo export-ignore -dist-ignore',
            '/N dist-ignore',
            'Q/anchored.foo export-ignore',
            '/R/*.bar export-ignore',
            '/S/**/*.bar export-ignore',
            '**/T/any.foo export-ignore',
        ]));

        $this->finder = new ArchivableFilesFinder($this->sources, []);

        self::assertArchivableFiles($this->getArchivedFiles(
            'git init && '.
            'git config user.email "you@example.com" && '.
            'git config user.name "Your Name" && '.
            'git config commit.gpgsign false && '.
            'git add .git* && '.
            'git commit -m "ignore rules" && '.
            'git add . && '.
            'git commit -m "init" && '.
            'git archive --format=zip --prefix=archive/ -o archive.zip HEAD'
        ));
    }

    public function testSkipExcludes(): void
    {
        $excludes = [
            'prefixB.foo',
        ];

        $this->finder = new ArchivableFilesFinder($this->sources, $excludes, true);

        self::assertArchivableFiles([
            '/!important!.txt',
            '/!important_too!.txt',
            '/#weirdfile',
            '/.foo',
            '/A/prefixA.foo',
            '/A/prefixB.foo',
            '/A/prefixC.foo',
            '/A/prefixD.foo',
            '/A/prefixE.foo',
            '/A/prefixF.foo',
            '/B/sub/prefixA.foo',
            '/B/sub/prefixB.foo',
            '/B/sub/prefixC.foo',
            '/B/sub/prefixD.foo',
            '/B/sub/prefixE.foo',
            '/B/sub/prefixF.foo',
            '/C/prefixA.foo',
            '/C/prefixB.foo',
            '/C/prefixC.foo',
            '/C/prefixD.foo',
            '/C/prefixE.foo',
            '/C/prefixF.foo',
            '/D/prefixA',
            '/D/prefixB',
            '/D/prefixC',
            '/D/prefixD',
            '/D/prefixE',
            '/D/prefixF',
            '/E/subtestA.foo',
            '/F/subtestA.foo',
            '/G/subtestA.foo',
            '/H/subtestA.foo',
            '/I/J/subtestA.foo',
            '/K/dirJ/subtestA.foo',
            '/parameters.yml',
            '/parameters.yml.dist',
            '/prefixA.foo',
            '/prefixB.foo',
            '/prefixC.foo',
            '/prefixD.foo',
            '/prefixE.foo',
            '/prefixF.foo',
            '/toplevelA.foo',
            '/toplevelB.foo',
        ]);
    }

    public function testSymlinksLeadingOutOfTheSourcesAreSkipped(): void
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('Symlinks need elevated permissions on Windows');
        }

        // a sibling directory whose name starts with the sources' name
        $sibling = $this->sources.'-sibling';
        mkdir($sibling);
        file_put_contents($sibling.'/secret', '');
        mkdir($this->sources.'/.git');
        file_put_contents($this->sources.'/.git/config', '');

        symlink($sibling.'/secret', $this->sources.'/A/link-to-sibling');
        symlink($this->sources.'/.git/config', $this->sources.'/A/link-to-git-config');
        symlink($this->sources.'/B/sub/prefixA.foo', $this->sources.'/A/link-inside');

        try {
            $this->finder = new ArchivableFilesFinder($this->sources, [], true);
            $names = [];
            foreach ($this->finder as $file) {
                $names[] = $file->getRelativePathname();
            }
        } finally {
            $this->fs->removeDirectory($sibling);
        }

        self::assertContains('A/link-inside', $names);
        self::assertNotContains('A/link-to-sibling', $names);
        self::assertNotContains('A/link-to-git-config', $names);
    }

    /**
     * @return string[]
     */
    protected function getArchivableFiles(): array
    {
        $files = [];
        foreach ($this->finder as $file) {
            if (!$file->isDir()) {
                $files[] = Preg::replace('#^'.preg_quote($this->sources, '#').'#', '', $this->fs->normalizePath($file->getRealPath()));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return string[]
     */
    protected function getArchivedFiles(string $command): array
    {
        $process = Process::fromShellCommandline($command, $this->sources);
        $process->run();

        $archive = new \PharData($this->sources.'/archive.zip');
        $iterator = new \RecursiveIteratorIterator($archive);

        $files = [];
        foreach ($iterator as $file) {
            $files[] = Preg::replace('#^phar://'.preg_quote($this->sources, '#').'/archive\.zip/archive#', '', $this->fs->normalizePath((string) $file));
        }

        unset($archive, $iterator, $file);
        unlink($this->sources.'/archive.zip');

        return $files;
    }

    /**
     * @param string[] $expectedFiles
     */
    protected function assertArchivableFiles(array $expectedFiles): void
    {
        $actualFiles = $this->getArchivableFiles();

        self::assertEquals($expectedFiles, $actualFiles);
    }
}
