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

use Composer\Autoload\ClassLoader;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Tests the Composer\Autoload\ClassLoader class.
 */
final class ClassLoaderTest extends TestCase
{
    /** @var string|null */
    private $tmpDir;

    protected function tearDown(): void
    {
        parent::tearDown();
        if (null !== $this->tmpDir) {
            (new Filesystem())->removeDirectory($this->tmpDir);
            $this->tmpDir = null;
        }
    }

    /**
     * Tests regular PSR-0 and PSR-4 class loading.
     *
     * @dataProvider getLoadClassTests
     *
     * @param string $class The fully-qualified class name to test, without preceding namespace separator.
     */
    public function testLoadClass(string $class): void
    {
        $loader = new ClassLoader();
        $loader->add('Namespaced\\', __DIR__ . '/Fixtures');
        $loader->add('Pearlike_', __DIR__ . '/Fixtures');
        $loader->addPsr4('ShinyVendor\\ShinyPackage\\', __DIR__ . '/Fixtures');
        $loader->loadClass($class);
        self::assertTrue(class_exists($class, false), "->loadClass() loads '$class'");
    }

    /**
     * Provides arguments for ->testLoadClass().
     *
     * @return array<array<string>> Array of parameter sets to test with.
     */
    public static function getLoadClassTests(): array
    {
        return [
            ['Namespaced\\Foo'],
            ['Pearlike_Foo'],
            ['ShinyVendor\\ShinyPackage\\SubNamespace\\Foo'],
        ];
    }

    /**
     * getPrefixes method should return empty array if ClassLoader does not have any psr-0 configuration
     */
    public function testGetPrefixesWithNoPSR0Configuration(): void
    {
        $loader = new ClassLoader();
        self::assertEmpty($loader->getPrefixes());
    }

    public function testSerializability(): void
    {
        $loader = new ClassLoader();
        $loader->add('Pearlike_', __DIR__ . '/Fixtures');
        $loader->add('', __DIR__ . '/FALLBACK');
        $loader->addPsr4('ShinyVendor\\ShinyPackage\\', __DIR__ . '/Fixtures');
        $loader->addPsr4('', __DIR__ . '/FALLBACKPSR4');
        $loader->addClassMap(['A' => '', 'B' => 'path']);
        $loader->setApcuPrefix('prefix');
        $loader->setClassMapAuthoritative(true);
        $loader->setUseIncludePath(true);

        $loader2 = unserialize(serialize($loader));
        self::assertInstanceOf(ClassLoader::class, $loader2);
        self::assertSame($loader->getApcuPrefix(), $loader2->getApcuPrefix());
        self::assertSame($loader->getClassMap(), $loader2->getClassMap());
        self::assertSame($loader->getFallbackDirs(), $loader2->getFallbackDirs());
        self::assertSame($loader->getFallbackDirsPsr4(), $loader2->getFallbackDirsPsr4());
        self::assertSame($loader->getPrefixes(), $loader2->getPrefixes());
        self::assertSame($loader->getPrefixesPsr4(), $loader2->getPrefixesPsr4());
        self::assertSame($loader->getUseIncludePath(), $loader2->getUseIncludePath());
    }
    /**
     * @dataProvider provideAuthoritativeClassMapScripts
     */
    public function testAuthoritativeClassMapRegistration(string $code, string $expected): void
    {
        $this->tmpDir = self::getUniqueTmpDirectory();
        foreach (['A', 'B'] as $class) {
            file_put_contents($this->tmpDir.'/'.$class.'.php', '<?php class '.$class.' {}');
        }

        // Use a fresh process as the ClassLoader loaded here is the one which loaded PHPUnit, not the one from src/
        $script = '<?php
require '.var_export(dirname(__DIR__, 4).'/src/Composer/Autoload/ClassLoader.php', true).';
function order($loader) {
    return implode(",", array_map(function ($fn) use ($loader) {
        return $fn === "other" ? "other" : ($fn instanceof Closure ? "closure" : ($fn === [$loader, "loadClass"] ? "loadClass" : "unknown"));
    }, spl_autoload_functions()));
}
function other($class) {}
spl_autoload_register("other");
$loader = new Composer\Autoload\ClassLoader();
$loader->addClassMap(["A" => __DIR__."/A.php"]);
$loader->setClassMapAuthoritative(true);
'.$code;
        file_put_contents($this->tmpDir.'/check.php', $script);
        $process = new Process([PHP_BINARY, '-n', $this->tmpDir.'/check.php']);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertSame($expected, $process->getOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAuthoritativeClassMapScripts(): iterable
    {
        yield 'a closure is registered' => [
            '$loader->register(true);
            echo order($loader), "|", var_export(class_exists("A"), true), "|", var_export(class_exists("B"), true);',
            'closure,other|true|false',
        ];
        yield 'included files have no $this and only see copies of the variables' => [
            'file_put_contents(__DIR__."/A.php", \'<?php echo isset($this) ? "this" : implode(",", array_keys(get_defined_vars())); $classMap = []; class A {}\');
            $loader->addClassMap(["B" => __DIR__."/B.php"]);
            $loader->register(true);
            class_exists("A");
            echo "|", var_export(class_exists("B"), true);',
            'class,classMap|true',
        ];
        yield 'class map changes after registration are picked up, keeping the first position' => [
            '$loader->register(true);
            $loader->addClassMap(["B" => __DIR__."/B.php"]);
            echo order($loader), "|", var_export(class_exists("B"), true);',
            'closure,other|true',
        ];
        yield 'class map changes after registration are picked up, keeping the last position' => [
            '$loader->register();
            $loader->addClassMap(["B" => __DIR__."/B.php"]);
            echo order($loader), "|", var_export(class_exists("B"), true);',
            'other,closure|true',
        ];
        yield 'disabling the authoritative class map goes back to loadClass' => [
            '$loader->register(true);
            $loader->addPsr4("", __DIR__);
            echo var_export(class_exists("B"), true), "|";
            $loader->setClassMapAuthoritative(false);
            echo order($loader), "|", var_export(class_exists("B"), true);',
            'false|loadClass,other|true',
        ];
        yield 'unregistering removes the closure' => [
            '$loader->register(true);
            $loader->unregister();
            echo order($loader), "|", var_export(class_exists("A"), true);',
            'other|false',
        ];
        yield 'a registered loader can be serialized' => [
            '$loader->register(true);
            echo get_class(unserialize(serialize($loader)));',
            'Composer\Autoload\ClassLoader',
        ];
        yield 'a non-authoritative loader registers loadClass' => [
            '$loader->setClassMapAuthoritative(false);
            $loader->register(true);
            echo order($loader), "|", var_export(class_exists("A"), true);',
            'loadClass,other|true',
        ];
    }
}
