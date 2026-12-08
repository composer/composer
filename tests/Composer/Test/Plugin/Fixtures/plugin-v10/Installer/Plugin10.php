<?php

namespace Installer;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;

/*
 * This fixture plugin cannot be loaded at all: when its file is included by
 * the autoloader, the call to an undefined function below throws an
 * engine-level \Error, the same category of failure as a parse error in
 * plugin code written for a newer PHP than the one running. A missing parent
 * class is not used to simulate this as that is an uncatchable compile-time
 * error on PHP 7.x.
 */
\Acme\functionWhichDoesNotExist();

class Plugin10 implements PluginInterface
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
