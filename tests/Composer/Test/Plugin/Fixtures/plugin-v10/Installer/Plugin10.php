<?php

namespace Installer;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;

/**
 * This fixture plugin cannot be loaded at all as its parent class does not
 * exist, which makes class_exists() throw an engine-level \Error, the same
 * category of failure as a parse error in plugin code.
 */
class Plugin10 extends \Acme\ClassWhichDoesNotExist implements PluginInterface
{
    public function activate(Composer $composer, IOInterface $io)
    {
    }

    public function deactivate(Composer $composer, IOInterface $io)
    {
    }

    public function uninstall(Composer $composer, IOInterface $io)
    {
    }
}
