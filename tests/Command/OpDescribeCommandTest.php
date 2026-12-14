<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Command;

use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Command\OpDescribeCommand;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use stdClass;

final class OpDescribeCommandTest extends TestCase
{
    public function testJsonOutputUsesStrictSnakeCaseKeys(): void
    {
        $inputSchema = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => [
                'title' => ['type' => 'string'],
            ],
        ];
        $outputSchema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
            ],
        ];

        $registry = new OperationRegistry([
            new class ($inputSchema, $outputSchema) implements OperationInterface {
                /**
                 * @param array<string, mixed> $inputSchema
                 * @param array<string, mixed> $outputSchema
                 */
                public function __construct(
                    private array $inputSchema,
                    private array $outputSchema,
                ) {}

                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'content.create',
                        description: 'Create content item',
                        inputSchema: $this->inputSchema,
                        outputSchema: $this->outputSchema,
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
        ]);

        $state = new stdClass();
        $state->json = null;

        $command = new OpDescribeCommand($registry);
        $exitCode = $command->execute(
            new CliInput('op:describe', ['operation' => 'content.create'], jsonMode: true),
            $this->createOutput(true, $state),
        );

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame([
            'name' => 'content.create',
            'description' => 'Create content item',
            'required_permissions' => ['content:write'],
            'mutates_state' => true,
            'supports_dry_run' => true,
            'supports_idempotency_replay' => true,
            'input_schema' => $inputSchema,
            'output_schema' => $outputSchema,
        ], $state->json);
    }

    public function testExposesSupportsIdempotencyReplayInJsonAndHumanOutput(): void
    {
        $registry = new OperationRegistry([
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
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'role.create',
                        description: 'Create RBAC role',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: ['role.create'],
                        mutatesState: true,
                        supportsDryRun: true,
                        supportsIdempotencyReplay: true,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult();
                }
            },
        ]);

        $command = new OpDescribeCommand($registry);

        $userJsonState = new stdClass();
        $userJsonState->json = null;
        self::assertSame(
            ExitCode::Ok,
            $command->execute(
                new CliInput('op:describe', ['operation' => 'user.create'], jsonMode: true),
                $this->createOutput(true, $userJsonState),
            ),
        );
        self::assertIsArray($userJsonState->json);
        self::assertFalse($userJsonState->json['supports_idempotency_replay']);

        $userHumanState = new stdClass();
        $userHumanState->lines = [];
        self::assertSame(
            ExitCode::Ok,
            $command->execute(
                new CliInput('op:describe', ['operation' => 'user.create'], jsonMode: false),
                $this->createOutput(false, $userHumanState),
            ),
        );
        self::assertContains('Supports Idempotency Replay: no', $userHumanState->lines);

        $roleJsonState = new stdClass();
        $roleJsonState->json = null;
        self::assertSame(
            ExitCode::Ok,
            $command->execute(
                new CliInput('op:describe', ['operation' => 'role.create'], jsonMode: true),
                $this->createOutput(true, $roleJsonState),
            ),
        );
        self::assertIsArray($roleJsonState->json);
        self::assertTrue($roleJsonState->json['supports_idempotency_replay']);

        $roleHumanState = new stdClass();
        $roleHumanState->lines = [];
        self::assertSame(
            ExitCode::Ok,
            $command->execute(
                new CliInput('op:describe', ['operation' => 'role.create'], jsonMode: false),
                $this->createOutput(false, $roleHumanState),
            ),
        );
        self::assertContains('Supports Idempotency Replay: yes', $roleHumanState->lines);
    }

    public function testRejectsEmptyOperationNameAndThrowsForUnknownOperation(): void
    {
        $command = new OpDescribeCommand(new OperationRegistry());
        $output = $this->createOutput(true, new stdClass());

        try {
            $command->execute(new CliInput('op:describe', ['operation' => '   '], jsonMode: true), $output);
            self::fail('Expected ValidationException for blank operation name.');
        } catch (ValidationException $e) {
            self::assertSame('Operation name must be a non-empty string.', $e->getMessage());
        }

        $this->expectException(OperationNotFoundException::class);
        $command->execute(new CliInput('op:describe', ['operation' => 'missing.op'], jsonMode: true), $output);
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

            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return $this->jsonMode;
            }
        };
    }
}
