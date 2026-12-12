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

use Composer\Composer;
use Composer\FilterList\FilterListProvider\FilterListProviderSet;
use Composer\Policy\ListPolicyConfig;
use Composer\Policy\PolicyConfig;
use Composer\Repository\PlatformRepository;
use Composer\Repository\RepositorySet;
use Composer\Repository\RepositoryUtils;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Composer\Package\PackageInterface;
use Composer\Repository\InstalledRepository;
use Composer\Advisory\Auditor;
use Composer\Console\Input\InputOption;

class AuditCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->setName('audit')
            ->setDescription('Checks for security vulnerability advisories for installed packages')
            ->setDefinition([
                new InputOption('no-dev', null, InputOption::VALUE_NONE, 'Disables auditing of require-dev packages.'),
                new InputOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format. Must be "table", "plain", "json", or "summary".', Auditor::FORMAT_TABLE, Auditor::FORMATS),
                new InputOption('locked', null, InputOption::VALUE_NONE, 'Audit based on the lock file instead of the installed packages.'),
                new InputOption('abandoned', null, InputOption::VALUE_REQUIRED, 'Behavior on abandoned packages. Must be "ignore", "report", or "fail".', null, ListPolicyConfig::AUDITS),
                new InputOption('ignore-severity', null, InputOption::VALUE_IS_ARRAY | InputOption::VALUE_REQUIRED, 'Ignore advisories of a certain severity level.', [], ['low', 'medium', 'high', 'critical']),
                new InputOption('ignore-unreachable', null, InputOption::VALUE_NONE, 'Ignore repositories and dependency policy sources that are unreachable or return a non-200 status code.'),
                new InputOption('direct', 'D', InputOption::VALUE_NONE, 'Only audit packages directly required by the root package, skipping transitive dependencies.'),
            ])
            ->setHelp(
                <<<EOT
The <info>audit</info> command checks for security vulnerability advisories for installed packages.

If you do not want to include dev dependencies in the audit you can omit them with --no-dev

If you only want to audit packages your root package requires directly, use --direct (-D)

If you want to ignore repositories and dependency policy sources that are unreachable or return a non-200 status code, use --ignore-unreachable

Read more at https://getcomposer.org/doc/03-cli.md#audit
EOT
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $composer = $this->requireComposer();
        $packages = $this->getPackages($composer, $input);

        if (count($packages) === 0) {
            $rootPackage = $composer->getPackage();
            $requires = $rootPackage->getRequires();
            if (!$input->getOption('no-dev')) {
                $requires = array_merge($requires, $rootPackage->getDevRequires());
            }
            // requires the root package satisfies itself never get installed
            $requires = array_diff_key($requires, $rootPackage->getProvides(), $rootPackage->getReplaces());

            if (count(array_filter(array_keys($requires), static function (string $name): bool {
                return !PlatformRepository::isPlatformPackage($name);
            })) > 0) {
                if ($input->getOption('locked')) {
                    $this->getIO()->writeError('No locked packages found but composer.json has requirements. The lock file is likely outdated, run "composer update" to update it.');
                } else {
                    $this->getIO()->writeError('No installed packages found. Please run "composer install" before running "audit" or pass "--locked" to audit the lock file.');
                }
 
                return Auditor::STATUS_FAILED;
            }

            $this->getIO()->writeError('No packages - skipping audit.');

            return Auditor::STATUS_OK;
        }

        // filtered after the empty check so an empty result is not mistaken for a missing install
        if ($input->getOption('direct')) {
            $packages = $this->filterDirectPackages($composer, $input, $packages);
            if (count($packages) === 0) {
                $this->getIO()->writeError('No direct dependencies - skipping audit.');

                return Auditor::STATUS_OK;
            }
        }

        $auditor = new Auditor();
        $repoSet = new RepositorySet();
        foreach ($composer->getRepositoryManager()->getRepositories() as $repo) {
            $repoSet->addRepository($repo);
        }

        $abandoned = $input->getOption('abandoned');
        if ($abandoned !== null && !in_array($abandoned, ListPolicyConfig::AUDITS, true)) {
            throw new \InvalidArgumentException('--abandoned must be one of '.implode(', ', ListPolicyConfig::AUDITS).'.');
        }

        $policyConfig = $this->createPolicyConfig($composer->getConfig(), $input);
        if (!$policyConfig->enabled) {
            $this->getIO()->writeError('<warning>Dependency policies are disabled (via the "policy" config or COMPOSER_POLICY env var), so the audit does not check anything.</warning>');
        }
        if ($abandoned !== null) {
            $policyConfig = $policyConfig->withAudit($abandoned);
        }

        $ignoreSeverities = $input->getOption('ignore-severity');
        if (count($ignoreSeverities) > 0) {
            $policyConfig = $policyConfig->withIgnoreSeverity(array_values($ignoreSeverities));
        }
        if ($input->getOption('ignore-unreachable')) {
            $policyConfig = $policyConfig->withIgnoreUnreachable('audit');
        }

        // the abandoned state in the lock file and installed.json is only updated when a package gets updated
        if ($policyConfig->abandoned->audit !== ListPolicyConfig::AUDIT_IGNORE) {
            $packages = $repoSet->loadCurrentPackages($packages);
        }

        $filterListProviderSet = $policyConfig->enabled ? FilterListProviderSet::create($policyConfig, $composer->getRepositoryManager()->getRepositories(), $composer->getLoop()->getHttpDownloader()) : null;

        return min(255, $auditor->audit(
            $this->getIO(),
            $repoSet,
            $policyConfig,
            $packages,
            $this->getAuditFormat($input, 'format'),
            false,
            $filterListProviderSet
        ));

    }

    /**
     * @return PackageInterface[]
     */
    private function getPackages(Composer $composer, InputInterface $input): array
    {
        if ($input->getOption('locked')) {
            if (!$composer->getLocker()->isLocked()) {
                throw new \UnexpectedValueException('Valid composer.json and composer.lock files are required to run this command with --locked');
            }
            $locker = $composer->getLocker();

            return $locker->getLockedRepository(!$input->getOption('no-dev'))->getPackages();
        }

        $rootPkg = $composer->getPackage();
        $installedRepo = new InstalledRepository([$composer->getRepositoryManager()->getLocalRepository()]);

        if ($input->getOption('no-dev')) {
            return RepositoryUtils::filterRequiredPackages($installedRepo->getPackages(), $rootPkg);
        }

        return $installedRepo->getPackages();
    }

    /**
     * @param PackageInterface[] $packages
     * @return list<PackageInterface>
     */
    private function filterDirectPackages(Composer $composer, InputInterface $input, array $packages): array
    {
        $rootPkg = $composer->getPackage();
        $requires = $rootPkg->getRequires();
        if (!$input->getOption('no-dev')) {
            $requires = array_merge($requires, $rootPkg->getDevRequires());
        }

        // getNames() includes replaced/provided names so e.g. symfony/symfony counts when symfony/console is required
        return array_values(array_filter($packages, static function (PackageInterface $package) use ($requires): bool {
            return count(array_intersect_key($requires, array_flip($package->getNames()))) > 0;
        }));
    }
}
