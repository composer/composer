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

namespace Composer\Command;

use Composer\Zstd\ExtractionException;
use Composer\Zstd\Extractor;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Copies the bundled zstd-extract binary out of the phar, for read-only filesystems
 */
class ExportZstdBinaryCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->setName('export-zstd-binary')
            ->setDescription('Copies the bundled zstd-extract binary next to composer.phar, for use on read-only filesystems')
            ->setDefinition([
                new InputArgument('dir', InputArgument::OPTIONAL, 'Directory to copy to, defaults to the directory composer.phar is in'),
                new InputOption('all', null, InputOption::VALUE_NONE, 'Copy the binaries for all platforms instead of the current one only'),
            ])
            ->setHelp(
                <<<EOT
Composer extracts tar.zst archives with a <info>zstd-extract</info> binary bundled
in composer.phar, which it copies to its cache directory to run it. Where that
directory cannot be written to, e.g. in a container with a read-only filesystem,
slower methods are used instead.

The <info>export-zstd-binary</info> command copies the binary to a directory
beforehand, e.g. while building a container image. It is found when it is in
the directory composer.phar is in, or when the COMPOSER_ZSTD_BINARY environment
variable is set to its path or directory. Run the command again after updating
Composer, the binary of another version is ignored.

Read more at https://getcomposer.org/doc/03-cli.md#export-zstd-binary
EOT
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->getIO();
        $phar = \Phar::running(false);
        $dir = $input->getArgument('dir');
        if ($dir === null) {
            if ($phar === '') {
                $io->writeError('<error>Composer is not running from a phar, so the binary already runs in place. Pass a directory to copy it anyway.</error>');

                return 1;
            }
            $dir = dirname($phar);
        }
        $names = $input->getOption('all') ? Extractor::getBinaryNames() : [null];

        try {
            foreach ($names as $name) {
                $io->write('Copied '.Extractor::installBinary($dir, $name));
            }
        } catch (ExtractionException $e) {
            $io->writeError('<error>'.$e->getMessage().'</error>');

            return 1;
        }

        $realDir = realpath($dir);
        if ($phar === '' || $realDir !== realpath(dirname($phar))) {
            $io->write('Set the COMPOSER_ZSTD_BINARY environment variable to '.($realDir !== false ? $realDir : $dir).' for Composer to use it.');
        }

        return 0;
    }
}
