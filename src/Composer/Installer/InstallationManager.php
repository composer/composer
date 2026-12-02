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

namespace Composer\Installer;

use Composer\Console\ProgramStatus;
use Composer\IO\IOInterface;
use Composer\IO\ConsoleIO;
use Composer\Package\PackageInterface;
use Composer\Package\AliasPackage;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\DependencyResolver\Operation\OperationInterface;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\Operation\UpdateOperation;
use Composer\DependencyResolver\Operation\UninstallOperation;
use Composer\DependencyResolver\Operation\MarkAliasInstalledOperation;
use Composer\DependencyResolver\Operation\MarkAliasUninstalledOperation;
use Composer\Downloader\FileDownloader;
use Composer\EventDispatcher\Event;
use Composer\EventDispatcher\EventDispatcher;
use Composer\Util\Loop;
use Composer\Util\Platform;
use React\Promise\PromiseInterface;
use Seld\Signal\SignalHandler;

/**
 * Package operation manager.
 *
 * @author Konstantin Kudryashov <ever.zet@gmail.com>
 * @author Jordi Boggiano <j.boggiano@seld.be>
 * @author Nils Adermann <naderman@naderman.de>
 */
class InstallationManager
{
    /** @var list<InstallerInterface> */
    private $installers = [];
    /** @var array<string, InstallerInterface> */
    private $cache = [];
    /** @var array<string, array<PackageInterface>> */
    private $notifiablePackages = [];
    /** @var Loop */
    private $loop;
    /** @var IOInterface */
    private $io;
    /** @var ?EventDispatcher */
    private $eventDispatcher;
    /** @var bool */
    private $outputProgress;
    /** @var array<int, callable(bool, bool): void> */
    private static $activeSignalFlushes = [];
    /** @var array<int, int> Generation of each active repository snapshot, incremented by nested writes of dirty state. */
    private static $activeWrites = [];
    /** @var array<int, callable(bool, self): void> Last completed state of each repository across nested installs. */
    private static $checkpoints = [];
    /** @var array{self, SignalHandler, array<callable(): ?PromiseInterface<void|null>>|null}|null */
    private static $pendingAbort;

    public function __construct(Loop $loop, IOInterface $io, ?EventDispatcher $eventDispatcher = null)
    {
        $this->loop = $loop;
        $this->io = $io;
        $this->eventDispatcher = $eventDispatcher;
    }

    public function reset(): void
    {
        $this->notifiablePackages = [];
        FileDownloader::$downloadMetadata = [];
    }

    /**
     * Adds installer
     *
     * @param InstallerInterface $installer installer instance
     */
    public function addInstaller(InstallerInterface $installer): void
    {
        array_unshift($this->installers, $installer);
        $this->cache = [];
    }

    /**
     * Removes installer
     *
     * @param InstallerInterface $installer installer instance
     */
    public function removeInstaller(InstallerInterface $installer): void
    {
        if (false !== ($key = array_search($installer, $this->installers, true))) {
            array_splice($this->installers, $key, 1);
            $this->cache = [];
        }
    }

    /**
     * Disables plugins.
     *
     * We prevent any plugins from being instantiated by
     * disabling the PluginManager. This ensures that no third-party
     * code is ever executed.
     */
    public function disablePlugins(): void
    {
        foreach ($this->installers as $i => $installer) {
            if (!$installer instanceof PluginInstaller) {
                continue;
            }

            $installer->disablePlugins();
        }
    }

    /**
     * Returns installer for a specific package type.
     *
     * @param string $type package type
     *
     * @throws \InvalidArgumentException if installer for provided type is not registered
     */
    public function getInstaller(string $type): InstallerInterface
    {
        $type = strtolower($type);

        if (isset($this->cache[$type])) {
            return $this->cache[$type];
        }

        foreach ($this->installers as $installer) {
            if ($installer->supports($type)) {
                return $this->cache[$type] = $installer;
            }
        }

        throw new \InvalidArgumentException('Unknown installer type: '.$type);
    }

    /**
     * Checks whether provided package is installed in one of the registered installers.
     *
     * @param InstalledRepositoryInterface $repo    repository in which to check
     * @param PackageInterface             $package package instance
     */
    public function isPackageInstalled(InstalledRepositoryInterface $repo, PackageInterface $package): bool
    {
        if ($package instanceof AliasPackage) {
            return $repo->hasPackage($package) && $this->isPackageInstalled($repo, $package->getAliasOf());
        }

        return $this->getInstaller($package->getType())->isInstalled($repo, $package);
    }

    /**
     * Install binary for the given package.
     * If the installer associated to this package doesn't handle that function, it'll do nothing.
     *
     * @param PackageInterface $package Package instance
     */
    public function ensureBinariesPresence(PackageInterface $package): void
    {
        try {
            $installer = $this->getInstaller($package->getType());
        } catch (\InvalidArgumentException $e) {
            // no installer found for the current package type (@see `getInstaller()`)
            return;
        }

        // if the given installer support installing binaries
        if ($installer instanceof BinaryPresenceInterface) {
            $installer->ensureBinariesPresence($package);
        }
    }

    /**
     * Executes solver operation.
     *
     * @param InstalledRepositoryInterface $repo         repository in which to add/remove/update packages
     * @param OperationInterface[]         $operations   operations to execute
     * @param bool                         $devMode      whether the install is being run in dev mode
     * @param bool                         $runScripts   whether to dispatch script events
     * @param bool                         $downloadOnly whether to only download packages
     */
    public function execute(InstalledRepositoryInterface $repo, array $operations, bool $devMode = true, bool $runScripts = true, bool $downloadOnly = false): void
    {
        /** @var array<callable(): ?PromiseInterface<void|null>> $cleanupPromises */
        $cleanupPromises = [];
        /** @var bool|null True for completed operations, false after writing, null when a trailing write is required. */
        $repoDirty = null;
        /** @var \Throwable|null $lastWriteError */
        $lastWriteError = null;

        $flushRepo = function (bool $force = false, bool $recover = false) use ($repo, $devMode, &$repoDirty, &$lastWriteError): void {
            $id = spl_object_id($repo);
            $nested = isset(self::$activeWrites[$id]);
            if (($repoDirty !== true && (!$force || $nested)) || ($recover && !isset(self::$checkpoints[$id]))) {
                return;
            }
            self::$activeWrites[$id] = (self::$activeWrites[$id] ?? 0) + 1;

            try {
                do {
                    $generation = self::$activeWrites[$id];
                    $write = $recover && isset(self::$checkpoints[$id]) ? self::$checkpoints[$id] : [$repo, 'write'];
                    $write($devMode, $this);
                } while ($generation !== self::$activeWrites[$id]);
                unset(self::$checkpoints[$id]);
                $repoDirty = false;
            } catch (\Throwable $e) {
                $lastWriteError = $e;

                throw $e;
            } finally {
                if (!$nested) {
                    unset(self::$activeWrites[$id]);
                }
                if ([] === self::$activeWrites && null !== self::$pendingAbort) {
                    self::abort(...self::$pendingAbort);
                }
            }
        };

        $scopeId = spl_object_id($flushRepo);
        self::$activeSignalFlushes[$scopeId] = $flushRepo;
        $signalHandler = SignalHandler::create([SignalHandler::SIGINT, SignalHandler::SIGTERM, SignalHandler::SIGHUP], function (string $signal, SignalHandler $handler) use (&$cleanupPromises): void {
            $this->io->writeError('Received '.$signal.', aborting', true, IOInterface::DEBUG);
            if ([] !== self::$activeWrites) {
                self::$pendingAbort = self::$pendingAbort ?? [$this, $handler, &$cleanupPromises];
            } else {
                self::abort($this, $handler, $cleanupPromises);
            }
        });

        try {
            foreach ($this->getBatches($operations, true) as $batchToExecute) {
                $this->downloadAndExecuteBatch($repo, $batchToExecute, $cleanupPromises, $devMode, $runScripts, $downloadOnly, $operations, $repoDirty, $flushRepo);
            }

            // No operation needs cleanup if the final repository write fails.
            $cleanupPromises = null;
            if (!$downloadOnly) {
                // Even an empty run may need to regenerate InstalledVersions.php after a Composer upgrade.
                $flushRepo($repoDirty === null);
            }
        } catch (\Throwable $e) {
            if ($cleanupPromises !== null) {
                $this->recover('Failed to clean up after error', [$this, 'runCleanup'], $cleanupPromises);
                if ($e !== $lastWriteError) {
                    $this->recover('Failed to save installed repository state after error', $flushRepo, false, true);
                }
            }

            throw $e;
        } finally {
            unset(self::$activeSignalFlushes[$scopeId]);
            if ([] === self::$activeSignalFlushes) {
                self::$checkpoints = [];
            }
            $signalHandler->unregister();
        }
    }

    /**
     * @param array<callable(): ?PromiseInterface<void|null>>|null $cleanupPromises
     */
    private static function abort(self $manager, SignalHandler $handler, ?array $cleanupPromises): void
    {
        self::$pendingAbort = null;
        try {
            $manager->runCleanup($cleanupPromises ?? []);
        } finally {
            try {
                foreach (array_reverse(self::$activeSignalFlushes) as $flush) {
                    $manager->recover('Failed to save installed repository state on abort', $flush, false, true);
                }
                if ($manager->io instanceof ConsoleIO) {
                    $manager->io->writeProgramStatus(ProgramStatus::idle());
                }
            } finally {
                $handler->exitWithLastSignal();
            }
        }
    }

    /** @param mixed ...$args */
    private function recover(string $message, callable $operation, ...$args): void
    {
        try {
            $operation(...$args);
        } catch (\Throwable $error) {
            try {
                $this->io->writeError('<warning>'.$message.': '.$error->getMessage().'</warning>');
            } catch (\Throwable $ignored) {
                // Preserve the original failure if writing the warning fails too.
            }
        }
    }

    /**
     * @param OperationInterface[] $operations    List of operations to execute in this batch
     * @param OperationInterface[] $allOperations Complete list of operations to be executed in the install job, used for event listeners
     * @phpstan-param array<callable(): ?PromiseInterface<void|null>> $cleanupPromises
     * @phpstan-param callable(): void $flushRepo
     */
    private function downloadAndExecuteBatch(InstalledRepositoryInterface $repo, array $operations, array &$cleanupPromises, bool $devMode, bool $runScripts, bool $downloadOnly, array $allOperations, ?bool &$repoDirty, callable $flushRepo): void
    {
        $promises = [];

        foreach ($operations as $index => $operation) {
            $opType = $operation->getOperationType();

            // ignoring alias ops as they don't need to execute anything at this stage
            if (!in_array($opType, ['update', 'install', 'uninstall'], true)) {
                continue;
            }

            if ($opType === 'update') {
                /** @var UpdateOperation $operation */
                $package = $operation->getTargetPackage();
                $initialPackage = $operation->getInitialPackage();
            } else {
                /** @var InstallOperation|MarkAliasInstalledOperation|MarkAliasUninstalledOperation|UninstallOperation $operation */
                $package = $operation->getPackage();
                $initialPackage = null;
            }
            $installer = $this->getInstaller($package->getType());

            $cleanupPromises[$index] = static function () use ($opType, $installer, $package, $initialPackage): ?PromiseInterface {
                // avoid calling cleanup if the download was not even initialized for a package
                // as without installation source configured nothing will work
                if (null === $package->getInstallationSource()) {
                    return \React\Promise\resolve(null);
                }

                return $installer->cleanup($opType, $package, $initialPackage);
            };

            if ($opType !== 'uninstall') {
                $promise = $installer->download($package, $initialPackage);
                if (null !== $promise) {
                    $promises[] = $promise;
                }
            }
        }

        // execute all downloads first
        if (count($promises) > 0) {
            $this->waitOnPromises($promises);
        }

        if ($downloadOnly) {
            $this->runCleanup($cleanupPromises);

            return;
        }

        foreach ($this->getBatches($operations, false) as $batchToExecute) {
            $this->executeBatch($repo, $batchToExecute, $cleanupPromises, $devMode, $runScripts, $allOperations, $repoDirty, $flushRepo);
        }
    }

    /**
     * Isolate plugins before packages that depend on them. Only download-modifying plugins need a separate download batch.
     * @param OperationInterface[] $operations
     * @return list<array<int, OperationInterface>>
     */
    private function getBatches(array $operations, bool $forDownloads): array
    {
        $batches = [];
        $batchIndex = 0;
        foreach ($operations as $index => $operation) {
            if ($operation instanceof InstallOperation || $operation instanceof UpdateOperation) {
                $package = $operation instanceof UpdateOperation ? $operation->getTargetPackage() : $operation->getPackage();
                $separate = $forDownloads
                    ? $package->getType() === 'composer-plugin' && ($package->getExtra()['plugin-modifies-downloads'] ?? false) === true
                    : in_array($package->getType(), ['composer-plugin', 'composer-installer'], true);
                if ($separate) {
                    $batches[] = [$index => $operation];
                    $batchIndex = count($batches);

                    continue;
                }
            }
            $batches[$batchIndex][$index] = $operation;
        }

        return array_values($batches);
    }

    /**
     * @param OperationInterface[] $operations    List of operations to execute in this batch
     * @param OperationInterface[] $allOperations Complete list of operations to be executed in the install job, used for event listeners
     * @phpstan-param array<callable(): ?PromiseInterface<void|null>> $cleanupPromises
     * @phpstan-param callable(): void $flushRepo
     */
    private function executeBatch(InstalledRepositoryInterface $repo, array $operations, array $cleanupPromises, bool $devMode, bool $runScripts, array $allOperations, ?bool &$repoDirty, callable $flushRepo): void
    {
        $promises = [];
        $postExecCallbacks = [];
        $id = spl_object_id($repo);
        $completed = function () use ($repo, $id, &$repoDirty, $flushRepo): void {
            $repoDirty = true;
            if (get_class($repo) !== InstalledFilesystemRepository::class) {
                self::$checkpoints[$id] = [$repo, 'write'];
                $flushRepo();
            } else {
                self::$checkpoints[$id] = $repo->checkpointWriter();
            }
        };

        foreach ($operations as $index => $operation) {
            $opType = $operation->getOperationType();

            // ignoring alias ops as they don't need to execute anything
            if (!in_array($opType, ['update', 'install', 'uninstall'], true)) {
                // output alias ops in debug verbosity as they have no output otherwise
                if ($this->io->isDebug()) {
                    $this->io->writeError('  - ' . $operation->show(false));
                }
                $packageCountBefore = ($operation instanceof MarkAliasInstalledOperation || $operation instanceof MarkAliasUninstalledOperation)
                    ? count($repo)
                    : null;
                $this->{$opType}($repo, $operation);
                if ($packageCountBefore !== null && count($repo) !== $packageCountBefore) {
                    $completed();
                }

                continue;
            }

            if ($opType === 'update') {
                /** @var UpdateOperation $operation */
                $package = $operation->getTargetPackage();
                $initialPackage = $operation->getInitialPackage();
            } else {
                /** @var InstallOperation|MarkAliasInstalledOperation|MarkAliasUninstalledOperation|UninstallOperation $operation */
                $package = $operation->getPackage();
                $initialPackage = null;
            }

            $installer = $this->getInstaller($package->getType());

            [$preEvent, $postEvent] = [
                'install' => [PackageEvents::PRE_PACKAGE_INSTALL, PackageEvents::POST_PACKAGE_INSTALL],
                'update' => [PackageEvents::PRE_PACKAGE_UPDATE, PackageEvents::POST_PACKAGE_UPDATE],
                'uninstall' => [PackageEvents::PRE_PACKAGE_UNINSTALL, PackageEvents::POST_PACKAGE_UNINSTALL],
            ][$opType];

            if ($runScripts && $this->eventDispatcher !== null) {
                if ($repoDirty === true && (get_class($this->eventDispatcher) !== EventDispatcher::class || $this->eventDispatcher->hasEventListeners(new Event($preEvent, [], ['suppress-skip-notice' => true])))) {
                    $flushRepo();
                }
                $this->eventDispatcher->dispatchPackageEvent($preEvent, $devMode, $repo, $allOperations, $operation);
            }

            $dispatcher = $this->eventDispatcher;
            $io = $this->io;

            $promise = $installer->prepare($opType, $package, $initialPackage);
            if (!$promise instanceof PromiseInterface) {
                $promise = \React\Promise\resolve(null);
            }

            $promise = $promise->then(function () use ($opType, $repo, $operation) {
                return $this->{$opType}($repo, $operation);
            })->then($cleanupPromises[$index])
            ->then($completed, static function ($e) use ($opType, $package, $io): void {
                $io->writeError('    <error>' . ucfirst($opType) .' of '.$package->getPrettyName().' failed</error>');

                throw $e;
            });

            if ($runScripts && $dispatcher !== null) {
                $postExecCallbacks[] = static function () use ($dispatcher, $postEvent, $devMode, $repo, $allOperations, $operation, &$repoDirty): void {
                    if (get_class($dispatcher) !== EventDispatcher::class || $dispatcher->hasEventListeners(new Event($postEvent, [], ['suppress-skip-notice' => true]))) {
                        $repoDirty = null;
                    }
                    $dispatcher->dispatchPackageEvent($postEvent, $devMode, $repo, $allOperations, $operation);
                };
            }

            $promises[] = $promise;
        }

        // execute all prepare => installs/updates/removes => cleanup steps
        if (count($promises) > 0) {
            $this->waitOnPromises($promises);
        }

        $flushRepo();

        Platform::workaroundFilesystemIssues();

        foreach ($postExecCallbacks as $cb) {
            $cb();
        }
    }

    /**
     * @param array<PromiseInterface<void|null>> $promises
     */
    private function waitOnPromises(array $promises): void
    {
        $progress = null;
        if (
            $this->outputProgress
            && $this->io instanceof ConsoleIO
            && !((bool) Platform::getEnv('CI'))
            && !$this->io->isDebug()
            && count($promises) > 1
        ) {
            $progress = $this->io->getProgressBar();
        }
        $onProgress = $progress !== null && $this->io instanceof ConsoleIO ? [$this->io, 'writeProgress'] : null;
        try {
            $this->loop->wait($promises, $progress, $onProgress);
        } finally {
            if ($onProgress !== null) {
                $onProgress(null);
            }
        }
        if ($progress !== null) {
            $progress->clear();
            // ProgressBar in non-decorated output does not output a final line-break and clear() does nothing
            if (!$this->io->isDecorated()) {
                $this->io->writeError('');
            }
        }
    }

    /**
     * Executes download operation.
     *
     * @phpstan-return PromiseInterface<void|null>|null
     */
    public function download(PackageInterface $package): ?PromiseInterface
    {
        $installer = $this->getInstaller($package->getType());
        $promise = $installer->cleanup("install", $package);

        return $promise;
    }

    /**
     * Executes install operation.
     *
     * @param InstalledRepositoryInterface $repo      repository in which to check
     * @param InstallOperation             $operation operation instance
     * @phpstan-return PromiseInterface<void|null>|null
     */
    public function install(InstalledRepositoryInterface $repo, InstallOperation $operation): ?PromiseInterface
    {
        $package = $operation->getPackage();
        $installer = $this->getInstaller($package->getType());
        $promise = $installer->install($repo, $package);
        $this->markForNotification($package);

        return $promise;
    }

    /**
     * Executes update operation.
     *
     * @param InstalledRepositoryInterface $repo      repository in which to check
     * @param UpdateOperation              $operation operation instance
     * @phpstan-return PromiseInterface<void|null>|null
     */
    public function update(InstalledRepositoryInterface $repo, UpdateOperation $operation): ?PromiseInterface
    {
        $initial = $operation->getInitialPackage();
        $target = $operation->getTargetPackage();

        $initialType = $initial->getType();
        $targetType = $target->getType();

        if ($initialType === $targetType) {
            $installer = $this->getInstaller($initialType);
            $promise = $installer->update($repo, $initial, $target);
            $this->markForNotification($target);
        } else {
            $promise = $this->getInstaller($initialType)->uninstall($repo, $initial);
            if (!$promise instanceof PromiseInterface) {
                $promise = \React\Promise\resolve(null);
            }

            $installer = $this->getInstaller($targetType);
            $promise = $promise->then(static function () use ($installer, $repo, $target): PromiseInterface {
                $promise = $installer->install($repo, $target);
                if ($promise instanceof PromiseInterface) {
                    return $promise;
                }

                return \React\Promise\resolve(null);
            });
        }

        return $promise;
    }

    /**
     * Uninstalls package.
     *
     * @param InstalledRepositoryInterface $repo      repository in which to check
     * @param UninstallOperation           $operation operation instance
     * @phpstan-return PromiseInterface<void|null>|null
     */
    public function uninstall(InstalledRepositoryInterface $repo, UninstallOperation $operation): ?PromiseInterface
    {
        $package = $operation->getPackage();
        $installer = $this->getInstaller($package->getType());

        return $installer->uninstall($repo, $package);
    }

    /**
     * Executes markAliasInstalled operation.
     *
     * @param InstalledRepositoryInterface $repo      repository in which to check
     * @param MarkAliasInstalledOperation  $operation operation instance
     */
    public function markAliasInstalled(InstalledRepositoryInterface $repo, MarkAliasInstalledOperation $operation): void
    {
        $package = $operation->getPackage();

        if (!$repo->hasPackage($package)) {
            $repo->addPackage(clone $package);
        }
    }

    /**
     * Executes markAlias operation.
     *
     * @param InstalledRepositoryInterface  $repo      repository in which to check
     * @param MarkAliasUninstalledOperation $operation operation instance
     */
    public function markAliasUninstalled(InstalledRepositoryInterface $repo, MarkAliasUninstalledOperation $operation): void
    {
        $package = $operation->getPackage();

        $repo->removePackage($package);
    }

    /**
     * Returns the installation path of a package
     *
     * @return string|null absolute path to install to, which does not end with a slash, or null if the package does not have anything installed on disk
     */
    public function getInstallPath(PackageInterface $package): ?string
    {
        $installer = $this->getInstaller($package->getType());

        return $installer->getInstallPath($package);
    }

    public function setOutputProgress(bool $outputProgress): void
    {
        $this->outputProgress = $outputProgress;
    }

    public function notifyInstalls(IOInterface $io): void
    {
        $promises = [];

        try {
            foreach ($this->notifiablePackages as $repoUrl => $packages) {
                // non-batch API, deprecated
                if (str_contains($repoUrl, '%package%')) {
                    foreach ($packages as $package) {
                        $url = str_replace('%package%', $package->getPrettyName(), $repoUrl);

                        $params = [
                            'version' => $package->getPrettyVersion(),
                            'version_normalized' => $package->getVersion(),
                        ];
                        $opts = [
                            'retry-auth-failure' => false,
                            'http' => [
                                'method' => 'POST',
                                'header' => ['Content-type: application/x-www-form-urlencoded'],
                                'content' => http_build_query($params, '', '&'),
                                'timeout' => 3,
                            ],
                        ];

                        $promises[] = $this->loop->getHttpDownloader()->add($url, $opts);
                    }

                    continue;
                }

                $postData = ['downloads' => []];
                foreach ($packages as $package) {
                    $packageNotification = [
                        'name' => $package->getPrettyName(),
                        'version' => $package->getVersion(),
                    ];
                    if (strpos($repoUrl, 'packagist.org/') !== false) {
                        if (isset(FileDownloader::$downloadMetadata[$package->getName()])) {
                            $packageNotification['downloaded'] = FileDownloader::$downloadMetadata[$package->getName()];
                        } else {
                            $packageNotification['downloaded'] = false;
                        }
                    }
                    $postData['downloads'][] = $packageNotification;
                }

                $opts = [
                    'retry-auth-failure' => false,
                    'http' => [
                        'method' => 'POST',
                        'header' => ['Content-Type: application/json'],
                        'content' => json_encode($postData),
                        'timeout' => 6,
                    ],
                ];

                $promises[] = $this->loop->getHttpDownloader()->add($repoUrl, $opts);
            }

            $this->loop->wait($promises);
        } catch (\Exception $e) {
        }

        $this->reset();
    }

    private function markForNotification(PackageInterface $package): void
    {
        if ($package->getNotificationUrl() !== null) {
            $this->notifiablePackages[$package->getNotificationUrl()][$package->getName()] = $package;
        }
    }

    /**
     * @phpstan-param array<callable(): ?PromiseInterface<void|null>> $cleanupPromises
     */
    private function runCleanup(array $cleanupPromises): void
    {
        $this->loop->abortJobs();

        if ([] !== $cleanupPromises) {
            $ready = \React\Promise\resolve(null);
            $this->loop->wait(array_map([$ready, 'then'], $cleanupPromises));
        }
    }
}
