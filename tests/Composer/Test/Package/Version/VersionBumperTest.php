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

namespace Composer\Test\Package\Version;

use Composer\Package\Version\VersionBumper;
use Composer\Package\Package;
use Composer\Package\Version\VersionParser;
use Composer\Test\TestCase;
use Generator;

final class VersionBumperTest extends TestCase
{
    /**
     * @dataProvider provideBumpRequirementTests
     */
    public function testBumpRequirement(string $requirement, string $prettyVersion, string $expectedRequirement, ?string $branchAlias = null): void
    {
        $versionBumper = new VersionBumper();
        $versionParser = new VersionParser();

        $package = new Package('foo/bar', $versionParser->normalize($prettyVersion), $prettyVersion);

        if ($branchAlias !== null) {
            $package->setExtra(['branch-alias' => [$prettyVersion => $branchAlias]]);
        }

        $newConstraint = $versionBumper->bumpRequirement($versionParser->parseConstraints($requirement), $package);

        // assert that the recommended version is what we expect
        self::assertSame($expectedRequirement, $newConstraint);
    }

    public static function provideBumpRequirementTests(): Generator
    {
        // constraint, version, expected recommendation, [branch-alias]
        yield 'upgrade caret' => ['^1.0', '1.2.1', '^1.2.1'];
        yield 'upgrade caret with v' => ['^v1.0', '1.2.1', '^1.2.1'];
        yield 'skip trailing .0s' => ['^1.0', '1.0.0', '^1.0'];
        yield 'skip trailing .0s/2' => ['^1.2', '1.2.0', '^1.2'];
        yield 'preserve major.minor.patch format when installed minor is 0' => ['^1.0.0', '1.2.0', '^1.2.0'];
        yield 'preserve major.minor.patch format when installed minor is 1' => ['^1.0.0', '1.2.1', '^1.2.1'];
        yield 'preserve multi constraints' => ['^1.2 || ^2.3', '1.3.2', '^1.3.2 || ^2.3'];
        yield 'preserve multi constraints/2' => ['^1.2 || ^2.3', '2.4.0', '^1.2 || ^2.4'];
        yield 'preserve multi constraints/3' => ['^1.2 || ^2.3 || ^2', '2.4.0', '^1.2 || ^2.4 || ^2.4'];
        yield 'preserve multi constraints/4' => ['^1.2 || ^2.3.3 || ^2', '2.4.0', '^1.2 || ^2.4.0 || ^2.4'];
        yield '@dev is preserved' => ['^3@dev', '3.2.x-dev', '^3.2@dev'];
        yield 'leave caret untouched if the installed dev branch would lower it' => ['^2.3', '2.x-dev', '^2.3'];
        yield 'leave caret untouched if the installed dev branch would lower it/2' => ['^2.3.4@dev', '2.3.x-dev', '^2.3.4@dev'];
        yield 'leave tilde untouched if the installed dev branch would lower it' => ['~2.3.4@dev', '2.3.x-dev', '~2.3.4@dev'];
        yield 'leave caret untouched if the installed dev branch would lower it while another part gets bumped' => ['~2.0.1 || ^2.3.4', '2.3.x-dev', '~2.3.0 || ^2.3.4'];
        yield 'leave bigger-or-eq untouched if the installed dev branch would lower it' => ['>=2.3', 'dev-main', '>=2.3', '2.x-dev'];
        yield 'non-stable versions abort upgrades' => ['~2', '2.1-beta.1', '~2'];
        yield 'dev reqs are skipped' => ['dev-main', 'dev-foo', 'dev-main'];
        yield 'dev version does not upgrade' => ['^3.2', 'dev-main', '^3.2'];
        yield 'upgrade dev version if aliased' => ['^3.2', 'dev-main', '^3.3', '3.3.x-dev'];
        yield 'upgrade major wildcard to caret' => ['2.*', '2.4.0', '^2.4'];
        yield 'upgrade major wildcard to caret with v' => ['v2.*', '2.4.0', '^2.4'];
        yield 'upgrade major wildcard as x to caret' => ['2.x', '2.4.0', '^2.4'];
        yield 'upgrade major wildcard as x to caret/2' => ['2.x.x', '2.4.0', '^2.4.0'];
        yield 'leave minor wildcard alone' => ['2.4.*', '2.4.3', '2.4.*'];
        yield 'leave patch wildcard alone' => ['2.4.3.*', '2.4.3.2', '2.4.3.*'];
        yield 'leave single tilde alone' => ['~2', '2.4.3', '~2'];
        yield 'upgrade tilde to caret when compatible' => ['~2.2', '2.4.3', '^2.4.3'];
        yield 'upgrade patch-only-tilde, longer version' => ['~2.2.3', '2.2.6.2', '~2.2.6'];
        yield 'upgrade patch-only-tilde' => ['~2.2.3', '2.2.6', '~2.2.6'];
        yield 'upgrade patch-only-tilde, also .0s' => ['~2.0.0', '2.0.0', '~2.0.0'];
        yield 'upgrade patch-only-tilde - with year based versions' => ['~2025.1.561', '2025.1.583', '~2025.1.583'];
        yield 'upgrade 4 bits tilde' => ['~2.2.3.1', '2.2.4', '~2.2.4.0'];
        yield 'upgrade 4 bits tilde/2' => ['~2.2.3.1', '2.2.4.0', '~2.2.4.0'];
        yield 'upgrade 4 bits tilde/3' => ['~2.2.3.1', '2.2.4.5', '~2.2.4.5'];
        yield 'upgrade bigger-or-eq to latest' => ['>=3.0', '3.4.5', '>=3.4.5'];
        yield 'upgrade bigger-or-eq to latest with v' => ['>=v3.0', '3.4.5', '>=3.4.5'];
        yield 'upgrade bigger-or-eq with a multi-digit major' => ['>=10.0', '10.5.2', '>=10.5.2'];
        yield 'upgrade bigger-or-eq with a multi-digit major in an or-constraint' => ['^9.0 || >=10', '12.1.3', '^9.0 || >=12.1.3'];
        yield 'upgrade bigger-or-eq with a calendar version' => ['>=2025.1', '2025.3.0', '>=2025.3'];
        yield 'leave a bigger-or-eq above the installed version untouched' => ['^8.5 || >=10', '8.5.30', '^8.5.30 || >=10'];
        yield 'leave a single-digit bigger-or-eq above the installed version untouched' => ['^1.0 || >=3', '1.5.0', '^1.5 || >=3'];
        yield 'upgrade bigger-or-eq on a dev version if aliased' => ['>=3.2', 'dev-main', '>=3.3', '3.3.x-dev'];
        yield 'leave a bigger-or-eq below the installed version in another range untouched' => ['>=10.0 <11.0 || >=12.0', '12.1.0', '>=10.0 <11.0 || >=12.1'];
        yield 'leave a single-digit bigger-or-eq below the installed version in another range untouched' => ['>=2.0 <3.0 || >=5.0', '5.1.0', '>=2.0 <3.0 || >=5.1'];
        yield 'upgrade bigger-or-eq with a multi-digit major and an upper bound' => ['>=10.0 <11', '10.5.2', '>=10.5.2 <11'];
        yield 'upgrade bigger-or-eq with a multi-digit major and a comma upper bound' => ['>=10.0,<11', '10.5.2', '>=10.5.2,<11'];
        yield 'upgrade bigger-or-eq with a multi-digit major and a stability flag' => ['>=10.0@dev', '10.5.2', '>=10.5.2@dev'];
        yield 'upgrade caret and leave a bigger-or-eq above the installed version untouched' => ['^10.0 || >=11', '10.5.0', '^10.5 || >=11'];
        yield 'upgrade bigger-or-eq in a single-pipe or-constraint' => ['>=10.0 <11|>=12', '12.1.0', '>=10.0 <11|>=12.1'];
        yield 'leave bigger-than untouched' => ['>2.2.3', '2.2.6', '>2.2.3'];
        yield 'skip pre-stable releases' => ['^0.3 || ^0.4', '0.4.3', '^0.3 || ^0.4.3'];
        yield 'leave caret on 0.0 untouched as ^0.0.x would lower the upper bound' => ['^0.0', '0.0.5', '^0.0'];
        yield 'leave wildcard on 0.0 untouched as ^0.0.x would lower the upper bound' => ['0.0.*', '0.0.5', '0.0.*'];
        yield 'upgrade tilde on 0.0' => ['~0.0.3', '0.0.5', '~0.0.5'];
        yield 'upgrade full wildcard to bigger-or-eq' => ['*', '1.2.3', '>=1.2.3'];
    }
}
