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

use Composer\Test\TestCase;
use RuntimeException;
use Seld\JsonLint\ParsingException;

final class ConfigCommandTest extends TestCase
{
    public function testListIncludesArrayValuedDefaults(): void
    {
        $this->initTempComposer();
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', '--list' => true]);

        $appTester->assertCommandIsSuccessful();
        self::assertStringContainsString('[use-include-path] false', $appTester->getDisplay(true));
        self::assertStringContainsString('[github-protocols] [https, ssh]', $appTester->getDisplay(true));
    }

    /**
     * @dataProvider provideConfigUpdates
     * @param array<mixed> $before
     * @param array<mixed> $command
     * @param array<mixed> $expected
     */
    public function testConfigUpdates(array $before, array $command, array $expected): void
    {
        $this->initTempComposer($before);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'config'], $command));

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());

        self::assertSame($expected, json_decode((string) file_get_contents('composer.json'), true));
    }

    /**
     * @dataProvider provideExtraJsonUpdates
     */
    public function testConfigExtraJsonKeepsEmptyObjects(string $extra, string $key, string $value, bool $merge, string $expected): void
    {
        $this->initTempComposer();
        file_put_contents('composer.json', '{"extra": '.$extra.'}');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => $key, 'setting-value' => [$value], '--json' => true, '--merge' => $merge]);

        $appTester->assertCommandIsSuccessful($appTester->getDisplay());

        self::assertSame('{"extra":'.$expected.'}', json_encode(json_decode((string) file_get_contents('composer.json'))));
    }

    /**
     * @testWith ["{\"foo\":{\"a\":1}}", "{\"\\u0000b\":1}"]
     *           ["{\"foo\":{\"a\":1,\"\\u0000b\":1}}", "{\"c\":1}"]
     */
    public function testConfigExtraJsonWithInvalidPropertyName(string $extra, string $value): void
    {
        $this->initTempComposer();
        $contents = '{"extra": '.$extra.'}';
        file_put_contents('composer.json', $contents);

        try {
            $this->getApplicationTester()->run(['command' => 'config', 'setting-key' => 'extra.foo', 'setting-value' => [$value], '--json' => true, '--merge' => true]);
            self::fail('Expected an exception');
        } catch (\RuntimeException|ParsingException $e) {
            // newer versions of seld/jsonlint reject such a key when composer.json is read
            self::assertStringContainsString('The decoded property name is invalid', $e->getMessage());
        }

        self::assertSame($contents, file_get_contents('composer.json'));
    }

    public static function provideExtraJsonUpdates(): \Generator
    {
        yield 'set empty object' => ['{}', 'extra.foo', '{}', false, '{"foo":{}}'];
        yield 'set empty list' => ['{}', 'extra.foo', '[]', false, '{"foo":[]}'];
        yield 'set nested empty object' => ['{"foo":{"a":1}}', 'extra.foo.bar', '{"b":{},"c":[]}', false, '{"foo":{"a":1,"bar":{"b":{},"c":[]}}}'];
        yield 'set when composer.json has to be rewritten' => ['{"\u0066oo":1}', 'extra.foo', '{"b":{}}', false, '{"foo":{"b":{}}}'];
        yield 'merge keeps nested empty object' => ['{"foo":{"a":{},"b":[]}}', 'extra.foo', '{"c":1}', true, '{"foo":{"c":1,"a":{},"b":[]}}'];
        yield 'merge into empty object' => ['{"foo":{}}', 'extra.foo', '{"a":{}}', true, '{"foo":{"a":{}}}'];
        yield 'merge empty object into empty object' => ['{"foo":{}}', 'extra.foo', '{}', true, '{"foo":{}}'];
        yield 'merge empty object into object' => ['{"foo":{"a":1}}', 'extra.foo', '{}', true, '{"foo":{"a":1}}'];
        yield 'merge list into empty object' => ['{"foo":{}}', 'extra.foo', '["a"]', true, '{"foo":["a"]}'];
        yield 'merge lists of objects' => ['{"foo":[{}]}', 'extra.foo', '[{"a":{}}]', true, '{"foo":[{},{"a":{}}]}'];
        yield 'merge objects with numeric keys' => ['{"foo":{"0":"x"}}', 'extra.foo', '{"0":"y"}', true, '{"foo":{"0":"y"}}'];
        yield 'merge object with numeric keys into list' => ['{"foo":["x"]}', 'extra.foo', '{"0":"y"}', true, '{"foo":["x","y"]}'];
        yield 'merge list into object with numeric keys' => ['{"foo":{"0":"x"}}', 'extra.foo', '["y"]', true, '{"foo":["x","y"]}'];
        yield 'merge object with numeric keys into empty list' => ['{"foo":[]}', 'extra.foo', '{"0":"x"}', true, '{"foo":["x"]}'];
        yield 'merge empty list into object with numeric keys' => ['{"foo":{"0":"x"}}', 'extra.foo', '[]', true, '{"foo":["x"]}'];
        yield 'merge into missing key' => ['{}', 'extra.foo', '{"a":{}}', true, '{"foo":{"a":{}}}'];
    }

    public static function provideConfigUpdates(): \Generator
    {
        yield 'set scripts' => [
            [],
            ['setting-key' => 'scripts.test', 'setting-value' => ['foo bar']],
            ['scripts' => ['test' => 'foo bar']],
        ];
        yield 'unset scripts' => [
            ['scripts' => ['test' => 'foo bar', 'lala' => 'baz']],
            ['setting-key' => 'scripts.lala', '--unset' => true],
            ['scripts' => ['test' => 'foo bar']],
        ];
        yield 'set single config with bool normalizer' => [
            [],
            ['setting-key' => 'use-github-api', 'setting-value' => ['1']],
            ['config' => ['use-github-api' => true]],
        ];
        yield 'set multi config' => [
            [],
            ['setting-key' => 'github-protocols', 'setting-value' => ['https', 'git']],
            ['config' => ['github-protocols' => ['https', 'git']]],
        ];
        yield 'set version' => [
            [],
            ['setting-key' => 'version', 'setting-value' => ['1.0.0']],
            ['version' => '1.0.0'],
        ];
        yield 'unset version' => [
            ['version' => '1.0.0'],
            ['setting-key' => 'version', '--unset' => true],
            [],
        ];
        yield 'unset arbitrary property' => [
            ['random-prop' => '1.0.0'],
            ['setting-key' => 'random-prop', '--unset' => true],
            [],
        ];
        yield 'set preferred-install' => [
            [],
            ['setting-key' => 'preferred-install.foo/*', 'setting-value' => ['source']],
            ['config' => ['preferred-install' => ['foo/*' => 'source']]],
        ];
        yield 'unset preferred-install' => [
            ['config' => ['preferred-install' => ['foo/*' => 'source']]],
            ['setting-key' => 'preferred-install.foo/*', '--unset' => true],
            ['config' => ['preferred-install' => []]],
        ];
        yield 'unset platform' => [
            ['config' => ['platform' => ['php' => '7.2.5'], 'platform-check' => false]],
            ['setting-key' => 'platform.php', '--unset' => true],
            ['config' => ['platform' => [], 'platform-check' => false]],
        ];
        yield 'set extra with merge' => [
            [],
            ['setting-key' => 'extra.patches.foo/bar', 'setting-value' => ['{"123":"value"}'], '--json' => true, '--merge' => true],
            ['extra' => ['patches' => ['foo/bar' => [123 => 'value']]]],
        ];
        yield 'combine extra with merge' => [
            ['extra' => ['patches' => ['foo/bar' => [5 => 'oldvalue']]]],
            ['setting-key' => 'extra.patches.foo/bar', 'setting-value' => ['{"123":"value"}'], '--json' => true, '--merge' => true],
            ['extra' => ['patches' => ['foo/bar' => [123 => 'value', 5 => 'oldvalue']]]],
        ];
        yield 'combine extra with list' => [
            ['extra' => ['patches' => ['foo/bar' => ['oldvalue']]]],
            ['setting-key' => 'extra.patches.foo/bar', 'setting-value' => ['{"123":"value"}'], '--json' => true, '--merge' => true],
            ['extra' => ['patches' => ['foo/bar' => [123 => 'value', 0 => 'oldvalue']]]],
        ];
        yield 'overwrite extra with merge' => [
            ['extra' => ['patches' => ['foo/bar' => [123 => 'oldvalue']]]],
            ['setting-key' => 'extra.patches.foo/bar', 'setting-value' => ['{"123":"value"}'], '--json' => true, '--merge' => true],
            ['extra' => ['patches' => ['foo/bar' => [123 => 'value']]]],
        ];
        yield 'unset autoload' => [
            ['autoload' => ['psr-4' => ['test'], 'classmap' => ['test']]],
            ['setting-key' => 'autoload.psr-4', '--unset' => true],
            ['autoload' => ['classmap' => ['test']]],
        ];
        yield 'unset autoload-dev' => [
            ['autoload-dev' => ['psr-4' => ['test'], 'classmap' => ['test']]],
            ['setting-key' => 'autoload-dev.psr-4', '--unset' => true],
            ['autoload-dev' => ['classmap' => ['test']]],
        ];
        yield 'set audit.ignore-unreachable' => [
            [],
            ['setting-key' => 'audit.ignore-unreachable', 'setting-value' => ['true']],
            ['config' => ['audit' => ['ignore-unreachable' => true]]],
        ];
        yield 'set audit.block-insecure' => [
            [],
            ['setting-key' => 'audit.block-insecure', 'setting-value' => ['false']],
            ['config' => ['audit' => ['block-insecure' => false]]],
        ];
        yield 'set audit.block-abandoned' => [
            [],
            ['setting-key' => 'audit.block-abandoned', 'setting-value' => ['true']],
            ['config' => ['audit' => ['block-abandoned' => true]]],
        ];
        yield 'unset audit.ignore-unreachable' => [
            ['config' => ['audit' => ['ignore-unreachable' => true]]],
            ['setting-key' => 'audit.ignore-unreachable', '--unset' => true],
            ['config' => ['audit' => []]],
        ];
        yield 'set audit.ignore-severity' => [
            [],
            ['setting-key' => 'audit.ignore-severity', 'setting-value' => ['low', 'medium']],
            ['config' => ['audit' => ['ignore-severity' => ['low', 'medium']]]],
        ];
        yield 'set audit.ignore as array' => [
            [],
            ['setting-key' => 'audit.ignore', 'setting-value' => ['["CVE-2024-1234","GHSA-xxxx-yyyy"]'], '--json' => true],
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234', 'GHSA-xxxx-yyyy']]]],
        ];
        yield 'set audit.ignore as object' => [
            [],
            ['setting-key' => 'audit.ignore', 'setting-value' => ['{"CVE-2024-1234":"False positive","GHSA-xxxx-yyyy":"Not applicable"}'], '--json' => true],
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234' => 'False positive', 'GHSA-xxxx-yyyy' => 'Not applicable']]]],
        ];
        yield 'merge audit.ignore array' => [
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234']]]],
            ['setting-key' => 'audit.ignore', 'setting-value' => ['["CVE-2024-5678"]'], '--json' => true, '--merge' => true],
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234', 'CVE-2024-5678']]]],
        ];
        yield 'merge audit.ignore object' => [
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234' => 'Old reason']]]],
            ['setting-key' => 'audit.ignore', 'setting-value' => ['{"CVE-2024-5678":"New advisory"}'], '--json' => true, '--merge' => true],
            ['config' => ['audit' => ['ignore' => ['CVE-2024-5678' => 'New advisory', 'CVE-2024-1234' => 'Old reason']]]],
        ];
        yield 'overwrite audit.ignore key with merge' => [
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234' => 'Old reason']]]],
            ['setting-key' => 'audit.ignore', 'setting-value' => ['{"CVE-2024-1234":"New reason"}'], '--json' => true, '--merge' => true],
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234' => 'New reason']]]],
        ];
        yield 'set audit.ignore-abandoned as array' => [
            [],
            ['setting-key' => 'audit.ignore-abandoned', 'setting-value' => ['["vendor/package1","vendor/package2"]'], '--json' => true],
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package1', 'vendor/package2']]]],
        ];
        yield 'set audit.ignore-abandoned as object' => [
            [],
            ['setting-key' => 'audit.ignore-abandoned', 'setting-value' => ['{"vendor/package1":"Still maintained","vendor/package2":"Fork available"}'], '--json' => true],
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package1' => 'Still maintained', 'vendor/package2' => 'Fork available']]]],
        ];
        yield 'merge audit.ignore-abandoned array' => [
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package1']]]],
            ['setting-key' => 'audit.ignore-abandoned', 'setting-value' => ['["vendor/package2"]'], '--json' => true, '--merge' => true],
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package1', 'vendor/package2']]]],
        ];
        yield 'merge audit.ignore-abandoned object' => [
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package1' => 'Old reason']]]],
            ['setting-key' => 'audit.ignore-abandoned', 'setting-value' => ['{"vendor/package2":"New reason"}'], '--json' => true, '--merge' => true],
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package2' => 'New reason', 'vendor/package1' => 'Old reason']]]],
        ];
        yield 'unset audit.ignore' => [
            ['config' => ['audit' => ['ignore' => ['CVE-2024-1234']]]],
            ['setting-key' => 'audit.ignore', '--unset' => true],
            ['config' => ['audit' => []]],
        ];
        yield 'unset audit.ignore-abandoned' => [
            ['config' => ['audit' => ['ignore-abandoned' => ['vendor/package1']]]],
            ['setting-key' => 'audit.ignore-abandoned', '--unset' => true],
            ['config' => ['audit' => []]],
        ];
        yield 'unset policy' => [
            ['config' => ['policy' => ['advisories' => false]]],
            ['setting-key' => 'policy', '--unset' => true],
            ['config' => []],
        ];
        yield 'set policy.advisories.block false via 0' => [
            [],
            ['setting-key' => 'policy.advisories.block', 'setting-value' => ['0']],
            ['config' => ['policy' => ['advisories' => ['block' => false]]]],
        ];
        yield 'set policy.advisories.block true via 1' => [
            [],
            ['setting-key' => 'policy.advisories.block', 'setting-value' => ['1']],
            ['config' => ['policy' => ['advisories' => ['block' => true]]]],
        ];
        yield 'set policy.advisories.audit' => [
            [],
            ['setting-key' => 'policy.advisories.audit', 'setting-value' => ['report']],
            ['config' => ['policy' => ['advisories' => ['audit' => 'report']]]],
        ];
        yield 'set policy.malware.block false' => [
            [],
            ['setting-key' => 'policy.malware.block', 'setting-value' => ['false']],
            ['config' => ['policy' => ['malware' => ['block' => false]]]],
        ];
        yield 'set policy.malware.block-scope' => [
            [],
            ['setting-key' => 'policy.malware.block-scope', 'setting-value' => ['install']],
            ['config' => ['policy' => ['malware' => ['block-scope' => 'install']]]],
        ];
        yield 'set policy.malware.audit' => [
            [],
            ['setting-key' => 'policy.malware.audit', 'setting-value' => ['ignore']],
            ['config' => ['policy' => ['malware' => ['audit' => 'ignore']]]],
        ];
        yield 'set policy.abandoned.block true' => [
            [],
            ['setting-key' => 'policy.abandoned.block', 'setting-value' => ['true']],
            ['config' => ['policy' => ['abandoned' => ['block' => true]]]],
        ];
        yield 'set policy.abandoned.audit' => [
            [],
            ['setting-key' => 'policy.abandoned.audit', 'setting-value' => ['fail']],
            ['config' => ['policy' => ['abandoned' => ['audit' => 'fail']]]],
        ];
        yield 'set policy.cooldown.period duration string' => [
            [],
            ['setting-key' => 'policy.cooldown.period', 'setting-value' => ['7 days']],
            ['config' => ['policy' => ['cooldown' => ['period' => '7 days']]]],
        ];
        yield 'set policy.cooldown.period integer seconds' => [
            [],
            ['setting-key' => 'policy.cooldown.period', 'setting-value' => ['604800']],
            ['config' => ['policy' => ['cooldown' => ['period' => 604800]]]],
        ];
        yield 'set policy.cooldown.period null disables' => [
            [],
            ['setting-key' => 'policy.cooldown.period', 'setting-value' => ['null']],
            ['config' => ['policy' => ['cooldown' => ['period' => null]]]],
        ];
        yield 'set policy.cooldown.block false' => [
            [],
            ['setting-key' => 'policy.cooldown.block', 'setting-value' => ['false']],
            ['config' => ['policy' => ['cooldown' => ['block' => false]]]],
        ];
        yield 'set policy.ignore-unreachable bool true' => [
            [],
            ['setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['true']],
            ['config' => ['policy' => ['ignore-unreachable' => true]]],
        ];
        yield 'set policy.ignore-unreachable bool false' => [
            [],
            ['setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['false']],
            ['config' => ['policy' => ['ignore-unreachable' => false]]],
        ];
        yield 'set policy.ignore-unreachable positional single enum value' => [
            [],
            ['setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['update']],
            ['config' => ['policy' => ['ignore-unreachable' => ['update']]]],
        ];
        yield 'set policy.ignore-unreachable positional multi enum values' => [
            [],
            ['setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['update', 'install']],
            ['config' => ['policy' => ['ignore-unreachable' => ['update', 'install']]]],
        ];
        yield 'set policy.ignore-unreachable via --json array form' => [
            [],
            ['setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['["update","install"]'], '--json' => true],
            ['config' => ['policy' => ['ignore-unreachable' => ['update', 'install']]]],
        ];
        yield 'set policy.advisories.block alongside existing audit setting' => [
            ['config' => ['policy' => ['advisories' => ['audit' => 'report']]]],
            ['setting-key' => 'policy.advisories.block', 'setting-value' => ['false']],
            ['config' => ['policy' => ['advisories' => ['audit' => 'report', 'block' => false]]]],
        ];
        yield 'set policy.malware.block alongside existing advisories' => [
            ['config' => ['policy' => ['advisories' => ['block' => false]]]],
            ['setting-key' => 'policy.malware.block', 'setting-value' => ['true']],
            ['config' => ['policy' => ['advisories' => ['block' => false], 'malware' => ['block' => true]]]],
        ];
        yield 'set custom policy list block' => [
            [],
            ['setting-key' => 'policy.my-list.block', 'setting-value' => ['true']],
            ['config' => ['policy' => ['my-list' => ['block' => true]]]],
        ];
        yield 'set custom policy list audit' => [
            [],
            ['setting-key' => 'policy.my-list.audit', 'setting-value' => ['report']],
            ['config' => ['policy' => ['my-list' => ['audit' => 'report']]]],
        ];
        yield 'set custom policy list block-scope' => [
            [],
            ['setting-key' => 'policy.my-list.block-scope', 'setting-value' => ['install']],
            ['config' => ['policy' => ['my-list' => ['block-scope' => 'install']]]],
        ];
        yield 'unset policy.advisories.block leaves siblings' => [
            ['config' => ['policy' => ['advisories' => ['block' => false, 'audit' => 'fail']]]],
            ['setting-key' => 'policy.advisories.block', '--unset' => true],
            ['config' => ['policy' => ['advisories' => ['audit' => 'fail']]]],
        ];
        yield 'unset policy.ignore-unreachable leaves siblings' => [
            ['config' => ['policy' => ['ignore-unreachable' => true, 'advisories' => ['block' => true]]]],
            ['setting-key' => 'policy.ignore-unreachable', '--unset' => true],
            ['config' => ['policy' => ['advisories' => ['block' => true]]]],
        ];
        yield 'unset last policy list sub-key removes the list' => [
            ['config' => ['policy' => ['advisories' => ['block' => false]]]],
            ['setting-key' => 'policy.advisories.block', '--unset' => true],
            ['config' => ['policy' => []]],
        ];
        yield 'unset last sub-key of list keeps sibling lists' => [
            ['config' => ['policy' => ['advisories' => ['block' => false], 'malware' => ['block' => true]]]],
            ['setting-key' => 'policy.advisories.block', '--unset' => true],
            ['config' => ['policy' => ['malware' => ['block' => true]]]],
        ];
        yield 'unset only policy.ignore-unreachable' => [
            ['config' => ['policy' => ['ignore-unreachable' => true]]],
            ['setting-key' => 'policy.ignore-unreachable', '--unset' => true],
            ['config' => ['policy' => []]],
        ];
        yield 'set policy.advisories.ignore as array' => [
            [],
            ['setting-key' => 'policy.advisories.ignore', 'setting-value' => ['["CVE-2024-1234"]'], '--json' => true],
            ['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-1234']]]]],
        ];
        yield 'set policy.advisories.ignore as object' => [
            [],
            ['setting-key' => 'policy.advisories.ignore', 'setting-value' => ['{"CVE-2024-1234":"False positive"}'], '--json' => true],
            ['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-1234' => 'False positive']]]]],
        ];
        yield 'merge policy.advisories.ignore array' => [
            ['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-1234']]]]],
            ['setting-key' => 'policy.advisories.ignore', 'setting-value' => ['["CVE-2024-5678"]'], '--json' => true, '--merge' => true],
            ['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-1234', 'CVE-2024-5678']]]]],
        ];
        yield 'merge policy.advisories.ignore object' => [
            ['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-1234' => 'Old reason']]]]],
            ['setting-key' => 'policy.advisories.ignore', 'setting-value' => ['{"CVE-2024-5678":"New advisory"}'], '--json' => true, '--merge' => true],
            ['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-5678' => 'New advisory', 'CVE-2024-1234' => 'Old reason']]]]],
        ];
        yield 'set policy.advisories.ignore-severity' => [
            [],
            ['setting-key' => 'policy.advisories.ignore-severity', 'setting-value' => ['low', 'medium']],
            ['config' => ['policy' => ['advisories' => ['ignore-severity' => ['low', 'medium']]]]],
        ];
        yield 'set policy.advisories.ignore-id as array' => [
            [],
            ['setting-key' => 'policy.advisories.ignore-id', 'setting-value' => ['["CVE-2024-1234","GHSA-xxxx-yyyy"]'], '--json' => true],
            ['config' => ['policy' => ['advisories' => ['ignore-id' => ['CVE-2024-1234', 'GHSA-xxxx-yyyy']]]]],
        ];
        yield 'set policy.malware.ignore as array' => [
            [],
            ['setting-key' => 'policy.malware.ignore', 'setting-value' => ['["vendor/pkg"]'], '--json' => true],
            ['config' => ['policy' => ['malware' => ['ignore' => ['vendor/pkg']]]]],
        ];
        yield 'set policy.malware.ignore-source' => [
            [],
            ['setting-key' => 'policy.malware.ignore-source', 'setting-value' => ['source-a', 'source-b']],
            ['config' => ['policy' => ['malware' => ['ignore-source' => ['source-a', 'source-b']]]]],
        ];
        yield 'set policy.abandoned.ignore as array' => [
            [],
            ['setting-key' => 'policy.abandoned.ignore', 'setting-value' => ['["vendor/pkg"]'], '--json' => true],
            ['config' => ['policy' => ['abandoned' => ['ignore' => ['vendor/pkg']]]]],
        ];
        yield 'set policy.ignore-unreachable as array via json' => [
            [],
            ['setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['["install","update"]'], '--json' => true],
            ['config' => ['policy' => ['ignore-unreachable' => ['install', 'update']]]],
        ];
        yield 'set custom policy list ignore' => [
            [],
            ['setting-key' => 'policy.my-list.ignore', 'setting-value' => ['["vendor/pkg"]'], '--json' => true],
            ['config' => ['policy' => ['my-list' => ['ignore' => ['vendor/pkg']]]]],
        ];
        yield 'set policy.malware false disables whole list' => [
            [],
            ['setting-key' => 'policy.malware', 'setting-value' => ['false']],
            ['config' => ['policy' => ['malware' => false]]],
        ];
        yield 'set policy.advisories true via 1 enables whole list' => [
            [],
            ['setting-key' => 'policy.advisories', 'setting-value' => ['1']],
            ['config' => ['policy' => ['advisories' => true]]],
        ];
        yield 'set policy.abandoned false' => [
            [],
            ['setting-key' => 'policy.abandoned', 'setting-value' => ['false']],
            ['config' => ['policy' => ['abandoned' => false]]],
        ];
        yield 'set policy.<list> false overwrites existing object' => [
            ['config' => ['policy' => ['malware' => ['block' => true, 'audit' => 'fail']]]],
            ['setting-key' => 'policy.malware', 'setting-value' => ['false']],
            ['config' => ['policy' => ['malware' => false]]],
        ];
        yield 'set policy.<builtin> false preserves sibling lists' => [
            [
                'config' => [
                    'policy' => [
                        'advisories' => ['block' => true, 'audit' => 'fail'],
                        'malware' => ['block' => true],
                        'ignore-unreachable' => true,
                    ]
                ],
            ],
            ['setting-key' => 'policy.advisories', 'setting-value' => ['false']],
            [
                'config' => [
                    'policy' => [
                        'advisories' => false,
                        'malware' => ['block' => true],
                        'ignore-unreachable' => true,
                    ]
                ],
            ],
        ];
        yield 'set custom policy list false' => [
            [],
            ['setting-key' => 'policy.my-custom', 'setting-value' => ['false']],
            ['config' => ['policy' => ['my-custom' => false]]],
        ];
        yield 'unset policy.<list> removes the list entry' => [
            ['config' => ['policy' => ['malware' => false, 'advisories' => ['block' => true]]]],
            ['setting-key' => 'policy.malware', '--unset' => true],
            ['config' => ['policy' => ['advisories' => ['block' => true]]]],
        ];
        yield 'unset only policy.<list>' => [
            ['config' => ['policy' => ['malware' => false]]],
            ['setting-key' => 'policy.malware', '--unset' => true],
            ['config' => ['policy' => []]],
        ];
    }

    /**
     * @dataProvider provideConfigReads
     * @param array<mixed> $composerJson
     * @param array<mixed> $command
     */
    public function testConfigReads(array $composerJson, array $command, string $expected): void
    {
        $this->initTempComposer($composerJson);

        $appTester = $this->getApplicationTester();
        $appTester->run(array_merge(['command' => 'config'], $command));

        $appTester->assertCommandIsSuccessful();

        self::assertSame($expected, trim($appTester->getDisplay(true)));
        self::assertSame($composerJson, json_decode((string) file_get_contents('composer.json'), true), 'The composer.json should not be modified by config reads');
    }

    public static function provideConfigReads(): \Generator
    {
        yield 'read description' => [
            ['description' => 'foo bar'],
            ['setting-key' => 'description'],
            'foo bar',
        ];
        yield 'read vendor-dir with source' => [
            ['config' => ['vendor-dir' => 'lala']],
            ['setting-key' => 'vendor-dir', '--source' => true],
            'lala (./composer.json)',
        ];
        yield 'read default vendor-dir' => [
            [],
            ['setting-key' => 'vendor-dir'],
            'vendor',
        ];
        yield 'read repos by named key' => [
            ['repositories' => ['foo' => ['type' => 'vcs', 'url' => 'https://example.org'], 'packagist.org' => ['type' => 'composer', 'url' => 'https://repo.packagist.org']]],
            ['setting-key' => 'repositories.foo'],
            '{"type":"vcs","url":"https://example.org"}',
        ];
        yield 'read repos by numeric index' => [
            ['repositories' => [['type' => 'vcs', 'url' => 'https://example.org'], 'packagist.org' => ['type' => 'composer', 'url' => 'https://repo.packagist.org']]],
            ['setting-key' => 'repos.0'],
            '{"type":"vcs","url":"https://example.org"}',
        ];
        yield 'read all repos includes the default packagist' => [
            ['repositories' => ['foo' => ['type' => 'vcs', 'url' => 'https://example.org'], 'packagist.org' => ['type' => 'composer', 'url' => 'https://repo.packagist.org']]],
            ['setting-key' => 'repos'],
            '{"foo":{"type":"vcs","url":"https://example.org"},"packagist.org":{"type":"composer","url":"https://repo.packagist.org"}}',
        ];
        yield 'read all repos does not include the disabled packagist' => [
            ['repositories' => ['foo' => ['type' => 'vcs', 'url' => 'https://example.org'], 'packagist.org' => false]],
            ['setting-key' => 'repos'],
            '{"foo":{"type":"vcs","url":"https://example.org"}}',
        ];
    }

    public function testConfigThrowsForInvalidArgCombination(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('--file and --global can not be combined');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', '--file' => 'alt.composer.json', '--global' => true]);
    }

    public function testConfigThrowsForInvalidSeverity(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('valid severities include: low, medium, high, critical');

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'audit.ignore-severity', 'setting-value' => ['low', 'invalid']]);
    }

    public function testConfigThrowsWhenMergingArrayWithObject(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot merge array and object');

        $this->initTempComposer(['config' => ['audit' => ['ignore' => ['CVE-2024-1234']]]]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'audit.ignore', 'setting-value' => ['{"CVE-2024-5678":"reason"}'], '--json' => true, '--merge' => true]);
    }

    public function testConfigThrowsWhenMergingPolicyArrayWithObject(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot merge array and object');

        $this->initTempComposer(['config' => ['policy' => ['advisories' => ['ignore' => ['CVE-2024-1234']]]]]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.advisories.ignore', 'setting-value' => ['{"CVE-2024-5678":"reason"}'], '--json' => true, '--merge' => true]);
    }

    public function testConfigThrowsForInvalidPolicyAuditMode(): void
    {
        $this->expectException(RuntimeException::class);

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.advisories.audit', 'setting-value' => ['bogus']]);
    }

    public function testConfigThrowsForInvalidPolicyBlockScope(): void
    {
        $this->expectException(RuntimeException::class);

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.malware.block-scope', 'setting-value' => ['bogus']]);
    }

    public function testConfigThrowsForInvalidCustomPolicyBlockScope(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be one of: all, update, install');

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.my-list.block-scope', 'setting-value' => ['bogus']]);
    }

    public function testConfigThrowsForInvalidPolicyIgnoreSeverity(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('valid severities include: low, medium, high, critical');

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.advisories.ignore-severity', 'setting-value' => ['low', 'bogus']]);
    }

    public function testConfigThrowsForInvalidPolicyIgnoreUnreachableValue(): void
    {
        $this->expectException(RuntimeException::class);

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.ignore-unreachable', 'setting-value' => ['["bogus"]'], '--json' => true]);
    }

    public function testConfigThrowsForInvalidPolicyListBoolValue(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expected a boolean');

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => 'policy.malware', 'setting-value' => ['bogus']]);
    }

    /**
     * @return iterable<array{string, string, string}>
     */
    public static function reservedPolicyList(): iterable
    {
        yield ['reserved prefix "ignore"', 'policy.ignore-foo', 'true'];
        yield ['reserved prefix "ignore"', 'policy.ignore-foo.block', 'true'];
        yield ['reserved for future use', 'policy.support.audit', 'fail'];
        yield ['reserved prefix "ignore"', 'policy.ignore-foo.ignore', '["CVE-2024-1234"]'];
    }

    /**
     * @dataProvider reservedPolicyList
     */
    public function testConfigThrowsPolicyListReserved(string $expectedMessage, string $settingKey, string $settingValue): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->initTempComposer([]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'config', 'setting-key' => $settingKey, 'setting-value' => [$settingValue]]);
    }
}
