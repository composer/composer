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

namespace Composer\Test\Autoload;

use Composer\Autoload\PlatformCheckGenerator;
use Composer\Filter\PlatformRequirementFilter\PlatformRequirementFilterFactory;
use Composer\Package\Link;
use Composer\Package\RootPackage;
use Composer\Package\Version\VersionParser;
use Composer\Test\TestCase;

class PlatformCheckGeneratorTest extends TestCase
{
    /**
     * @param array<string, Link>  $requires
     * @param array<string, Link>  $provides
     * @param array<string, Link>  $replaces
     * @param bool|array<string>   $ignorePlatformReqs
     *
     * @dataProvider platformCheckProvider
     */
    public function testGeneratesPlatformCheck(array $requires, ?string $expectedFixture, array $provides = [], array $replaces = [], $ignorePlatformReqs = false): void
    {
        $package = new RootPackage('root/a', '1.0', '1.0');
        $package->setRequires($requires);

        $package->setProvides($provides);
        $package->setReplaces($replaces);

        $generator = new PlatformCheckGenerator(PlatformRequirementFilterFactory::fromBoolOrList($ignorePlatformReqs));
        $check = $generator->generate([[$package, null]], true, []);

        if (null === $expectedFixture) {
            self::assertNull($check);
        } else {
            $expected = (string) file_get_contents(__DIR__.'/Fixtures/platform/'.$expectedFixture.'.txt');
            self::assertSame(str_replace("\r\n", "\n", $expected)."\n", $check);
        }
    }

    public function testCliOnlyExtensionsAndZendOpcache(): void
    {
        $generator = new PlatformCheckGenerator(PlatformRequirementFilterFactory::ignoreNothing());
        $package = new RootPackage('root/a', '1.0', '1.0');
        $requires = [];
        $parser = new VersionParser();

        foreach (['ext-pcntl', 'ext-readline', 'ext-zend-opcache'] as $name) {
            $requires[$name] = new Link('root/a', $name, $parser->parseConstraints('*'));
        }

        $package->setRequires($requires);
        $check = $generator->generate([[$package, null]], true, []);
        self::assertNotNull($check);
        self::assertStringContainsString("!(PHP_SAPI !== 'cli' || extension_loaded('pcntl'))", $check);
        self::assertStringContainsString("!(PHP_SAPI !== 'cli' || extension_loaded('readline'))", $check);
        self::assertStringContainsString("!(extension_loaded('zend opcache'))", $check);
        self::assertNull($generator->generate([[$package, null]], 'php-only', []));
    }

    public function testHighestProductionLowerBoundWins(): void
    {
        $generator = new PlatformCheckGenerator(PlatformRequirementFilterFactory::ignoreNothing());
        $parser = new VersionParser();
        $packages = [];

        foreach (['root/a' => '>=7.0', 'prod/b' => '>=7.2.8', 'dev/c' => '>=8.4'] as $name => $constraint) {
            $package = new RootPackage($name, '1.0', '1.0');
            $package->setRequires(['php' => new Link($name, 'php', $parser->parseConstraints($constraint))]);
            $packages[] = [$package, null];
        }

        $check = $generator->generate($packages, 'php-only', ['dev/c']);
        self::assertNotNull($check);
        self::assertStringContainsString('PHP_VERSION_ID >= 70208', $check);
        self::assertNull($generator->generate($packages, false, []));
    }

    /**
     * @return array<string, mixed[]>
     */
    public static function platformCheckProvider(): array
    {
        $versionParser = new VersionParser();

        return [
            'Typical project requirements' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('^7.2')),
                    'ext-xml' => new Link('a', 'ext-xml', $versionParser->parseConstraints('*')),
                    'ext-json' => new Link('a', 'ext-json', $versionParser->parseConstraints('*')),
                ],
                'typical',
            ],
            'No PHP lower bound' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('< 8')),
                ],
                null,
            ],
            'No PHP upper bound' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('>= 7.2')),
                ],
                'no_php_upper_bound',
            ],
            'Specific PHP release version' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('^7.2.8')),
                ],
                'specific_php_release',
            ],
            'Specific 64-bit PHP version' => [
                [
                    'php-64bit' => new Link('a', 'php-64bit', $versionParser->parseConstraints('^7.2.8')),
                ],
                'specific_php_64bit_required',
            ],
            '64-bit PHP required' => [
                [
                    'php-64bit' => new Link('a', 'php-64bit', $versionParser->parseConstraints('*')),
                ],
                'php_64bit_required',
            ],
            'No PHP required' => [
                [
                    'ext-xml' => new Link('a', 'ext-xml', $versionParser->parseConstraints('*')),
                    'ext-json' => new Link('a', 'ext-json', $versionParser->parseConstraints('*')),
                ],
                'no_php_required',
            ],
            'Ignoring all platform requirements skips check completely' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('^7.2')),
                    'ext-xml' => new Link('a', 'ext-xml', $versionParser->parseConstraints('*')),
                    'ext-json' => new Link('a', 'ext-json', $versionParser->parseConstraints('*')),
                ],
                null,
                [],
                [],
                true,
            ],
            'Ignored platform requirements are not checked for' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('^7.2.8')),
                    'ext-xml' => new Link('a', 'ext-xml', $versionParser->parseConstraints('*')),
                    'ext-json' => new Link('a', 'ext-json', $versionParser->parseConstraints('*')),
                    'ext-pdo' => new Link('a', 'ext-pdo', $versionParser->parseConstraints('*')),
                ],
                'no_php_required',
                [],
                [],
                ['php', 'ext-pdo'],
            ],
            'Via wildcard ignored platform requirements are not checked for' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('^7.2.8')),
                    'ext-xml' => new Link('a', 'ext-xml', $versionParser->parseConstraints('*')),
                    'ext-json' => new Link('a', 'ext-json', $versionParser->parseConstraints('*')),
                    'ext-fileinfo' => new Link('a', 'ext-fileinfo', $versionParser->parseConstraints('*')),
                    'ext-filesystem' => new Link('a', 'ext-filesystem', $versionParser->parseConstraints('*')),
                    'ext-filter' => new Link('a', 'ext-filter', $versionParser->parseConstraints('*')),
                ],
                'no_php_required',
                [],
                [],
                ['php', 'ext-fil*'],
            ],
            'No extensions required' => [
                [
                    'php' => new Link('a', 'php', $versionParser->parseConstraints('^7.2')),
                ],
                'no_extensions_required',
            ],
            'Replaced/provided extensions are not checked for + checking case insensitivity' => [
                [
                    'ext-xml' => new Link('a', 'ext-xml', $versionParser->parseConstraints('^7.2')),
                    'ext-pdo' => new Link('a', 'ext-Pdo', $versionParser->parseConstraints('^7.2')),
                    'ext-bcmath' => new Link('a', 'ext-bcMath', $versionParser->parseConstraints('^7.2')),
                ],
                'replaced_provided_exts',
                [
                    // constraint does not satisfy all the ^7.2 requirement so we do not accept it as being replaced
                    'ext-pdo' => new Link('a', 'ext-PDO', $versionParser->parseConstraints('7.1.*')),
                    // valid replace of bcmath so no need to check for it
                    'ext-bcmath' => new Link('a', 'ext-BCMath', $versionParser->parseConstraints('^7.1')),
                ],
                [
                    // valid provide of ext-xml so no need to check for it
                    'ext-xml' => new Link('a', 'ext-XML', $versionParser->parseConstraints('*')),
                ],
            ],
        ];
    }
}
