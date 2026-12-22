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

namespace Composer\Test\Advisory;

use Composer\Advisory\PartialSecurityAdvisory;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\VersionParser;
use Composer\Test\TestCase;

final class PartialSecurityAdvisoryTest extends TestCase
{
    /**
     * @dataProvider provideAffectedVersions
     * @param array<string, bool> $versions version => whether it is affected
     */
    public function testUpperBoundsIncludeTheirPreReleases(string $affectedVersions, array $versions): void
    {
        $parser = new VersionParser();
        $advisory = PartialSecurityAdvisory::create('acme/package', ['advisoryId' => 'PKSA-test', 'affectedVersions' => $affectedVersions], $parser);

        foreach ($versions as $version => $affected) {
            self::assertSame($affected, $advisory->affectedVersions->matches(new Constraint('==', $parser->normalize((string) $version))), $version);
        }
        self::assertSame($affectedVersions, $advisory->affectedVersions->getPrettyString());
    }

    public function testNonStringAffectedVersions(): void
    {
        $parser = new VersionParser();
        $advisory = PartialSecurityAdvisory::create('acme/package', ['advisoryId' => 'PKSA-test', 'affectedVersions' => 1], $parser);

        self::assertTrue($advisory->affectedVersions->matches(new Constraint('==', $parser->normalize('1'))));
        self::assertFalse($advisory->affectedVersions->matches(new Constraint('==', $parser->normalize('2'))));
    }

    /**
     * @dataProvider provideAffectsVersions
     */
    public function testAffectsVersions(string $affectedVersions, ConstraintInterface $versions, bool $expected): void
    {
        $advisory = PartialSecurityAdvisory::create('acme/package', ['advisoryId' => 'PKSA-test', 'affectedVersions' => $affectedVersions], new VersionParser());

        self::assertSame($expected, $advisory->affectsVersions($versions));
        self::assertSame($expected, $advisory->affectedVersions->matches($versions), 'affectsVersions() must agree with matches()');
    }

    /**
     * @return iterable<string, array{string, ConstraintInterface, bool}>
     */
    public static function provideAffectsVersions(): iterable
    {
        $exact = static function (string ...$versions): ConstraintInterface {
            $parser = new VersionParser();

            return MultiConstraint::create(array_map(static function (string $version) use ($parser): Constraint {
                return new Constraint('=', $parser->normalize($version));
            }, $versions), false);
        };

        yield 'single version affected' => ['>=1.0,<1.5', $exact('1.2.0'), true];
        yield 'single version not affected' => ['>=1.0,<1.5', $exact('1.5.0'), false];
        yield 'last version of a list affected' => ['>=1.0,<1.5', $exact('2.0.0', '1.5.0', '1.4.9'), true];
        yield 'no version of a list affected' => ['>=1.0,<1.5', $exact('2.0.0', '1.5.0', '0.9.0'), false];
        yield 'list against several branches' => ['>=1.0,<1.5|>=2.0,<2.3', $exact('1.5.0', '2.2.0'), true];
        yield 'list against several branches, none affected' => ['>=1.0,<1.5|>=2.0,<2.3', $exact('1.5.0', '2.3.0', '3.0.0'), false];
        yield 'list against a single bound' => ['<1.5', $exact('1.6.0', '1.4.0'), true];
        yield 'pre-release of the fixed version in a list' => ['<2.0.0', $exact('2.0.0', '2.0.0-RC1'), true];
        yield 'branch in a list' => ['<2.0.0', $exact('dev-main', '2.1.0'), false];
        yield 'list entirely above the advisory' => ['>=1.0,<1.5', $exact('3.0.0', '2.0.0'), false];
        yield 'list entirely below the advisory' => ['>=1.0,<1.5', $exact('0.8.0', '0.9.0'), false];
        yield 'list starting at an exclusive upper bound' => ['>=1.0,<1.5', $exact('1.5.0', '1.6.0'), false];
        yield 'list starting at an inclusive upper bound' => ['>=1.0,<=1.5', $exact('1.5.0', '1.6.0'), true];
        yield 'exclusive and inclusive upper bounds on the same version' => ['<1.5|1.5.0', $exact('1.5.0', '1.6.0'), true];
        yield 'exclusive and inclusive upper bounds on the same pre-release' => ['<1.5.0-RC1|==1.5.0-RC1', $exact('1.5.0-RC1', '1.6.0'), true];
        yield 'list ending at an exclusive lower bound' => ['>1.0,<1.5', $exact('0.9.0', '1.0.0'), false];
        yield 'list ending at an inclusive lower bound' => ['>=1.0,<1.5', $exact('0.9.0', '1.0.0'), true];
        yield 'list around the advisory' => ['>=1.0,<1.5', $exact('0.9.0', '1.6.0'), false];
        yield 'branch next to versions above the advisory' => ['>=1.0,<1.5', $exact('dev-main', '2.0.0'), false];
        yield 'not equal advisory' => ['<>2.0.0', $exact('2.0.0', '2.0.1'), true];
        yield 'match all' => ['>=1.0,<1.5', new MatchAllConstraint(), true];
        yield 'range' => ['>=1.0,<1.5', (new VersionParser())->parseConstraints('^1.4'), true];
        yield 'range not affected' => ['>=1.0,<1.5', (new VersionParser())->parseConstraints('^1.6'), false];
        yield 'list of ranges' => ['>=1.0,<1.5', (new VersionParser())->parseConstraints('^1.6 || ^1.4'), true];
        yield 'list mixing versions and ranges' => ['>=1.0,<1.5', MultiConstraint::create([new Constraint('=', '2.0.0.0'), new Constraint('<', '1.2.0.0')], false), true];
    }

    /**
     * @return iterable<string, array{string, array<string, bool>}>
     */
    public static function provideAffectedVersions(): iterable
    {
        yield 'upper bound' => ['<2.0.0', ['1.9.9' => true, '2.0.0-RC1' => true, '2.0.0' => false]];
        yield 'spaced upper bound' => ['>=1.0, < 2.0', ['2.0.0-beta1' => true, '2.0.0' => false, '0.9' => false]];
        yield 'pre-releases below their release' => ['>=3.10.0-beta,<3.10.0', ['3.10.0-beta2' => true, '3.10.0-alpha1' => false, '3.10.0' => false]];
        yield 'several branches' => ['>=1.12.0-rc1,<1.12.0|>=1.0,<1.11.13', ['1.12.0-rc2' => true, '1.11.13-RC1' => true, '1.11.13' => false, '1.12.0' => false]];
        yield 'v prefix' => ['<v2.0.0', ['2.0.0-RC1' => true, '2.0.0' => false]];
        yield 'uppercase V prefix' => ['<V2.0.0', ['2.0.0-RC1' => true, '2.0.0' => false]];
        yield 'upper bound with a stability' => ['<2.0.0-beta1', ['2.0.0-alpha1' => true, '2.0.0-beta1' => false, '2.0.0-RC1' => false]];
        yield 'inclusive upper bound' => ['<=2.0.0', ['2.0.0-RC1' => true, '2.0.0' => true, '2.0.1' => false]];
        yield 'not equal' => ['<>2.0.0', ['2.0.0' => false, '2.0.1' => true]];
    }
}
