<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Input;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Input\OptionDefinition;

final class OptionDefinitionTest extends TestCase
{
    public function testConstructsValidFlagValueAndArrayOptions(): void
    {
        $flag = new OptionDefinition('dry-run');
        self::assertSame('dry-run', $flag->name);
        self::assertNull($flag->shortcut);
        self::assertSame('', $flag->description);
        self::assertFalse($flag->acceptsValue);
        self::assertFalse($flag->isArray);
        self::assertNull($flag->default);

        $boolDefaultFlag = new OptionDefinition(
            name: 'verbose',
            shortcut: 'v',
            description: 'Enable verbose output',
            acceptsValue: false,
            isArray: false,
            default: false,
        );
        self::assertSame('v', $boolDefaultFlag->shortcut);
        self::assertFalse($boolDefaultFlag->default);

        $valueOption = new OptionDefinition(
            name: 'actor-type',
            shortcut: 't',
            description: 'Actor type',
            acceptsValue: true,
            isArray: false,
            default: 'human',
        );
        self::assertTrue($valueOption->acceptsValue);
        self::assertSame('human', $valueOption->default);

        $arrayOption = new OptionDefinition(
            name: 'scope',
            shortcut: 's',
            description: 'Allowed scopes',
            acceptsValue: true,
            isArray: true,
            default: ['read', 'write'],
        );
        self::assertTrue($arrayOption->isArray);
        self::assertSame(['read', 'write'], $arrayOption->default);

        $nullableArrayOption = new OptionDefinition(
            name: 'tags',
            acceptsValue: true,
            isArray: true,
            default: null,
        );
        self::assertNull($nullableArrayOption->default);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'whitespace only' => ['  '];
        yield 'leading dash' => ['-json'];
        yield 'leading double dash' => ['--json'];
        yield 'contains space' => ['dry run'];
    }

    #[DataProvider('invalidNameProvider')]
    public function testRejectsInvalidOptionNames(string $invalidName): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition($invalidName);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidShortcutProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'multiple chars' => ['ab'];
        yield 'dash' => ['-'];
        yield 'whitespace' => [' '];
        yield 'multi-byte char' => ['é'];
    }

    #[DataProvider('invalidShortcutProvider')]
    public function testRejectsInvalidShortcuts(string $invalidShortcut): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(name: 'json', shortcut: $invalidShortcut);
    }

    public function testRejectsArrayOptionWithoutAcceptsValue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(
            name: 'scope',
            acceptsValue: false,
            isArray: true,
        );
    }

    public function testRejectsNonBooleanDefaultOnFlagOption(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(
            name: 'dry-run',
            acceptsValue: false,
            default: 'yes',
        );
    }

    public function testRejectsBooleanDefaultOnValueOption(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(
            name: 'input',
            acceptsValue: true,
            default: true,
        );
    }

    public function testRejectsFalseBooleanDefaultOnValueOption(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(
            name: 'input',
            acceptsValue: true,
            default: false,
        );
    }

    public function testRejectsStringDefaultOnArrayOption(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(
            name: 'scopes',
            acceptsValue: true,
            isArray: true,
            default: 'read',
        );
    }

    public function testRejectsArrayDefaultOnNonArrayOption(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OptionDefinition(
            name: 'input',
            acceptsValue: true,
            isArray: false,
            default: ['a'],
        );
    }
}
