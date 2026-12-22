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
use Composer\Util\Filesystem;

class LicensesCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->initTempComposer([
            'name' => 'test/pkg',
            'version' => '1.2.3',
            'license' => 'MIT',
            'require' => [
                'first/pkg' => '^2.0',
                'second/pkg' => '3.*',
                'third/pkg' => '^1.3',
            ],
            'require-dev' => [
                'dev/pkg' => '~2.0',
            ],
        ]);

        $first = self::getPackage('first/pkg', '2.3.4');
        $first->setLicense(['MIT']);

        $second = self::getPackage('second/pkg', '3.4.0');
        $second->setLicense(['LGPL-2.0-only']);
        $second->setHomepage('https://example.org');

        $third = self::getPackage('third/pkg', '1.5.4');

        $dev = self::getPackage('dev/pkg', '2.3.4.5');
        $dev->setLicense(['MIT']);

        $this->createInstalledJson([$first, $second, $third], [$dev]);
        $this->createComposerLock([$first, $second, $third], [$dev]);
    }

    public function testBasicRun(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license']));

        $expected = [
            ["Name:", "test/pkg"],
            ["Version:", "1.2.3"],
            ["Licenses:", "MIT"],
            ["Dependencies:"],
            [],
            ["Name", "Version", "Licenses"],
            ["dev/pkg", "2.3.4.5", "MIT"],
            ["first/pkg", "2.3.4", "MIT"],
            ["second/pkg", "3.4.0", "LGPL-2.0-only"],
            ["third/pkg", "1.5.4", "none"],
        ];

        array_walk_recursive($expected, static function (&$value): void {
            $value = preg_quote($value, '/');
        });

        foreach (explode(PHP_EOL, $appTester->getDisplay()) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (!isset($expected[$i])) {
                $this->fail('Got more output lines than expected');
            }
            self::assertMatchesRegularExpression("/" . implode("\s+", $expected[$i]) . "/", $line);
        }
    }

    public function testNoDev(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--no-dev' => true]));

        $expected = [
            ["Name:", "test/pkg"],
            ["Version:", "1.2.3"],
            ["Licenses:", "MIT"],
            ["Dependencies:"],
            [],
            ["Name", "Version", "Licenses"],
            ["first/pkg", "2.3.4", "MIT"],
            ["second/pkg", "3.4.0", "LGPL-2.0-only"],
            ["third/pkg", "1.5.4", "none"],
        ];

        array_walk_recursive($expected, static function (&$value): void {
            $value = preg_quote($value, '/');
        });

        foreach (explode(PHP_EOL, $appTester->getDisplay()) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (!isset($expected[$i])) {
                $this->fail('Got more output lines than expected');
            }
            self::assertMatchesRegularExpression("/" . implode("\s+", $expected[$i]) . "/", $line);
        }
    }

    public function testFormatJson(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--format' => 'json'], ['capture_stderr_separately' => true]));

        $expected = [
            "name" => "test/pkg",
            "version" => "1.2.3",
            "license" => ["MIT"],
            "dependencies" => [
                "dev/pkg" => [
                    "version" => "2.3.4.5",
                    "license" => [
                        "MIT",
                    ],
                ],
                "first/pkg" => [
                    "version" => "2.3.4",
                    "license" => [
                        "MIT",
                    ],
                ],
                "second/pkg" => [
                    "version" => "3.4.0",
                    "license" => [
                        "LGPL-2.0-only",
                    ],
                ],
                "third/pkg" => [
                    "version" => "1.5.4",
                    "license" => [],
                ],
            ],
        ];

        self::assertSame($expected, json_decode($appTester->getDisplay(), true));
    }

    public function testFormatSummary(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--format' => 'summary']));

        $expected = [
            ['-', '-'],
            ['License', 'Number of dependencies'],
            ['-', '-'],
            ['MIT', '2'],
            ['LGPL-2.0-only', '1'],
            ['none', '1'],
            ['-', '-'],
        ];

        $lines = explode("\n", $appTester->getDisplay());

        foreach ($expected as $i => $expect) {
            [$key, $value] = $expect;

            self::assertMatchesRegularExpression("/$key\s+$value/", $lines[$i]);
        }
    }

    public function testFormatUnknown(): void
    {
        $this->expectException(\RuntimeException::class);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'license', '--format' => 'unknown']);
    }

    public function testLocked(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--locked' => true]));

        $expected = [
            ["Name:", "test/pkg"],
            ["Version:", "1.2.3"],
            ["Licenses:", "MIT"],
            ["Dependencies:"],
            [],
            ["Name", "Version", "Licenses"],
            ["dev/pkg", "2.3.4.5", "MIT"],
            ["first/pkg", "2.3.4", "MIT"],
            ["second/pkg", "3.4.0", "LGPL-2.0-only"],
            ["third/pkg", "1.5.4", "none"],
        ];

        array_walk_recursive($expected, static function (&$value): void {
            $value = preg_quote($value, '/');
        });

        foreach (explode(PHP_EOL, $appTester->getDisplay()) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (!isset($expected[$i])) {
                $this->fail('Got more output lines than expected');
            }
            self::assertMatchesRegularExpression("/" . implode("\s+", $expected[$i]) . "/", $line);
        }
    }

    public function testLockedNoDev(): void
    {
        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--locked' => true, '--no-dev' => true]));

        $expected = [
            ["Name:", "test/pkg"],
            ["Version:", "1.2.3"],
            ["Licenses:", "MIT"],
            ["Dependencies:"],
            [],
            ["Name", "Version", "Licenses"],
            ["first/pkg", "2.3.4", "MIT"],
            ["second/pkg", "3.4.0", "LGPL-2.0-only"],
            ["third/pkg", "1.5.4", "none"],
        ];

        array_walk_recursive($expected, static function (&$value): void {
            $value = preg_quote($value, '/');
        });

        foreach (explode(PHP_EOL, $appTester->getDisplay()) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }

            if (!isset($expected[$i])) {
                $this->fail('Got more output lines than expected');
            }
            self::assertMatchesRegularExpression("/" . implode("\s+", $expected[$i]) . "/", $line);
        }
    }

    public function testLockedWithoutLockFile(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Valid composer.json and composer.lock files are required to run this command with --locked');

        // Remove the lock file
        @unlink('./composer.lock');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'license', '--locked' => true]);
    }

    public function testLicenseMetadataIsPrintedLiterally(): void
    {
        $package = self::getPackage('vendor/pkg', '1.0.0');
        $package->setLicense(["<fg=foo>MIT</>\x1B[2J"]);
        (new Filesystem())->removeDirectory('vendor');
        $this->createInstalledJson([$package]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license']));

        $output = $appTester->getDisplay();
        self::assertStringContainsString('<fg=foo>MIT</>', $output);
        self::assertStringNotContainsString("\x1B", $output);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--format' => 'summary']));

        $output = $appTester->getDisplay();
        self::assertStringContainsString('<fg=foo>MIT</>', $output);
        self::assertStringNotContainsString("\x1B", $output);
    }

    /**
     * @dataProvider aliasedPackageProvider
     */
    public function testAliasedPackageIsListedOnce(bool $locked, bool $noDev): void
    {
        // start over with a single aliased dependency instead of the packages of setUp()
        (new Filesystem())->removeDirectory('vendor');
        unlink('composer.lock');
        file_put_contents('composer.json', json_encode([
            'name' => 'test/pkg',
            'version' => '1.2.3',
            'require' => ['aliased/pkg' => 'dev-main'],
        ]));

        $aliased = self::getPackage('aliased/pkg', 'dev-main');
        $aliased->setLicense(['MIT']);
        $aliased->setExtra(['branch-alias' => ['dev-main' => '2.0.x-dev']]);

        $this->createInstalledJson([$aliased]);
        $this->createComposerLock([$aliased]);

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--format' => 'summary', '--locked' => $locked, '--no-dev' => $noDev]));

        self::assertMatchesRegularExpression('/MIT\s+1\s/', $appTester->getDisplay());

        $appTester = $this->getApplicationTester();
        self::assertSame(0, $appTester->run(['command' => 'license', '--locked' => $locked, '--no-dev' => $noDev]));

        self::assertSame(1, substr_count($appTester->getDisplay(), 'aliased/pkg'));
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function aliasedPackageProvider(): array
    {
        return [
            'installed' => [false, false],
            'installed no-dev' => [false, true],
            'locked' => [true, false],
            'locked no-dev' => [true, true],
        ];
    }
}
