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

namespace Composer\Advisory;

use Composer\FilterList\FilterListAuditor;
use Composer\FilterList\FilterListEntry;
use Composer\FilterList\FilterListProvider\FilterListProviderSet;
use Composer\IO\ConsoleIO;
use Composer\IO\IOInterface;
use Composer\Json\JsonFile;
use Composer\Package\AliasPackage;
use Composer\Package\BasePackage;
use Composer\Package\CompletePackageInterface;
use Composer\Package\PackageInterface;
use Composer\Pcre\Preg;
use Composer\Policy\ListPolicyConfig;
use Composer\Policy\PolicyConfig;
use Composer\Repository\RepositorySet;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Util\PackageInfo;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * @internal
 */
class Auditor
{
    public const FORMAT_TABLE = 'table';

    public const FORMAT_PLAIN = 'plain';

    public const FORMAT_JSON = 'json';

    public const FORMAT_SUMMARY = 'summary';

    public const FORMATS = [
        self::FORMAT_TABLE,
        self::FORMAT_PLAIN,
        self::FORMAT_JSON,
        self::FORMAT_SUMMARY,
    ];

    /** @deprecated Use ListPolicyConfig::AUDIT_IGNORE instead */
    public const ABANDONED_IGNORE = ListPolicyConfig::AUDIT_IGNORE;
    /** @deprecated Use ListPolicyConfig::AUDIT_REPORT instead */
    public const ABANDONED_REPORT = ListPolicyConfig::AUDIT_REPORT;
    /** @deprecated Use ListPolicyConfig::AUDIT_FAIL instead */
    public const ABANDONED_FAIL = ListPolicyConfig::AUDIT_FAIL;

    /** Values to determine the audit result. */
    public const STATUS_OK = 0;
    public const STATUS_FAILED = 1;

    /** @var CooldownAuditor */
    private $cooldownAuditor;

    public function __construct(?CooldownAuditor $cooldownAuditor = null)
    {
        $this->cooldownAuditor = $cooldownAuditor ?? new CooldownAuditor();
    }

    /**
     * @param PolicyConfig $policyConfig Source of truth for ignore lists, severity filters, and per-list audit settings.
     * @param PackageInterface[] $packages
     * @param self::FORMAT_* $format The format that will be used to output audit results.
     * @param bool $warningOnly If true, outputs a warning. If false, outputs an error.
     * @param array<string, string> $rootReferences Commit references the root package pins dev requirements to, keyed by lowercase package name
     *
     * @return 0|1 Where 0 on success means no issues found, and 1 means there were issues found
     * @throws InvalidArgumentException If no packages are passed in
     */
    public function audit(IOInterface $io, RepositorySet $repoSet, PolicyConfig $policyConfig, array $packages, string $format, bool $warningOnly = true, ?FilterListProviderSet $filterListProviderSet = null, array $rootReferences = []): int
    {
        $ignoreList = $policyConfig->advisories->getIgnoreListForOperation('audit');
        $ignoredSeverities = $policyConfig->advisories->getIgnoreSeverityForOperation('audit');

        $allAdvisories = [];
        $unreachableRepos = [];
        if ($policyConfig->advisories->audit !== ListPolicyConfig::AUDIT_IGNORE) {
            $result = $repoSet->getMatchingSecurityAdvisories($packages, $format === self::FORMAT_SUMMARY, $policyConfig->ignoreUnreachable->audit);
            $allAdvisories = $result['advisories'];
            $unreachableRepos = $result['unreachableRepos'];

            // we need the CVE & remote IDs and severity set to filter ignores correctly so if we have any matches using the optimized codepath above
            // and ignores are set then we need to query again the full data to make sure it can be filtered
            if ($format === self::FORMAT_SUMMARY && $this->needsCompleteAdvisoryLoad($allAdvisories, $ignoreList, $ignoredSeverities)) {
                $result = $repoSet->getMatchingSecurityAdvisories($packages, false, $policyConfig->ignoreUnreachable->audit);
                $allAdvisories = $result['advisories'];
                $unreachableRepos = array_merge($unreachableRepos, $result['unreachableRepos']);
            }
        }

        $pinnedDevVersions = [];
        if ($policyConfig->advisories->audit !== ListPolicyConfig::AUDIT_IGNORE && $policyConfig->advisories->auditPinnedDevVersions !== ListPolicyConfig::AUDIT_IGNORE) {
            $pinnedDevVersions = $this->collectPinnedDevVersions($repoSet, $policyConfig, $packages, $rootReferences, $allAdvisories, $format, $ignoreList, $ignoredSeverities, $unreachableRepos);
        }
        ['advisories' => $advisories, 'ignoredAdvisories' => $ignoredAdvisories] = $this->processAdvisories($allAdvisories, $ignoreList, $ignoredSeverities);

        $abandonedCount = 0;
        $affectedPackagesCount = count($advisories);
        $failedAdvisoriesCount = $policyConfig->advisories->audit === ListPolicyConfig::AUDIT_FAIL ? $affectedPackagesCount : 0;
        if ($policyConfig->abandoned->audit === ListPolicyConfig::AUDIT_IGNORE) {
            $abandonedPackages = [];
        } else {
            // abandonment is per package, so aliases would only report it twice
            $canonicalPackages = array_filter($packages, static function (PackageInterface $package): bool {
                return !$package instanceof AliasPackage;
            });
            $abandonedPackages = $this->filterAbandonedPackages($canonicalPackages, $policyConfig->abandoned->getFlatIgnoreForOperation('audit'));
            if ($policyConfig->abandoned->audit === ListPolicyConfig::AUDIT_FAIL) {
                $abandonedCount = count($abandonedPackages);
            }
        }

        $filterAuditor = new FilterListAuditor();
        $filteredPackages = [];
        $filteredCount = 0;
        $activeAuditFilterLists = $policyConfig->getActiveAuditFilterLists();
        if ($filterListProviderSet !== null && count($activeAuditFilterLists) > 0) {
            $failingListNames = [];
            foreach ($activeAuditFilterLists as $name => $list) {
                if ($list->audit === ListPolicyConfig::AUDIT_FAIL) {
                    $failingListNames[$name] = true;
                }
            }

            $filterResult = $filterAuditor->collectFilterLists($packages, $filterListProviderSet, array_keys($activeAuditFilterLists), $policyConfig->ignoreUnreachable->audit);
            $unreachableRepos = array_merge($unreachableRepos, $filterResult['unreachableRepos']);
            foreach ($packages as $package) {
                $matchingEntries = $filterAuditor->getMatchingAuditEntries($package, $filterResult['filter'], $policyConfig);
                foreach ($matchingEntries as $entry) {
                    // an alias can match the same entry as the package it aliases
                    if (in_array($entry, $filteredPackages[$package->getName()] ?? [], true)) {
                        continue;
                    }
                    $filteredPackages[$package->getName()][] = $entry;

                    if (isset($failingListNames[$entry->listName])) {
                        $filteredCount++;
                    }
                }
            }
        }

        $cooldownPackages = [];
        $cooldownCount = 0;
        if ($policyConfig->cooldown->audit !== ListPolicyConfig::AUDIT_IGNORE) {
            $cooldownPackages = $this->cooldownAuditor->collect($packages, $policyConfig->cooldown);
            if ($policyConfig->cooldown->audit === ListPolicyConfig::AUDIT_FAIL) {
                $cooldownCount = count($cooldownPackages);
            }
        }

        $pinnedFailCount = $policyConfig->advisories->auditPinnedDevVersions === ListPolicyConfig::AUDIT_FAIL ? count($pinnedDevVersions) : 0;

        $auditResult = (0 < $failedAdvisoriesCount || 0 < $abandonedCount || 0 < $filteredCount || 0 < $cooldownCount || 0 < $pinnedFailCount) ? self::STATUS_FAILED : self::STATUS_OK;

        if (self::FORMAT_JSON === $format) {
            $json = [];
            // an empty list would read as "checked, nothing found"
            if ($policyConfig->advisories->audit !== ListPolicyConfig::AUDIT_IGNORE) {
                $json['advisories'] = $advisories;
            }
            if ($ignoredAdvisories !== []) {
                $json['ignored-advisories'] = $ignoredAdvisories;
            }
            if ($unreachableRepos !== []) {
                $json['unreachable-repositories'] = $unreachableRepos;
            }
            if ($pinnedDevVersions !== []) {
                $json['pinned-dev-versions'] = $pinnedDevVersions;
            }
            $json['abandoned'] = array_reduce($abandonedPackages, static function (array $carry, CompletePackageInterface $package): array {
                $carry[$package->getPrettyName()] = $package->getReplacementPackage();

                return $carry;
            }, []);
            $json['filter'] = array_map(static function (array $entries): array {
                return array_map(static function (FilterListEntry $entry): array {
                    $data = (array) $entry;
                    $data['constraint'] = $entry->constraint->getPrettyString();

                    return $data;
                }, $entries);
            }, $filteredPackages);
            $json['cooldown'] = $cooldownPackages;

            $io->write(JsonFile::encode($json));

            return $auditResult;
        }

        $errorOrWarn = !$warningOnly && $failedAdvisoriesCount > 0 ? 'error' : 'warning';
        if ($affectedPackagesCount > 0 || count($ignoredAdvisories) > 0) {
            $passes = [
                [$ignoredAdvisories, "<info>Found %d ignored security vulnerability advisor%s affecting %d package%s%s</info>"],
                [$advisories, "<$errorOrWarn>Found %d security vulnerability advisor%s affecting %d package%s%s</$errorOrWarn>"],
            ];
            foreach ($passes as [$advisoriesToOutput, $message]) {
                [$pkgCount, $totalAdvisoryCount] = $this->countAdvisories($advisoriesToOutput);
                if ($pkgCount > 0) {
                    $plurality = $totalAdvisoryCount === 1 ? 'y' : 'ies';
                    $pkgPlurality = $pkgCount === 1 ? '' : 's';
                    $punctuation = $format === 'summary' ? '.' : ':';
                    $io->write(sprintf($message, $totalAdvisoryCount, $plurality, $pkgCount, $pkgPlurality, $punctuation));
                    $this->outputAdvisories($io, $advisoriesToOutput, $format);
                }
            }

            if ($format === self::FORMAT_SUMMARY) {
                $io->write('Run "composer audit" for a full list of advisories.');
            }
        } elseif ($policyConfig->advisories->audit !== ListPolicyConfig::AUDIT_IGNORE) {
            $io->write('<info>No security vulnerability advisories found.</info>');
        }

        if (count($unreachableRepos) > 0) {
            $io->writeError('<warning>The following repositories were unreachable:</warning>');
            foreach ($unreachableRepos as $repo) {
                $io->writeError('  - ' . $repo);
            }
        }

        if (count($abandonedPackages) > 0 && $format !== self::FORMAT_SUMMARY) {
            $this->outputAbandonedPackages($io, $abandonedPackages, $format);
        }

        if (count($filteredPackages) > 0) {
            $plurality = count($filteredPackages) === 1 ? '' : 's';
            $punctuation = $format === self::FORMAT_SUMMARY ? '.' : ':';
            $style = $filteredCount > 0 ? 'error' : 'warning';

            $io->write(sprintf('<%s>Found %d package%s matching filters%s</%s>', $style, count($filteredPackages), $plurality, $punctuation, $style));
            if ($format !== self::FORMAT_SUMMARY) {
                $this->outputFilteredPackages($io, $filteredPackages, $format);
            }
        }

        if (count($cooldownPackages) > 0) {
            $plurality = count($cooldownPackages) === 1 ? '' : 's';
            $punctuation = $format === self::FORMAT_SUMMARY ? '.' : ':';
            $style = $cooldownCount > 0 ? 'error' : 'warning';

            $io->write(sprintf('<%s>Found %d package%s still in the cooldown period configured in "policy.cooldown"%s</%s>', $style, count($cooldownPackages), $plurality, $punctuation, $style));
            if ($format !== self::FORMAT_SUMMARY) {
                $this->outputCooldownPackages($io, $cooldownPackages);
            }
        }

        if (count($pinnedDevVersions) > 0) {
            $plurality = count($pinnedDevVersions) === 1 ? '' : 's';
            $punctuation = $format === self::FORMAT_SUMMARY ? '.' : ':';
            $style = $pinnedFailCount > 0 ? 'error' : 'warning';

            $io->write(sprintf('<%s>Could not verify %d pinned dev package%s against security advisories%s</%s>', $style, count($pinnedDevVersions), $plurality, $punctuation, $style));
            if ($format !== self::FORMAT_SUMMARY) {
                $this->outputPinnedDevVersions($io, $pinnedDevVersions);
            } elseif ($affectedPackagesCount === 0 && count($ignoredAdvisories) === 0) {
                $io->write('Run "composer audit" for details.');
            }
        }

        return $auditResult;
    }

    /**
     * @param array<string, array{version: string, reference: string, advisories: list<string>}> $pinnedDevVersions
     */
    private function outputPinnedDevVersions(IOInterface $io, array $pinnedDevVersions): void
    {
        foreach ($pinnedDevVersions as $name => $info) {
            $count = count($info['advisories']);
            $io->write(sprintf(
                '  - %s %s#%s: %d advisor%s (%s%s)',
                $name,
                $info['version'],
                $info['reference'],
                $count,
                $count === 1 ? 'y' : 'ies',
                implode(', ', array_slice($info['advisories'], 0, 3)),
                $count > 3 ? ', ...' : ''
            ));
        }
        $io->write('Pin a tagged release, or ignore these advisories with policy.advisories.ignore-id once reviewed.');
    }

    /**
     * Finds advisories overlapping the branch of dev packages the root pins to a commit, which the
     * version match cannot check as it treats the branch as its latest commit
     *
     * @param PackageInterface[] $packages
     * @param array<string, string> $rootReferences
     * @param array<string, array<PartialSecurityAdvisory|SecurityAdvisory>> $allAdvisories
     * @param self::FORMAT_* $format
     * @param array<string, string|null> $ignoreList
     * @param array<string, string|null> $ignoredSeverities
     * @param array<string> $unreachableRepos
     * @return array<string, array{version: string, reference: string, advisories: list<string>}>
     */
    private function collectPinnedDevVersions(RepositorySet $repoSet, PolicyConfig $policyConfig, array $packages, array $rootReferences, array $allAdvisories, string $format, array $ignoreList, array $ignoredSeverities, array &$unreachableRepos): array
    {
        $pinned = $this->getPinnedBranchConstraints($packages, $rootReferences);
        if ($pinned === []) {
            return [];
        }

        $findOverlapping = static function (array $advisoriesByName) use ($pinned, $allAdvisories): array {
            $overlapping = [];
            foreach ($pinned as $name => $info) {
                $matchedIds = array_map(static function (PartialSecurityAdvisory $advisory): string {
                    return $advisory->advisoryId;
                }, $allAdvisories[$name] ?? []);
                foreach ($advisoriesByName[$name] ?? [] as $advisory) {
                    if (!in_array($advisory->advisoryId, $matchedIds, true) && $advisory->affectedVersions->matches($info['constraint'])) {
                        $overlapping[$name][] = $advisory;
                    }
                }
            }

            return $overlapping;
        };

        $result = $repoSet->getSecurityAdvisories(array_keys($pinned), $format === self::FORMAT_SUMMARY, $policyConfig->ignoreUnreachable->audit);
        $overlapping = $findOverlapping($result['advisories']);
        // only reload full advisories when an overlapping one needs them to be filtered, so a pinned package does not cost an API request on every install
        if ($format === self::FORMAT_SUMMARY && $this->needsCompleteAdvisoryLoad($overlapping, $ignoreList, $ignoredSeverities)) {
            $result = $repoSet->getSecurityAdvisories(array_keys($overlapping), false, $policyConfig->ignoreUnreachable->audit);
            $overlapping = $findOverlapping($result['advisories']);
        }
        $unreachableRepos = array_values(array_unique(array_merge($unreachableRepos, $result['unreachableRepos'])));

        $pinnedDevVersions = [];
        foreach ($this->processAdvisories($overlapping, $ignoreList, $ignoredSeverities)['advisories'] as $name => $advisories) {
            $pinnedDevVersions[$name] = [
                'version' => $pinned[$name]['package']->getPrettyVersion(),
                'reference' => $pinned[$name]['reference'],
                'advisories' => array_values(array_unique(array_map(static function (PartialSecurityAdvisory $advisory): string {
                    return $advisory->advisoryId;
                }, $advisories))),
            ];
        }

        return $pinnedDevVersions;
    }

    /**
     * Builds the range of the numbered branch (e.g. >=5.6.0 <5.7.0-dev for 5.6.x-dev) of each dev package pinned to a commit by the root
     *
     * @param PackageInterface[] $packages
     * @param array<string, string> $rootReferences
     * @return array<string, array{package: PackageInterface, constraint: ConstraintInterface, reference: string}>
     */
    private function getPinnedBranchConstraints(array $packages, array $rootReferences): array
    {
        $pinned = [];
        foreach ($packages as $package) {
            $name = $package->getName();
            if (!isset($rootReferences[$name]) || ($package instanceof AliasPackage && $package->isRootPackageAlias()) || RepositorySet::isUnversionedBranch($package)) {
                continue;
            }
            // the pinned commit is somewhere on the branch, so a numbered branch wins over the narrower alias its HEAD declares
            if (isset($pinned[$name]) && $package instanceof AliasPackage) {
                continue;
            }

            // the lock may still hold another commit if the reference was changed without updating
            if (!str_starts_with((string) ($package->getSourceReference() ?? $package->getDistReference()), $rootReferences[$name])) {
                continue;
            }

            $parts = explode('.', Preg::replace('{-dev$}', '', $package->getVersion()));
            $branchParts = [];
            foreach ($parts as $part) {
                if ($part === '9999999') {
                    break;
                }
                $branchParts[] = (int) $part;
            }
            if ($branchParts === [] || count($branchParts) === count($parts)) {
                continue;
            }

            $upperParts = $branchParts;
            $upperParts[count($upperParts) - 1]++;

            // built as objects because parsing ">=5.6.0.0" yields a -dev lower bound, which overlaps advisories fixed in 5.6.0
            $pinned[$name] = [
                'package' => $package,
                'constraint' => new MultiConstraint([
                    new Constraint('>=', implode('.', array_pad($branchParts, 4, 0))),
                    new Constraint('<', implode('.', array_pad($upperParts, 4, 0)).'-dev'),
                ], true),
                'reference' => $rootReferences[$name],
            ];
        }

        return $pinned;
    }

    /**
     * @param array<string, array{prettyVersion: string, releaseDate: string, availableIn: string, source: string}> $cooldownPackages
     */
    private function outputCooldownPackages(IOInterface $io, array $cooldownPackages): void
    {
        foreach ($cooldownPackages as $name => $info) {
            $io->write(sprintf(
                '  - %s (%s) published %s, available in %s',
                $name,
                $info['prettyVersion'],
                $info['releaseDate'],
                $info['availableIn']
            ));
            if ($info['source'] === 'time') {
                $io->write('    The cooldown policy relied on the package-supplied time field because the repository provides no published-time.');
            }
        }
    }

    /**
     * @param array<string, array<SecurityAdvisory|PartialSecurityAdvisory>> $advisories
     * @param array<string, string|null> $ignoreList
     * @param array<string, string|null> $ignoredSeverities
     */
    public function needsCompleteAdvisoryLoad(array $advisories, array $ignoreList, array $ignoredSeverities): bool
    {
        if (\count($advisories) === 0) {
            return false;
        }

        // no partial advisories present
        if (array_all($advisories, static function (array $pkgAdvisories) {
            return array_all($pkgAdvisories, static function ($advisory): bool { return $advisory instanceof SecurityAdvisory; });
        })) {
            return false;
        }

        // partial advisories have no severity so they need to be fully loaded to be filtered by severity
        if (\count($ignoredSeverities) > 0) {
            return true;
        }

        $ignoredIds = array_keys($ignoreList);

        return array_any($ignoredIds, static function (string $id): bool {
            return !str_starts_with($id, 'PKSA-');
        });
    }

    /**
     * @param array<PackageInterface> $packages
     * @param array<string, string|null> $ignoreAbandoned
     * @return array<CompletePackageInterface>
     */
    public function filterAbandonedPackages(array $packages, array $ignoreAbandoned): array
    {
        $filter = null;
        if (\count($ignoreAbandoned) !== 0) {
            $filter = BasePackage::packageNamesToRegexp(array_keys($ignoreAbandoned));
        }

        return array_filter($packages, static function (PackageInterface $pkg) use ($filter): bool {
            return $pkg instanceof CompletePackageInterface && $pkg->isAbandoned() && ($filter === null || !Preg::isMatch($filter, $pkg->getName()));
        });
    }

    /**
     * @phpstan-param array<string, array<PartialSecurityAdvisory|SecurityAdvisory>> $allAdvisories
     * @param array<string, string|null> $ignoreList List of advisory IDs, remote IDs, CVE IDs or package names that reported but not listed as vulnerabilities.
     * @param array<string, string|null> $ignoredSeverities List of ignored severity levels
     * @phpstan-return array{advisories: array<string, array<PartialSecurityAdvisory|SecurityAdvisory>>, ignoredAdvisories: array<string, array<PartialSecurityAdvisory|SecurityAdvisory>>}
     */
    public function processAdvisories(array $allAdvisories, array $ignoreList, array $ignoredSeverities): array
    {
        if ($ignoreList === [] && $ignoredSeverities === []) {
            return ['advisories' => $allAdvisories, 'ignoredAdvisories' => []];
        }

        $advisories = [];
        $ignored = [];
        $ignoreReason = null;

        foreach ($allAdvisories as $package => $pkgAdvisories) {
            foreach ($pkgAdvisories as $advisory) {
                $isActive = true;

                if (array_key_exists($package, $ignoreList)) {
                    $isActive = false;
                    $ignoreReason = $ignoreList[$package] ?? null;
                }

                if (array_key_exists($advisory->advisoryId, $ignoreList)) {
                    $isActive = false;
                    $ignoreReason = $ignoreList[$advisory->advisoryId] ?? null;
                }

                if ($advisory instanceof SecurityAdvisory) {
                    if (is_string($advisory->severity) && array_key_exists($advisory->severity, $ignoredSeverities)) {
                        $isActive = false;
                        $ignoreReason = $ignoredSeverities[$advisory->severity] ?? $advisory->severity.' severity is ignored';
                    }

                    if (is_string($advisory->cve) && array_key_exists($advisory->cve, $ignoreList)) {
                        $isActive = false;
                        $ignoreReason = $ignoreList[$advisory->cve] ?? null;
                    }

                    foreach ($advisory->sources as $source) {
                        if (array_key_exists($source['remoteId'], $ignoreList)) {
                            $isActive = false;
                            $ignoreReason = $ignoreList[$source['remoteId']] ?? null;
                            break;
                        }
                    }
                }

                if ($isActive) {
                    $advisories[$package][] = $advisory;
                    continue;
                }

                // Partial security advisories only used in summary mode
                // and in that case we do not need to cast the object.
                if ($advisory instanceof SecurityAdvisory) {
                    $advisory = $advisory->toIgnoredAdvisory($ignoreReason);
                }

                $ignored[$package][] = $advisory;
            }
        }

        return ['advisories' => $advisories, 'ignoredAdvisories' => $ignored];
    }

    /**
     * @param array<string, array<PartialSecurityAdvisory>> $advisories
     * @return array{int, int} Count of affected packages and total count of advisories
     */
    private function countAdvisories(array $advisories): array
    {
        $count = 0;
        foreach ($advisories as $packageAdvisories) {
            $count += count($packageAdvisories);
        }

        return [count($advisories), $count];
    }

    /**
     * @param array<string, array<PartialSecurityAdvisory>> $advisories
     * @param self::FORMAT_* $format The format that will be used to output audit results.
     */
    private function outputAdvisories(IOInterface $io, array $advisories, string $format): void
    {
        switch ($format) {
            case self::FORMAT_TABLE:
                if (!($io instanceof ConsoleIO)) {
                    throw new InvalidArgumentException('Cannot use table format with ' . get_class($io));
                }
                $this->outputAdvisoriesTable($io, $advisories);

                return;
            case self::FORMAT_PLAIN:
                $this->outputAdvisoriesPlain($io, $advisories);

                return;
            case self::FORMAT_SUMMARY:

                return;
            default:
                throw new InvalidArgumentException('Invalid format "'.$format.'".');
        }
    }

    /**
     * @param array<string, array<PartialSecurityAdvisory>> $advisories
     */
    private function outputAdvisoriesTable(ConsoleIO $io, array $advisories): void
    {
        foreach ($advisories as $packageAdvisories) {
            foreach ($packageAdvisories as $advisory) {
                $fields = $this->getAdvisoryFields($advisory);
                $io->getTable()
                    ->setHorizontal()
                    ->setHeaders(array_keys($fields))
                    ->addRow(ConsoleIO::sanitize(array_values($fields)))
                    ->setColumnWidth(1, 80)
                    ->setColumnMaxWidth(1, 80)
                    ->render();
            }
        }
    }

    /**
     * @param array<string, array<PartialSecurityAdvisory>> $advisories
     */
    private function outputAdvisoriesPlain(IOInterface $io, array $advisories): void
    {
        $error = [];
        $firstAdvisory = true;
        foreach ($advisories as $packageAdvisories) {
            foreach ($packageAdvisories as $advisory) {
                if (!$firstAdvisory) {
                    $error[] = '--------';
                }
                foreach ($this->getAdvisoryFields($advisory) as $label => $value) {
                    $error[] = $label.': '.(in_array($label, ['Title', 'Affected versions'], true) ? OutputFormatter::escape($value) : $value);
                }
                $firstAdvisory = false;
            }
        }
        $io->write($error);
    }

    /**
     * A partial advisory only has the fields its repository provided, so the others are left out
     *
     * @return array<string, string>
     */
    private function getAdvisoryFields(PartialSecurityAdvisory $advisory): array
    {
        if (!$advisory instanceof SecurityAdvisory) {
            return [
                'Package' => $advisory->packageName,
                'Advisory ID' => $this->getAdvisoryId($advisory),
                'Affected versions' => $advisory->affectedVersions->getPrettyString(),
            ];
        }

        $fields = [
            'Package' => $advisory->packageName,
            'Severity' => $this->getSeverity($advisory),
            'Advisory ID' => $this->getAdvisoryId($advisory),
            'CVE' => $this->getCVE($advisory),
            'Title' => $advisory->title,
            'URL' => $this->getURL($advisory),
            'Affected versions' => $advisory->affectedVersions->getPrettyString(),
            'Reported at' => $advisory->reportedAt->format(DATE_ATOM),
        ];
        if ($advisory instanceof IgnoredSecurityAdvisory) {
            $fields['Ignore reason'] = $advisory->ignoreReason ?? 'None specified';
        }

        return $fields;
    }

    /**
     * @param array<CompletePackageInterface> $packages
     * @param self::FORMAT_PLAIN|self::FORMAT_TABLE $format
     */
    private function outputAbandonedPackages(IOInterface $io, array $packages, string $format): void
    {
        $io->write(sprintf('<error>Found %d abandoned package%s:</error>', count($packages), count($packages) > 1 ? 's' : ''));

        if ($format === self::FORMAT_PLAIN) {
            foreach ($packages as $pkg) {
                $replacement = $pkg->getReplacementPackage() !== null
                    ? 'Use '.OutputFormatter::escape($pkg->getReplacementPackage()).' instead'
                    : 'No replacement was suggested';
                $io->write(sprintf(
                    '%s is abandoned. %s.',
                    $this->getPackageNameWithLink($pkg),
                    $replacement
                ));
            }

            return;
        }

        if (!($io instanceof ConsoleIO)) {
            throw new InvalidArgumentException('Cannot use table format with ' . get_class($io));
        }

        $table = $io->getTable()
            ->setHeaders(['Abandoned Package', 'Suggested Replacement'])
            ->setColumnWidth(1, 80)
            ->setColumnMaxWidth(1, 80);

        foreach ($packages as $pkg) {
            $replacement = $pkg->getReplacementPackage() !== null ? OutputFormatter::escape($pkg->getReplacementPackage()) : 'none';
            $table->addRow(ConsoleIO::sanitize([$this->getPackageNameWithLink($pkg), $replacement]));
        }

        $table->render();
    }

    private function getPackageNameWithLink(PackageInterface $package): string
    {
        $packageUrl = PackageInfo::getViewSourceOrHomepageUrl($package);

        return $packageUrl !== null ? '<href=' . OutputFormatter::escape($packageUrl) . '>' . $package->getPrettyName() . '</>' : $package->getPrettyName();
    }

    private function getSeverity(SecurityAdvisory $advisory): string
    {
        if ($advisory->severity === null) {
            return '';
        }

        return $advisory->severity;
    }

    private function getAdvisoryId(PartialSecurityAdvisory $advisory): string
    {
        if (str_starts_with($advisory->advisoryId, 'PKSA-')) {
            return '<href=https://packagist.org/security-advisories/'.$advisory->advisoryId.'>'.$advisory->advisoryId.'</>';
        }

        return $advisory->advisoryId;
    }

    private function getCVE(SecurityAdvisory $advisory): string
    {
        if ($advisory->cve === null) {
            return 'NO CVE';
        }

        return '<href=https://www.cve.org/CVERecord?id='.$advisory->cve.'>'.$advisory->cve.'</>';
    }

    private function getURL(SecurityAdvisory $advisory): string
    {
        if ($advisory->link === null) {
            return '';
        }

        return '<href='.OutputFormatter::escape($advisory->link).'>'.OutputFormatter::escape($advisory->link).'</>';
    }

    /**
     * @param array<string, list<FilterListEntry>> $filteredPackages
     * @param self::FORMAT_PLAIN|self::FORMAT_TABLE $format
     */
    private function outputFilteredPackages(IOInterface $io, array $filteredPackages, string $format): void
    {
        if ($format === self::FORMAT_PLAIN) {
            foreach ($filteredPackages as $data) {
                foreach ($data as $entry) {
                    $parts = [
                        $entry->packageName . ' matched dependency policy "' . $entry->listName . '"',
                    ];
                    if ($entry->reason !== null) {
                        $parts[] = 'Reason: ' . $entry->reason;
                    }
                    if ($entry->url !== null) {
                        $parts[] = 'URL: ' . $entry->url;
                    }
                    if ($entry->source !== null) {
                        $parts[] = 'Source: ' . $entry->source;
                    }
                    $io->write(implode('. ', $parts) . '.');
                }
            }

            return;
        }

        if (!($io instanceof ConsoleIO)) {
            throw new InvalidArgumentException('Cannot use table format with ' . get_class($io));
        }

        $table = $io->getTable()
            ->setHeaders(['Package', 'Versions', 'List', 'URL', 'Reason', 'ID', 'Source'])
            ->setColumnMaxWidth(4, 40)
        ;

        foreach ($filteredPackages as $data) {
            foreach ($data as $entry) {
                $table->addRow(ConsoleIO::sanitize([
                    $entry->packageName,
                    $entry->constraint->getPrettyString(),
                    $entry->listName,
                    $entry->url ?? '',
                    $entry->reason ?? '',
                    $entry->id ?? '',
                    $entry->source ?? '',
                ]));
            }
        }

        $table->render();
    }
}
