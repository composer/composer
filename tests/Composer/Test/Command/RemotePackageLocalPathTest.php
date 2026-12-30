<?php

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
    private $prevEnv = array();

    protected function setUp()
    {
        $this->dir = self::getUniqueTmpDirectory();
        $this->prevCwd = (string) getcwd();
        foreach (array(
            'COMPOSER_HOME' => $this->dir.'/home',
            'COMPOSER_CACHE_DIR' => $this->dir.'/cache',
            'COMPOSER_DISABLE_NETWORK' => '1',
        ) as $name => $value) {
            $this->prevEnv[$name] = Platform::getEnv($name);
            Platform::putEnv($name, $value);
        }

        $fs = new Filesystem();
        $fs->ensureDirectoryExists($this->dir.'/local');
        file_put_contents($this->dir.'/local/composer.json', '{"name": "foo/bar"}');

        // with the network disabled the repository is loaded from its cache
        $package = array(
            'name' => 'foo/bar',
            'dist' => array('type' => 'path', 'url' => $this->dir.'/local'),
            'extra' => array('branch-alias' => array('dev-main' => '2.x-dev')),
        );
        $cache = new JsonFile($this->dir.'/cache/repo/https---example.org/packages.json');
        $cache->write(array('packages' => array('foo/bar' => array(
            '1.0.0' => array('version' => '1.0.0') + $package,
            'dev-main' => array('version' => 'dev-main') + $package,
        ))));
        $json = new JsonFile($this->dir.'/composer.json');
        $json->write(array('repositories' => array(
            array('type' => 'composer', 'url' => 'https://example.org'),
            array('packagist.org' => false),
        ), 'minimum-stability' => 'dev'));
        chdir($this->dir);
    }

    protected function tearDown()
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
     * @param string $version
     */
    public function testRefusesLocalPathsFromRemoteRepository(array $args, $version)
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        $e = null;
        try {
            $application->run(new ArrayInput($args + array('package' => 'foo/bar', 'version' => $version, '--no-plugins' => true, '--no-interaction' => true)), new BufferedOutput());
        } catch (\Composer\Exception\SecurityException $e) {
        }

        $this->assertNotNull($e);
        $this->assertFileNotExists($this->dir.'/out');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function provideCommands()
    {
        $createProject = array('command' => 'create-project', 'directory' => 'out', '--repository' => array('https://example.org'), '--no-install' => true);
        $archive = array('command' => 'archive', '--dir' => 'out');

        return array(
            'create-project' => array($createProject, '1.0.0'),
            'create-project with alias' => array($createProject, '2.x-dev'),
            'archive' => array($archive, '1.0.0'),
            'archive with alias' => array($archive, '2.x-dev'),
        );
    }
}
