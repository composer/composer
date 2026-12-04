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

namespace Composer\Downloader;

use Composer\Package\PackageInterface;
use Composer\Util\VcsAccess;
use React\Promise\PromiseInterface;

/**
 * Stands in for the downloader of a version control system which is disabled by the allow-vcs config option
 *
 * @internal
 */
final class DisabledVcsDownloader implements DownloaderInterface
{
    /** @var string */
    private $type;

    public function __construct(string $type)
    {
        $this->type = $type;
    }

    public function getInstallationSource(): string
    {
        return 'source';
    }

    public function download(PackageInterface $package, string $path, ?PackageInterface $prevPackage = null): PromiseInterface
    {
        throw $this->createException($package);
    }

    public function prepare(string $type, PackageInterface $package, string $path, ?PackageInterface $prevPackage = null): PromiseInterface
    {
        throw $this->createException($type === 'update' && $prevPackage !== null ? $prevPackage : $package);
    }

    public function install(PackageInterface $package, string $path): PromiseInterface
    {
        throw $this->createException($package);
    }

    public function update(PackageInterface $initial, PackageInterface $target, string $path): PromiseInterface
    {
        throw $this->createException($initial);
    }

    public function remove(PackageInterface $package, string $path): PromiseInterface
    {
        throw $this->createException($package);
    }

    public function cleanup(string $type, PackageInterface $package, string $path, ?PackageInterface $prevPackage = null): PromiseInterface
    {
        return \React\Promise\resolve(null);
    }

    private function createException(PackageInterface $package): \RuntimeException
    {
        return new \RuntimeException('Package '.$package->getPrettyName().' can not be handled from its '.$this->type.' source. '.VcsAccess::getDisabledMessage($this->type));
    }
}
