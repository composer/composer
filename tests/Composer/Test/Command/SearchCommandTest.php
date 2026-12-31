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
use Composer\Util\Platform;
use InvalidArgumentException;

final class SearchCommandTest extends TestCase
{
    /**
     * @dataProvider provideSearch
     * @param array<mixed> $command
     */
    public function testSearch(array $command, string $expected = ''): void
    {
        $this->initTempComposer([
            'repositories' => [
                ['packagist.org' => false],
                [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor-1/package-1', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'foo/bar', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'bar/baz', 'description' => 'fancy baz', 'version' => '1.0.0', 'abandoned' => true],
                        ['name' => 'vendor-2/fancy-package', 'fancy description', 'version' => '1.0.0', 'type' => 'foo'],
                    ],
                ],
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'search'], $command));
        self::assertSame(trim($expected), trim($appTester->getDisplay(true)));
    }

    public function testInvalidFormat(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packagist.org' => false,
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $result = $appTester->run(['command' => 'search', '--format' => 'test-format', 'tokens' => ['test']]);
        self::assertSame(1, $result);
        self::assertSame('Unsupported format "test-format". See help for supported formats.', trim($appTester->getDisplay(true)));
    }

    public function testInvalidFlags(): void
    {
        $this->initTempComposer([
            'repositories' => [
                'packagist.org' => false,
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--only-name and --only-vendor cannot be used together');
        $appTester->run(['command' => 'search', '--only-vendor' => true, '--only-name' => true, 'tokens' => ['test']]);
    }

    public static function provideSearch(): \Generator
    {
        yield 'by name and description' => [
            ['tokens' => ['fancy']],
            <<<OUTPUT
bar/baz                <warning>! Abandoned !</warning> fancy baz
vendor-2/fancy-package
OUTPUT
        ];

        yield 'by name and description with multiple tokens' => [
            ['tokens' => ['fancy', 'vendor']],
            <<<OUTPUT
vendor-1/package-1     generic description
bar/baz                <warning>! Abandoned !</warning> fancy baz
vendor-2/fancy-package
OUTPUT
        ];

        yield 'by name only' => [
            ['tokens' => ['fancy'], '--only-name' => true],
            <<<OUTPUT
vendor-2/fancy-package
OUTPUT
        ];

        yield 'by vendor only' => [
            ['tokens' => ['bar'], '--only-vendor' => true],
            <<<OUTPUT
bar
OUTPUT
        ];

        yield 'by type' => [
            ['tokens' => ['vendor'], '--type' => 'foo'],
            <<<OUTPUT
vendor-2/fancy-package
OUTPUT
        ];

        yield 'json format' => [
            ['tokens' => ['vendor-2/fancy'], '--format' => 'json'],
            <<<OUTPUT
[
    {
        "name": "vendor-2/fancy-package",
        "description": null
    }
]
OUTPUT
        ];

        yield 'no results' => [
            ['tokens' => ['invalid-package-name']],
        ];
    }

    public function testVerboseOutput(): void
    {
        $this->initTempComposer([
            'repositories' => [
                ['packagist.org' => false],
                [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor-1/package-1', 'description' => 'generic description', 'version' => '1.0.0'],
                        ['name' => 'vendor-1/package-2', 'description' => 'another package', 'version' => '1.0.0'],
                        ['name' => 'foo/bar', 'description' => 'generic description', 'version' => '1.0.0'],
                    ],
                ],
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'search', 'tokens' => ['vendor-1'], '-vvv' => true]);

        $output = $appTester->getDisplay(true);
        self::assertStringContainsString('Searched installed array repo (defining 0 package), found 0 result(s)', $output);
        self::assertStringContainsString('Searched platform repo, found 0 result(s)', $output);
        self::assertStringContainsString('Searched package repo (defining 3 packages), found 2 result(s)', $output);
        self::assertStringContainsString('vendor-1/package-1', $output);
        self::assertStringContainsString('vendor-1/package-2', $output);
    }

    public function testDescriptionIsPrintedLiterally(): void
    {
        $this->initTempComposer([
            'repositories' => [
                ['packagist.org' => false],
                [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/pkg', 'description' => 'A <fg=foo>description</>', 'version' => '1.0.0'],
                    ],
                ],
            ],
        ]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'search', 'tokens' => ['vendor']]);

        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('vendor/pkg A <fg=foo>description</>', $appTester->getDisplay(true));
    }

    /**
     * @dataProvider provideDescriptionWidth
     * @requires extension mbstring
     */
    public function testDescriptionIsTrimmedToTerminalWidth(string $name, string $description, bool $abandoned, string $expected): void
    {
        $this->initTempComposer([
            'repositories' => [
                ['packagist.org' => false],
                [
                    'type' => 'package',
                    'package' => [
                        ['name' => $name, 'description' => $description, 'version' => '1.0.0', 'abandoned' => $abandoned],
                    ],
                ],
            ],
        ]);

        $columns = Platform::getEnv('COLUMNS');
        // one column is left unused on Windows
        Platform::putEnv('COLUMNS', Platform::isWindows() ? '81' : '80');
        try {
            $appTester = $this->getApplicationTester();
            $appTester->run(['command' => 'search', 'tokens' => ['vendor']]);
        } finally {
            if ($columns === false) {
                Platform::clearEnv('COLUMNS');
            } else {
                Platform::putEnv('COLUMNS', $columns);
            }
        }

        $appTester->assertCommandIsSuccessful();
        self::assertSame($expected, trim($appTester->getDisplay(true)));
    }

    public static function provideDescriptionWidth(): \Generator
    {
        // 80 columns - 11 for the padded name - 2 spare ones leaves 67 for the description
        yield 'long description' => ['vendor/pkg', str_repeat('a', 68), false, 'vendor/pkg '.str_repeat('a', 64).'...'];
        yield 'multibyte description which fits' => ['vendor/pkg', str_repeat('é', 67), false, 'vendor/pkg '.str_repeat('é', 67)];
        yield 'double-width characters' => ['vendor/pkg', str_repeat('日', 34), false, 'vendor/pkg '.str_repeat('日', 32).'...'];
        yield 'abandoned package' => ['vendor/pkg', str_repeat('a', 54), true, 'vendor/pkg <warning>! Abandoned !</warning> '.str_repeat('a', 50).'...'];
        yield 'no space left for the description' => ['vendor/'.str_repeat('a', 80), 'description', false, 'vendor/'.str_repeat('a', 80)];
    }
}
