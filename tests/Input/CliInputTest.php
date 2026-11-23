<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Input;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Input\CliInput;

final class CliInputTest extends TestCase
{
    public function testAccessorsReturnArgumentsOptionsAndFlags(): void
    {
        $input = new CliInput(
            command: 'op:run',
            arguments: [
                'operation' => 'entity.create',
                'targets' => ['node-1', 'node-2'],
            ],
            options: [
                'input' => '{"title":"Hello"}',
                'dry-run' => true,
                'verbose' => false,
                'scopes' => ['entity:write'],
                'idempotency-key' => null,
            ],
            jsonMode: true,
        );

        self::assertSame('op:run', $input->command);
        self::assertTrue($input->jsonMode);
        self::assertSame('entity.create', $input->argument('operation'));
        self::assertSame(['node-1', 'node-2'], $input->argument('targets'));
        self::assertNull($input->argument('missing'));

        self::assertSame('{"title":"Hello"}', $input->option('input'));
        self::assertSame(['entity:write'], $input->option('scopes'));
        self::assertNull($input->option('idempotency-key'));
        self::assertNull($input->option('missing'));

        self::assertTrue($input->flag('dry-run'));
        self::assertFalse($input->flag('verbose'));
        self::assertFalse($input->flag('idempotency-key'));
        self::assertFalse($input->flag('missing'));
    }

    public function testDefaultsForEmptyInput(): void
    {
        $input = new CliInput('modules:list');

        self::assertSame('modules:list', $input->command);
        self::assertSame([], $input->arguments);
        self::assertSame([], $input->options);
        self::assertFalse($input->jsonMode);
        self::assertNull($input->argument('anything'));
        self::assertNull($input->option('anything'));
        self::assertFalse($input->flag('anything'));
    }

    public function testRejectsEmptyCommandName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CliInput('');
    }

    public function testRejectsWhitespaceCommandName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CliInput('   ');
    }

    public function testFlagThrowsWhenOptionValueIsNotBoolean(): void
    {
        $input = new CliInput(
            command: 'op:run',
            options: ['input' => '{"a":1}'],
        );

        $this->expectException(InvalidArgumentException::class);

        $input->flag('input');
    }
}
