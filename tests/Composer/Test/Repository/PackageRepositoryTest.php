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

namespace Composer\Test\Repository;

use Composer\Repository\PackageRepository;
use Composer\Test\TestCase;

class PackageRepositoryTest extends TestCase
{
    /**
     * @dataProvider provideDistReferences
     * @param array<string, string> $dist
     */
    public function testDistReference(array $dist, ?string $expectedReference, string $expectedUrl): void
    {
        $repo = new PackageRepository(['package' => [
            'name' => 'foo/bar',
            'version' => '1.0.0',
            'source' => ['type' => 'git', 'url' => 'https://github.com/foo/bar.git', 'reference' => 'abc123'],
            'dist' => ['type' => 'zip'] + $dist,
        ]]);

        $package = $repo->getPackages()[0];
        self::assertSame([$expectedUrl], $package->getDistUrls());
        self::assertSame($expectedReference, $package->getDistReference());
    }

    public static function provideDistReferences(): \Generator
    {
        $template = 'https://github.com/foo/bar/archive/%reference%.zip';
        $fixed = 'https://github.com/foo/bar/archive/v1.0.0.zip';

        yield 'use source reference' => [['url' => $template], 'abc123', 'https://github.com/foo/bar/archive/abc123.zip'];
        yield 'keep explicit reference' => [['url' => $template, 'reference' => 'def456'], 'def456', 'https://github.com/foo/bar/archive/def456.zip'];
        yield 'leave fixed URL alone' => [['url' => $fixed], null, $fixed];
    }
}
