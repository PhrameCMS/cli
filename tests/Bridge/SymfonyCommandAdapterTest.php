<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Bridge;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Bridge\SymfonyCommandAdapter;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;

final class SymfonyCommandAdapterTest extends TestCase
{
    public function testAdaptsArgumentsOptionsJsonFlagAndReturnsCommandExitCode(): void
    {
        $recorder = new \stdClass();
        $recorder->input = null;

        $command = new class ($recorder) implements CommandInterface {
            public function __construct(
                private \stdClass $recorder,
            ) {}

            public function name(): string
            {
                return 'demo:run';
            }

            public function description(): string
            {
                return 'Demo command';
            }

            public function arguments(): array
            {
                return [
                    new ArgumentDefinition('target', 'Target name', required: true),
                    new ArgumentDefinition('extras', 'Extra items', required: false, isArray: true),
                ];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('format', 'f', 'Format name', acceptsValue: true, default: 'text'),
                    new OptionDefinition('tag', 't', 'Tags', acceptsValue: true, isArray: true),
                    new OptionDefinition('dry-run', null, 'Dry run', acceptsValue: false, default: false),
                    new OptionDefinition('color', null, 'Color output', acceptsValue: false, default: true),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                $this->recorder->input = $input;
                $output->json(['ok' => true, 'jsonMode' => $output->isJsonMode()]);

                return ExitCode::ValidationError;
            }
        };

        $adapter = new SymfonyCommandAdapter($command);
        self::assertSame('demo:run', $adapter->getName());
        self::assertSame('Demo command', $adapter->getDescription());
        self::assertTrue($adapter->getDefinition()->hasOption('json'));

        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);

        $input = new ArrayInput([
            'target' => 'article',
            'extras' => ['one', 'two'],
            '--format' => 'yaml',
            '--tag' => ['alpha', 'beta'],
            '--dry-run' => true,
            '--no-color' => true,
            '--json' => true,
        ]);

        $exitCode = $adapter->run($input, new StreamOutput($stdout, decorated: false));

        self::assertSame(ExitCode::ValidationError->value, $exitCode);
        $capturedInput = $recorder->input;
        self::assertInstanceOf(CliInput::class, $capturedInput);
        self::assertSame('demo:run', $capturedInput->command);
        self::assertSame('article', $capturedInput->argument('target'));
        self::assertSame(['one', 'two'], $capturedInput->argument('extras'));
        self::assertSame('yaml', $capturedInput->option('format'));
        self::assertSame(['alpha', 'beta'], $capturedInput->option('tag'));
        self::assertTrue($capturedInput->flag('dry-run'));
        self::assertFalse($capturedInput->flag('color'));
        self::assertTrue($capturedInput->jsonMode);

        rewind($stdout);
        $decoded = json_decode((string) stream_get_contents($stdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['ok' => true, 'jsonMode' => true], $decoded);
    }

    public function testCommandDefiningOwnJsonOptionDoesNotConflict(): void
    {
        $command = new class implements CommandInterface {
            public function name(): string
            {
                return 'custom:json';
            }

            public function description(): string
            {
                return 'Custom json option';
            }

            public function arguments(): array
            {
                return [];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('json', 'j', 'Explicit json option', acceptsValue: false, default: false),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                $output->json(['flag' => $input->flag('json'), 'jsonMode' => $output->isJsonMode()]);

                return ExitCode::Ok;
            }
        };

        $adapter = new SymfonyCommandAdapter($command);
        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);

        $exitCode = $adapter->run(new ArrayInput(['--json' => true]), new StreamOutput($stdout, decorated: false));
        self::assertSame(0, $exitCode);

        rewind($stdout);
        self::assertSame(
            ['flag' => true, 'jsonMode' => true],
            json_decode((string) stream_get_contents($stdout), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testNormalizesOmittedOptionalArgumentAndValueOptionToNullAndEmptyArray(): void
    {
        $recorder = new \stdClass();
        $recorder->input = null;

        $command = new class ($recorder) implements CommandInterface {
            public function __construct(
                private \stdClass $recorder,
            ) {}

            public function name(): string
            {
                return 'demo:defaults';
            }

            public function description(): string
            {
                return 'Defaults test';
            }

            public function arguments(): array
            {
                return [
                    new ArgumentDefinition('optArg', 'Optional arg', required: false),
                    new ArgumentDefinition('arrArg', 'Array arg', required: false, isArray: true),
                ];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('optVal', null, 'Optional val', acceptsValue: true),
                    new OptionDefinition('arrVal', null, 'Array val', acceptsValue: true, isArray: true),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                $this->recorder->input = $input;

                return ExitCode::Ok;
            }
        };

        $adapter = new SymfonyCommandAdapter($command);
        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);

        self::assertSame(0, $adapter->run(new ArrayInput([]), new StreamOutput($stdout, decorated: false)));

        $captured = $recorder->input;
        self::assertInstanceOf(CliInput::class, $captured);
        self::assertNull($captured->argument('optArg'));
        self::assertSame([], $captured->argument('arrArg'));
        self::assertNull($captured->option('optVal'));
        self::assertSame([], $captured->option('arrVal'));
        self::assertFalse($captured->jsonMode);
    }

    public function testRejectsValueAcceptingJsonOption(): void
    {
        $command = new class implements CommandInterface {
            public function name(): string
            {
                return 'custom:badjson';
            }

            public function description(): string
            {
                return 'Invalid value-accepting json option';
            }

            public function arguments(): array
            {
                return [];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('json', 'j', 'Invalid value json option', acceptsValue: true),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                return ExitCode::Ok;
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "json" must be a boolean flag (acceptsValue: false).');
        new SymfonyCommandAdapter($command);
    }
}
