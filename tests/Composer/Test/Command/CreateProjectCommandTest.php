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
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class CreateProjectCommandTest extends TestCase
{
    /** @var string */
    private $dir;
    /** @var string */
    private $prevCwd;
    /** @var string|false */
    private $prevHome;

    protected function setUp()
    {
        $this->prevCwd = (string) getcwd();
        $this->dir = self::getUniqueTmpDirectory();
        mkdir($this->dir.'/source');
        file_put_contents($this->dir.'/source/composer.json', '{"name": "foo/bar", "version": "1.0.0"}');
        $this->prevHome = Platform::getEnv('COMPOSER_HOME');
        Platform::putEnv('COMPOSER_HOME', $this->dir.'/composer-home');
        chdir($this->dir);
    }

    protected function tearDown()
    {
        chdir($this->prevCwd);
        if (false === $this->prevHome) {
            Platform::clearEnv('COMPOSER_HOME');
        } else {
            Platform::putEnv('COMPOSER_HOME', $this->prevHome);
        }
        // set by create-project for the scripts of the new project
        Platform::clearEnv('COMPOSER_ROOT_VERSION');
        $fs = new Filesystem;
        $fs->removeDirectory($this->dir);
    }

    public function testCreateProjectDoesNotWarnAboutIgnoredHomeConfig()
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        $output = new BufferedOutput();
        $status = $application->run(new ArrayInput(array(
            'command' => 'create-project',
            'package' => 'foo/bar',
            'directory' => 'project',
            'version' => '1.0.0',
            '--repository' => array(
                json_encode(array('type' => 'path', 'url' => $this->dir.'/source', 'options' => array('symlink' => false))),
                '{"packagist.org":false}',
            ),
            '--no-plugins' => true,
            '--no-scripts' => true,
            '--no-install' => true,
        )), $output);

        $display = $output->fetch();
        $this->assertSame(0, $status, $display);
        $this->assertContains('Installing foo/bar (1.0.0)', $display);
        $this->assertNotContains('Ignoring the "home" config', $display);
    }
}
