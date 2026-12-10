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

namespace Composer\Test\Command;

use Composer\Test\TestCase;
use Composer\Zstd\Extractor;

class ExportZstdBinaryCommandTest extends TestCase
{
    public function testRequiresADirectoryOutsideOfAPhar(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'export-zstd-binary']));
        self::assertStringContainsString('not running from a phar', $appTester->getDisplay(true));
    }

    public function testCopiesTheBinaries(): void
    {
        $dir = self::getUniqueTmpDirectory();
        try {
            $appTester = $this->getApplicationTester();
            $appTester->run(['command' => 'export-zstd-binary', 'dir' => $dir, '--all' => true]);
            $appTester->assertCommandIsSuccessful();

            $names = Extractor::getBinaryNames();
            self::assertNotEmpty($names);
            $sums = (string) file_get_contents(__DIR__.'/../../../../vendor/composer/zstd/bin/SHA256SUMS');
            foreach ($names as $name) {
                self::assertStringContainsString(hash_file('sha256', $dir.'/'.$name).'  '.$name."\n", $sums);
            }
            self::assertStringContainsString('COMPOSER_ZSTD_BINARY', $appTester->getDisplay(true));
        } finally {
            (new \Composer\Util\Filesystem())->removeDirectory($dir);
        }
    }

    public function testFailsWhenTheDirectoryDoesNotExist(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(1, $appTester->run(['command' => 'export-zstd-binary', 'dir' => __DIR__.'/does-not-exist']));
        self::assertStringContainsString('is not a directory', $appTester->getDisplay(true));
    }
}
