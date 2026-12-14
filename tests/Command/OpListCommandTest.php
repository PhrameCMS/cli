<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Command;

use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Command\OpListCommand;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use stdClass;

final class OpListCommandTest extends TestCase
{
    public function testJsonOutputUsesStrictSnakeCaseKeys(): void
    {
        $registry = new OperationRegistry([
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'content.create',
                        description: 'Create content item',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: ['content:write'],
                        mutatesState: true,
                        supportsDryRun: true,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult();
                }
            },
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'system.ping',
                        description: 'Ping system',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: [],
                        mutatesState: false,
                        supportsDryRun: false,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult();
                }
            },
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'user.create',
                        description: 'Create human user',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: ['user.create'],
                        mutatesState: true,
                        supportsDryRun: true,
                        supportsIdempotencyReplay: false,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult();
                }
            },
        ]);

        $state = new stdClass();
        $state->json = null;

        $output = $this->createOutput(true, $state);
        $command = new OpListCommand($registry);

        $exitCode = $command->execute(new CliInput('op:list', jsonMode: true), $output);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame([
            [
                'name' => 'content.create',
                'description' => 'Create content item',
                'required_permissions' => ['content:write'],
                'mutates_state' => true,
                'supports_dry_run' => true,
                'supports_idempotency_replay' => true,
            ],
            [
                'name' => 'system.ping',
                'description' => 'Ping system',
                'required_permissions' => [],
                'mutates_state' => false,
                'supports_dry_run' => false,
                'supports_idempotency_replay' => true,
            ],
            [
                'name' => 'user.create',
                'description' => 'Create human user',
                'required_permissions' => ['user.create'],
                'mutates_state' => true,
                'supports_dry_run' => true,
                'supports_idempotency_replay' => false,
            ],
        ], $state->json);
    }

    public function testEmptyRegistryOutputsEmptyArrayInJsonModeAndNoticeInHumanMode(): void
    {
        $command = new OpListCommand(new OperationRegistry());

        $jsonState = new stdClass();
        $jsonState->json = null;
        self::assertSame(
            ExitCode::Ok,
            $command->execute(new CliInput('op:list', jsonMode: true), $this->createOutput(true, $jsonState)),
        );
        self::assertSame([], $jsonState->json);

        $humanState = new stdClass();
        $humanState->lines = [];
        self::assertSame(
            ExitCode::Ok,
            $command->execute(new CliInput('op:list', jsonMode: false), $this->createOutput(false, $humanState)),
        );
        self::assertSame(['No operations registered.'], $humanState->lines);
    }

    private function createOutput(bool $jsonMode, stdClass $state): CliOutputInterface
    {
        return new class ($jsonMode, $state) implements CliOutputInterface {
            public function __construct(
                private bool $jsonMode,
                private stdClass $state,
            ) {}

            public function writeln(string $line): void
            {
                /** @var list<string> $lines */
                $lines = $this->state->lines ?? [];
                $lines[] = $line;
                $this->state->lines = $lines;
            }

            public function error(string $line): void {}

            public function json(array $payload): void
            {
                $this->state->json = $payload;
            }

            public function table(array $headers, array $rows): void
            {
                $this->state->table = ['headers' => $headers, 'rows' => $rows];
            }

            public function isJsonMode(): bool
            {
                return $this->jsonMode;
            }
        };
    }
}
