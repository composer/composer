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

    /**
     * @dataProvider provideSearchInstalled
     * @param array<mixed> $command
     */
    public function testInstalledPackageIsListedOnce(array $command, string $expected): void
    {
        $this->initTempComposer([
            'repositories' => [
                ['packagist.org' => false],
                [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'vendor/installed', 'description' => 'new description', 'version' => '2.0.0', 'abandoned' => 'vendor/other'],
                        ['name' => 'vendor/other', 'description' => 'other description', 'version' => '1.0.0'],
                    ],
                ],
            ],
        ]);

        $installed = self::getPackage('vendor/installed', '1.0.0');
        $installed->setDescription('installed description');
        $this->createInstalledJson([$installed]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'search'], $command));
        self::assertSame(trim($expected), trim($appTester->getDisplay(true)));
    }

    public static function provideSearchInstalled(): \Generator
    {
        yield 'by name and description' => [
            ['tokens' => ['vendor']],
            <<<OUTPUT
vendor/installed <warning>! Abandoned !</warning> installed description
vendor/other     other description
OUTPUT
        ];

        yield 'by vendor only' => [
            ['tokens' => ['vendor'], '--only-vendor' => true],
            'vendor',
        ];

        yield 'json format' => [
            ['tokens' => ['vendor/installed'], '--only-name' => true, '--format' => 'json'],
            <<<OUTPUT
[
    {
        "name": "vendor/installed",
        "description": "installed description",
        "abandoned": "vendor/other"
    }
]
OUTPUT
        ];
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
}
