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

use Composer\Config;
use Composer\Repository\RepositoryFactory;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;

final class RepositoryFactoryTest extends TestCase
{
    public function testManagerWithAllRepositoryTypes(): void
    {
        $manager = RepositoryFactory::manager(
            $this->getMockBuilder('Composer\IO\IOInterface')->getMock(),
            $this->getMockBuilder('Composer\Config')->getMock(),
            $this->getMockBuilder('Composer\Util\HttpDownloader')->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder('Composer\EventDispatcher\EventDispatcher')->disableOriginalConstructor()->getMock()
        );

        $ref = new \ReflectionProperty($manager, 'repositoryClasses');
        (\PHP_VERSION_ID < 80100) and $ref->setAccessible(true);
        $repositoryClasses = $ref->getValue($manager);

        self::assertEquals([
            'composer',
            'vcs',
            'package',
            'pear',
            'git',
            'bitbucket',
            'git-bitbucket',
            'github',
            'gitlab',
            'svn',
            'fossil',
            'perforce',
            'hg',
            'artifact',
            'path',
        ], array_keys($repositoryClasses));
    }

    /**
     * @dataProvider generateRepositoryNameProvider
     *
     * @param int|string            $index
     * @param array<string, string> $config
     * @param array<string, mixed>  $existingRepos
     *
     * @phpstan-param array{url?: string} $config
     */
    public function testGenerateRepositoryName($index, array $config, array $existingRepos, string $expected): void
    {
        self::assertSame($expected, RepositoryFactory::generateRepositoryName($index, $config, $existingRepos));
    }

    public static function generateRepositoryNameProvider(): array
    {
        return [
            [0, [], [], '0'],
            [0, [], [[]], '02'],
            [0, ['url' => 'https://example.org'], [], 'example.org'],
            [0, ['url' => 'https://example.org'], ['example.org' => []], 'example.org2'],
            ['example.org', ['url' => 'https://example.org/repository'], [], 'example.org'],
            ['example.org', ['url' => 'https://example.org/repository'], ['example.org' => []], 'example.org2'],
        ];
    }

    public function testConfigFromStringWithPackagesJsonPathOrFileUrl(): void
    {
        $dir = self::getUniqueTmpDirectory();
        $file = $dir.'/packages.json';
        file_put_contents($file, '{"packages": {"foo/bar": {"1.0.0": {"name": "foo/bar", "version": "1.0.0"}}}}');
        $url = 'file://'.strtr((string) realpath($file),'\\', '/');

        try {
            $io = $this->getIOMock();
            $config = new Config(false);

            self::assertSame(['type' => 'composer', 'url' => $url], RepositoryFactory::configFromString($io, $config, $file));
            self::assertSame(['type' => 'composer', 'url' => $url], RepositoryFactory::configFromString($io, $config, $url));
        } finally {
            (new Filesystem())->removeDirectory($dir);
        }
    }
}
