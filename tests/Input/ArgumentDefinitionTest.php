<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Input;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Input\ArgumentDefinition;

final class ArgumentDefinitionTest extends TestCase
{
    public function testConstructsWithDefaultsAndExplicitOptionalValues(): void
    {
        $required = new ArgumentDefinition('operation');
        self::assertSame('operation', $required->name);
        self::assertSame('', $required->description);
        self::assertTrue($required->required);
        self::assertNull($required->default);
        self::assertFalse($required->isArray);

        $optional = new ArgumentDefinition(
            name: 'format',
            description: 'Output format',
            required: false,
            default: 'table',
            isArray: false,
        );
        self::assertSame('format', $optional->name);
        self::assertSame('Output format', $optional->description);
        self::assertFalse($optional->required);
        self::assertSame('table', $optional->default);
        self::assertFalse($optional->isArray);

        $arrayArg = new ArgumentDefinition(
            name: 'targets',
            description: 'Target identifiers',
            required: false,
            default: null,
            isArray: true,
        );
        self::assertTrue($arrayArg->isArray);
        self::assertNull($arrayArg->default);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'whitespace only' => ['   '];
        yield 'leading dash' => ['-target'];
        yield 'leading double dash' => ['--target'];
        yield 'internal whitespace' => ['target name'];
        yield 'tab character' => ["target\tname"];
    }

    #[DataProvider('invalidNameProvider')]
    public function testRejectsInvalidArgumentNames(string $invalidName): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ArgumentDefinition($invalidName);
    }

    public function testRejectsDefaultValueOnRequiredArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ArgumentDefinition(
            name: 'operation',
            required: true,
            default: 'op:list',
        );
    }

    public function testRejectsStringDefaultValueOnArrayArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ArgumentDefinition(
            name: 'items',
            required: false,
            default: 'item-1',
            isArray: true,
        );
    }
}
