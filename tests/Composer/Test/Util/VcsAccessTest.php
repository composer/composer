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

namespace Composer\Test\Util;

use Composer\Config;
use Composer\IO\BufferIO;
use Composer\Repository\Vcs\GitDriver;
use Composer\Repository\Vcs\GitHubDriver;
use Composer\Repository\Vcs\HgDriver;
use Composer\Test\TestCase;
use Composer\Util\VcsAccess;

class VcsAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->resetWarnings();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->resetWarnings();
    }

    public function testDefaults(): void
    {
        $config = new Config(false);

        self::assertSame(['git' => true], $config->get('allow-vcs'));
        foreach (['git', 'hg', 'svn', 'fossil', 'perforce'] as $type) {
            self::assertTrue(VcsAccess::isAllowed($config, $type), $type);
        }
    }

    public function testConfigSourcesAreMergedOverDefaults(): void
    {
        $config = new Config(false);
        $config->merge(['config' => ['allow-vcs' => ['hg' => true, 'svn' => true]]]);
        $config->merge(['config' => ['allow-vcs' => ['svn' => false, 'git' => false]]]);

        self::assertSame(['git' => false, 'hg' => true, 'svn' => false], $config->get('allow-vcs'));
        self::assertFalse(VcsAccess::isAllowed($config, 'git'));
        self::assertTrue(VcsAccess::isAllowed($config, 'hg'));
        self::assertFalse(VcsAccess::isAllowed($config, 'svn'));
    }

    public function testInvalidValuesDisable(): void
    {
        $config = new Config(false);
        $config->merge(['config' => ['allow-vcs' => ['hg' => 'false', 'svn' => null, 'fossil' => 1]]]);

        foreach (['hg', 'svn', 'fossil'] as $type) {
            self::assertFalse(VcsAccess::isAllowed($config, $type), $type);
        }
    }

    public function testInvalidConfigIsIgnored(): void
    {
        $config = new Config(false);
        $config->merge(['config' => ['allow-vcs' => false]]);

        self::assertSame(['git' => true], $config->get('allow-vcs'));
    }

    public function testAssertAllowedThrowsWhenDisabled(): void
    {
        $config = new Config(false);
        $config->merge(['config' => ['allow-vcs' => ['hg' => false]]]);

        self::expectException(\RuntimeException::class);
        self::expectExceptionMessage('The use of hg is disabled by the allow-vcs config option');
        VcsAccess::assertAllowed(new BufferIO(), $config, 'hg');
    }

    public function testWarnsOnceWhenNotEnabledExplicitly(): void
    {
        $config = new Config(false);
        $io = new BufferIO();

        VcsAccess::assertAllowed($io, $config, 'git');
        self::assertSame('', $io->getOutput());

        VcsAccess::assertAllowed($io, $config, 'hg');
        VcsAccess::assertAllowed($io, $config, 'hg');
        self::assertSame(1, substr_count($io->getOutput(), 'Using hg without enabling it is deprecated'));
    }

    public function testDoesNotWarnWhenEnabledExplicitly(): void
    {
        $config = new Config(false);
        $config->merge(['config' => ['allow-vcs' => ['hg' => true]]]);
        $io = new BufferIO();

        VcsAccess::assertAllowed($io, $config, 'hg');
        self::assertSame('', $io->getOutput());
    }

    public function testGetDriverType(): void
    {
        self::assertSame('git', VcsAccess::getDriverType(GitDriver::class));
        self::assertSame('hg', VcsAccess::getDriverType(HgDriver::class));
        self::assertNull(VcsAccess::getDriverType(GitHubDriver::class));
    }

    private function resetWarnings(): void
    {
        $refl = new \ReflectionProperty(VcsAccess::class, 'warned');
        if (\PHP_VERSION_ID < 80100) {
            $refl->setAccessible(true);
        }
        $refl->setValue(null, []);
    }
}
