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

namespace Composer\Test\Command;

use Composer\Exception\SecurityException;
use Composer\Test\TestCase;
use Composer\Util\Platform;
use Generator;

final class ReinstallCommandTest extends TestCase
{
    public function tearDown(): void
    {
        parent::tearDown();
        Platform::clearEnv('COMPOSER_TEST_PRE_AUTOLOAD_DUMP');
        Platform::clearEnv('COMPOSER_TEST_POST_AUTOLOAD_DUMP');
        Platform::clearEnv('COMPOSER_DEV_MODE');
    }

    /**
     * @dataProvider caseProvider
     * @param array<mixed> $options
     */
    public function testReinstallCommand(array $options, string $expected): void
    {
        $this->initTempComposer([
            'require' => [
                'root/req' => '1.*',
            ],
            'require-dev' => [
                'root/anotherreq' => '2.*',
                'root/anotherreq2' => '2.*',
                'root/lala' => '2.*',
            ],
        ]);

        $rootReqPackage = self::getPackage('root/req');
        $anotherReqPackage = self::getPackage('root/anotherreq');
        $anotherReqPackage2 = self::getPackage('root/anotherreq2');
        $anotherReqPackage3 = self::getPackage('root/lala');
        $rootReqPackage->setType('metapackage');
        $anotherReqPackage->setType('metapackage');
        $anotherReqPackage2->setType('metapackage');
        $anotherReqPackage3->setType('metapackage');

        $this->createComposerLock([$rootReqPackage], [$anotherReqPackage, $anotherReqPackage2, $anotherReqPackage3]);
        $this->createInstalledJson([$rootReqPackage], [$anotherReqPackage, $anotherReqPackage2, $anotherReqPackage3]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge([
            'command' => 'reinstall',
            '--no-progress' => true,
            '--no-plugins' => true,
        ], $options));

        self::assertSame($expected, trim($appTester->getDisplay(true)));
    }

    public function testReinstallAbortsOnInvalidInstalledPackageName(): void
    {
        $this->initTempComposer();

        $package = self::getPackage('root/../../evil');
        $package->setType('metapackage');
        $this->createInstalledJson([$package]);

        self::expectException(SecurityException::class);
        self::expectExceptionMessage('root/../../evil is invalid');

        $this->getApplicationTester()->run([
            'command' => 'reinstall',
            '--no-progress' => true,
            '--no-plugins' => true,
            'packages' => ['root/*'],
        ]);
    }

    /**
     * @dataProvider autoloadDumpEventsProvider
     * @param array<mixed> $options
     */
    public function testReinstallDispatchesAutoloadDumpEvents(array $options, string $expected): void
    {
        $this->initTempComposer([
            'require' => [
                'root/req' => '1.*',
            ],
            'scripts' => [
                'pre-autoload-dump' => '@putenv COMPOSER_TEST_PRE_AUTOLOAD_DUMP=1',
                'post-autoload-dump' => '@putenv COMPOSER_TEST_POST_AUTOLOAD_DUMP=1',
            ],
        ]);

        $package = self::getPackage('root/req');
        $package->setType('metapackage');

        $this->createComposerLock([$package]);
        $this->createInstalledJson([$package]);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge([
            'command' => 'reinstall',
            '--no-progress' => true,
            '--no-plugins' => true,
            'packages' => ['root/req'],
        ], $options));

        $appTester->assertCommandIsSuccessful();
        self::assertSame($expected, trim($appTester->getDisplay(true)));
    }

    public function autoloadDumpEventsProvider(): Generator
    {
        yield 'scripts run around the autoloader dump' => [
            [],
'- Removing root/req (1.0.0)
  - Installing root/req (1.0.0)
> @putenv COMPOSER_TEST_PRE_AUTOLOAD_DUMP=1
> @putenv COMPOSER_TEST_POST_AUTOLOAD_DUMP=1',
        ];

        yield 'scripts do not run with --no-scripts' => [
            ['--no-scripts' => true],
'- Removing root/req (1.0.0)
  - Installing root/req (1.0.0)',
        ];

        yield 'scripts do not run with --no-autoloader' => [
            ['--no-autoloader' => true],
'- Removing root/req (1.0.0)
  - Installing root/req (1.0.0)',
        ];
    }

    public function caseProvider(): Generator
    {
        yield 'reinstall each package once when patterns overlap' => [
            ['packages' => ['root/anotherreq*', 'root/anotherreq']],
'- Removing root/anotherreq2 (1.0.0)
  - Removing root/anotherreq (1.0.0)
  - Installing root/anotherreq (1.0.0)
  - Installing root/anotherreq2 (1.0.0)',
        ];

        yield 'reinstall a package by name' => [
            ['packages' => ['root/req', 'root/anotherreq*']],
'- Removing root/req (1.0.0)
  - Removing root/anotherreq2 (1.0.0)
  - Removing root/anotherreq (1.0.0)
  - Installing root/anotherreq (1.0.0)
  - Installing root/anotherreq2 (1.0.0)
  - Installing root/req (1.0.0)',
        ];

        yield 'reinstall packages by type' => [
            ['--type' => ['metapackage']],
'- Removing root/req (1.0.0)
  - Removing root/lala (1.0.0)
  - Removing root/anotherreq2 (1.0.0)
  - Removing root/anotherreq (1.0.0)
  - Installing root/anotherreq (1.0.0)
  - Installing root/anotherreq2 (1.0.0)
  - Installing root/lala (1.0.0)
  - Installing root/req (1.0.0)',
        ];

        yield 'reinstall a package that is not installed' => [
            ['packages' => ['root/unknownreq']],
            '<warning>Pattern "root/unknownreq" does not match any currently installed packages.</warning>
<warning>Found no packages to reinstall, aborting.</warning>',
        ];
    }
}
