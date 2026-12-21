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
