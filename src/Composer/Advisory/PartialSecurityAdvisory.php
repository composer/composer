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

use Composer\Pcre\Preg;
use Composer\Semver\CompilingMatcher;
use Composer\Semver\Constraint\Bound;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\VersionParser;
use JsonSerializable;

class PartialSecurityAdvisory implements JsonSerializable
{
    /**
     * @var string
     * @readonly
     */
    public $advisoryId;

    /**
     * @var string
     * @readonly
     */
    public $packageName;

    /**
     * @var ConstraintInterface
     * @readonly
     */
    public $affectedVersions;

    /**
     * @param array<mixed> $data
     * @return SecurityAdvisory|PartialSecurityAdvisory
     */
    public static function create(string $packageName, array $data, VersionParser $parser): self
    {
        // repositories may serve non-string values, which parseConstraints() used to cast
        $affectedVersions = (string) $data['affectedVersions'];
        try {
            $constraint = $parser->parseConstraints(self::includePreReleases($affectedVersions));
            $constraint->setPrettyString($affectedVersions);
        } catch (\UnexpectedValueException $e) {
            // try to keep only the essential part of the constraint to turn invalid ones like <=3.20-test2 into <=3.20 which is better than nothing
            try {
                $affectedVersion = Preg::replace('{(^[>=<^~]*[\d.]+).*}', '$1', $affectedVersions);
                $constraint = $parser->parseConstraints($affectedVersion);
            } catch (\UnexpectedValueException $e) {
                $constraint = new Constraint('==', '0.0.0-invalid-version');
            }
        }

        if (isset($data['title'], $data['sources'], $data['reportedAt'])) {
            return new SecurityAdvisory($packageName, $data['advisoryId'], $constraint, $data['title'], $data['sources'], new \DateTimeImmutable($data['reportedAt'], new \DateTimeZone('UTC')), $data['cve'] ?? null, $data['link'] ?? null, $data['severity'] ?? null);
        }

        return new self($packageName, $data['advisoryId'], $constraint);
    }

    /**
     * Advisories follow semver, where "<2.0.0" includes the pre-releases of 2.0.0, while Composer
     * reads it as "<2.0.0-dev". An upper bound without a stability is read as "<2.0.0-stable" instead.
     */
    private static function includePreReleases(string $affectedVersions): string
    {
        return Preg::replace('{(?<![<>=!])<\s*(v?\d+(?:\.\d+)*)(?![\w.@+*-])}i', '<$1-stable', $affectedVersions);
    }

    public function __construct(string $packageName, string $advisoryId, ConstraintInterface $affectedVersions)
    {
        $this->advisoryId = $advisoryId;
        $this->packageName = $packageName;
        $this->affectedVersions = $affectedVersions;
    }

    /**
     * Checks whether any of the versions matched by the given constraint is affected by this advisory
     *
     * @internal
     */
    public function affectsVersions(ConstraintInterface $versions): bool
    {
        // an advisory lying entirely below or above the given versions needs no further checks
        if (
            self::isBelow($this->affectedVersions->getUpperBound(), $versions->getLowerBound())
            || self::isBelow($versions->getUpperBound(), $this->affectedVersions->getLowerBound())
        ) {
            return false;
        }

        // A list of exact versions is checked one version at a time with the compiled matcher. matches() would
        // compare every part of both constraints, and SecurityAdvisoryPoolFilter reuses the cached results.
        if ($versions instanceof MultiConstraint && $versions->isDisjunctive()) {
            foreach ($versions->getConstraints() as $version) {
                if (!$version instanceof Constraint || $version->getOperator() !== '==') {
                    return $this->affectedVersions->matches($versions);
                }

                if (CompilingMatcher::match($this->affectedVersions, Constraint::OP_EQ, $version->getVersion())) {
                    return true;
                }
            }

            return false;
        }

        return $this->affectedVersions->matches($versions);
    }

    private static function isBelow(Bound $upper, Bound $lower): bool
    {
        $order = version_compare($upper->getVersion(), $lower->getVersion());

        return $order < 0 || ($order === 0 && !($upper->isInclusive() && $lower->isInclusive()));
    }

    /**
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        $data = (array) $this;
        $data['affectedVersions'] = $data['affectedVersions']->getPrettyString();

        return $data;
    }
}
