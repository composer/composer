<?php declare(strict_types=1);

use Composer\Config;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\Installer\InstallationManager;
use Composer\Installer\MetapackageInstaller;
use Composer\Installer\NoopInstaller;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;

require dirname(__DIR__, 5).'/vendor/autoload.php';

/** @return list<InstallOperation> */
function signalTestBatch(string $prefix): array
{
    return [
        new InstallOperation(new Package($prefix.'-1', '1.0.0.0', '1.0.0')),
        new InstallOperation(new Package($prefix.'-2', '1.0.0.0', '1.0.0')),
    ];
}

[, $scenario, $dir] = $argv;
$file = $dir.'/installed.json';
$io = new NullIO();
$manager = new InstallationManager(new Loop(new HttpDownloader($io, new Config(false))), $io);

if ($scenario === 'during-write') {
    $json = new class($file) extends JsonFile {
        public function write(array $hash, int $options = JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE): void
        {
            posix_kill(getmypid(), SIGTERM);
            parent::write($hash, $options);
            file_put_contents(dirname($this->getPath()).'/write-finished', 'write-completed');
        }
    };
    $package = new Package('vendor/meta-1', '1.0.0.0', '1.0.0');
    $package->setType('metapackage');
    $manager->addInstaller(new MetapackageInstaller($io));
    $manager->execute(new InstalledFilesystemRepository($json), [new InstallOperation($package)], true, false);
} else {
    $installer = new class extends NoopInstaller {
        /** @var callable(PackageInterface): void */
        public $beforeInstall;

        public function install(InstalledRepositoryInterface $repo, PackageInterface $package)
        {
            ($this->beforeInstall)($package);

            return parent::install($repo, $package);
        }
    };
    $manager->addInstaller($installer);
    if ($scenario === 'mid-batch') {
        $operations = signalTestBatch('vendor/pkg');
        $installer->beforeInstall = static function (PackageInterface $pkg) use ($file): void {
            if ($pkg->getName() === 'vendor/pkg-2') {
                echo is_file($file) ? "written-before-signal\n" : "unflushed-before-signal\n";
                posix_kill(getmypid(), SIGTERM);
            }
        };
    } elseif ($scenario === 'nested') {
        $operations = signalTestBatch('vendor/outer');
        $inner = new InstalledFilesystemRepository(new JsonFile($dir.'/inner.json'));
        $installer->beforeInstall = static function (PackageInterface $pkg) use ($manager, $inner): void {
            if ($pkg->getName() === 'vendor/outer-2') {
                $manager->execute($inner, signalTestBatch('vendor/inner'), true, false);
            } elseif ($pkg->getName() === 'vendor/inner-2') {
                posix_kill(getmypid(), SIGTERM);
            }
        };
    } else {
        throw new LogicException('Unknown signal scenario '.$scenario);
    }

    $manager->execute(new InstalledFilesystemRepository(new JsonFile($file)), $operations, true, false);
}

echo "unexpected-return\n";
