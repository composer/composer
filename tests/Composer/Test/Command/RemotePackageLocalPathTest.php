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

use Composer\Console\Application;
use Composer\Exception\SecurityException;
use Composer\Json\JsonFile;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Covers the commands which download a package without going through the solver
 */
class RemotePackageLocalPathTest extends TestCase
{
    /** @var string */
    private $dir;
    /** @var string */
    private $prevCwd;
    /** @var array<string, string|false> */
    private $prevEnv = [];

    protected function setUp(): void
    {
        $this->dir = self::getUniqueTmpDirectory();
        $this->prevCwd = (string) getcwd();
        foreach ([
            'COMPOSER_HOME' => $this->dir.'/home',
            'COMPOSER_CACHE_DIR' => $this->dir.'/cache',
            'COMPOSER_DISABLE_NETWORK' => '1',
        ] as $name => $value) {
            $this->prevEnv[$name] = Platform::getEnv($name);
            Platform::putEnv($name, $value);
        }

        $fs = new Filesystem();
        $fs->ensureDirectoryExists($this->dir.'/local');
        file_put_contents($this->dir.'/local/composer.json', '{"name": "foo/bar"}');

        // with the network disabled the repository is loaded from its cache
        $package = [
            'name' => 'foo/bar',
            'dist' => ['type' => 'path', 'url' => $this->dir.'/local'],
            'extra' => ['branch-alias' => ['dev-main' => '2.x-dev']],
        ];
        $cache = new JsonFile($this->dir.'/cache/repo/https---example.org/packages.json');
        $cache->write(['packages' => ['foo/bar' => [
            '1.0.0' => ['version' => '1.0.0'] + $package,
            'dev-main' => ['version' => 'dev-main'] + $package,
        ]]]);
        $json = new JsonFile($this->dir.'/composer.json');
        $json->write(['repositories' => [
            ['type' => 'composer', 'url' => 'https://example.org'],
            ['packagist.org' => false],
        ], 'minimum-stability' => 'dev']);
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->prevCwd);
        foreach ($this->prevEnv as $name => $value) {
            if (false === $value) {
                Platform::clearEnv($name);
            } else {
                Platform::putEnv($name, $value);
            }
        }
        $fs = new Filesystem();
        $fs->removeDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * @dataProvider provideCommands
     *
     * @param array<string, mixed> $args
     */
    public function testRefusesLocalPathsFromRemoteRepository(array $args, string $version): void
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        $e = null;
        try {
            $application->run(new ArrayInput($args + ['package' => 'foo/bar', 'version' => $version, '--no-plugins' => true, '--no-interaction' => true]), new BufferedOutput());
        } catch (SecurityException $e) {
        }

        self::assertNotNull($e);
        self::assertFileDoesNotExist($this->dir.'/out');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function provideCommands(): array
    {
        $createProject = ['command' => 'create-project', 'directory' => 'out', '--repository' => ['https://example.org'], '--no-install' => true];
        $archive = ['command' => 'archive', '--dir' => 'out'];

        return [
            'create-project' => [$createProject, '1.0.0'],
            'create-project with alias' => [$createProject, '2.x-dev'],
            'archive' => [$archive, '1.0.0'],
            'archive with alias' => [$archive, '2.x-dev'],
        ];
    }
}
