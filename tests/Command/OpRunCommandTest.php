<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Command;

use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Command\OpRunCommand;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use stdClass;

final class OpRunCommandTest extends TestCase
{
    public function testReusesAmbientCorrelationIdFromLogContextStore(): void
    {
        $logContext = new AmbientLogContextStore();
        [$bus, $captured] = $this->createBus($logContext);

        $command = new OpRunCommand($bus, $logContext);
        $output = $this->createJsonOutput();

        $ambientId = 'cli-ambient-correlation-id-42';
        $exitCode = $logContext->with(
            ['transport' => 'cli', 'correlation_id' => $ambientId],
            static fn(): ExitCode => $command->execute(
                new CliInput('op:run', ['operation' => 'system.ping'], jsonMode: true),
                $output,
            ),
        );

        self::assertSame(ExitCode::Ok, $exitCode);

        /** @var list<string> $contextIds */
        $contextIds = $captured->contextCorrelationIds;
        /** @var list<AuditRecord> $auditRecords */
        $auditRecords = $captured->auditRecords;

        self::assertSame([$ambientId], $contextIds);
        self::assertCount(1, $auditRecords);
        self::assertSame($ambientId, $auditRecords[0]->correlationId);
    }

    public function testGeneratesFreshCorrelationIdWhenInvokedStandaloneWithoutLogContext(): void
    {
        [$bus, $captured] = $this->createBus(null);

        $command = new OpRunCommand($bus);
        $output = $this->createJsonOutput();

        $firstExitCode = $command->execute(new CliInput('op:run', ['operation' => 'system.ping'], jsonMode: true), $output);
        $secondExitCode = $command->execute(new CliInput('op:run', ['operation' => 'system.ping'], jsonMode: true), $output);

        self::assertSame(ExitCode::Ok, $firstExitCode);
        self::assertSame(ExitCode::Ok, $secondExitCode);

        /** @var list<string> $contextIds */
        $contextIds = $captured->contextCorrelationIds;
        /** @var list<AuditRecord> $auditRecords */
        $auditRecords = $captured->auditRecords;

        self::assertCount(2, $contextIds);
        self::assertCount(2, $auditRecords);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $contextIds[0]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $contextIds[1]);
        self::assertNotSame($contextIds[0], $contextIds[1]);
        self::assertSame($contextIds[0], $auditRecords[0]->correlationId);
        self::assertSame($contextIds[1], $auditRecords[1]->correlationId);
    }

    public function testFallsBackToGeneratedCorrelationIdWhenAmbientValueIsMissingEmptyWhitespaceOrNonString(): void
    {
        $logContext = new AmbientLogContextStore();
        [$bus, $captured] = $this->createBus($logContext);

        $command = new OpRunCommand($bus, $logContext);
        $output = $this->createJsonOutput();
        $input = new CliInput('op:run', ['operation' => 'system.ping'], jsonMode: true);

        // 1. Empty ambient store (no correlation_id key)
        self::assertSame(ExitCode::Ok, $command->execute($input, $output));

        // 2. Empty string correlation_id
        $logContext->with(
            ['correlation_id' => ''],
            static function () use ($command, $input, $output): void {
                self::assertSame(ExitCode::Ok, $command->execute($input, $output));
            },
        );

        // 3. Whitespace-only correlation_id
        $logContext->with(
            ['correlation_id' => '   '],
            static function () use ($command, $input, $output): void {
                self::assertSame(ExitCode::Ok, $command->execute($input, $output));
            },
        );

        // 4. Non-string scalar correlation_id (int)
        $logContext->with(
            ['correlation_id' => 12345],
            static function () use ($command, $input, $output): void {
                self::assertSame(ExitCode::Ok, $command->execute($input, $output));
            },
        );

        // 5. Non-string scalar correlation_id (bool)
        $logContext->with(
            ['correlation_id' => true],
            static function () use ($command, $input, $output): void {
                self::assertSame(ExitCode::Ok, $command->execute($input, $output));
            },
        );

        /** @var list<string> $contextIds */
        $contextIds = $captured->contextCorrelationIds;
        /** @var list<AuditRecord> $auditRecords */
        $auditRecords = $captured->auditRecords;

        self::assertCount(5, $contextIds);
        self::assertCount(5, $auditRecords);

        foreach ($contextIds as $index => $correlationId) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $correlationId);
            self::assertSame($correlationId, $auditRecords[$index]->correlationId);
        }

        self::assertCount(5, array_unique($contextIds));
    }

    public function testJsonEnvelopeUsesStrictSnakeCaseKeys(): void
    {
        $registry = new OperationRegistry([
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'config.set',
                        description: 'Update configuration value',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        mutatesState: true,
                        supportsDryRun: true,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult(
                        data: ['updated' => true],
                        dryRun: $context->dryRun,
                        diff: ['site_name' => ['from' => 'Old', 'to' => 'New']],
                        beforeHash: 'sha256:before',
                        afterHash: 'sha256:after',
                        target: 'system.site',
                        meta: ['source' => 'cli'],
                    );
                }
            },
        ]);

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new class implements AuditLoggerInterface {
                public function record(AuditRecord $record): void {}
            },
        );

        $capturedPayload = new stdClass();
        $capturedPayload->value = null;

        $output = new class ($capturedPayload) implements CliOutputInterface {
            public function __construct(
                private stdClass $capturedPayload,
            ) {}

            public function writeln(string $line): void {}

            public function error(string $line): void {}

            public function json(array $payload): void
            {
                $this->capturedPayload->value = $payload;
            }

            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return true;
            }
        };

        $command = new OpRunCommand($bus);
        $exitCode = $command->execute(
            new CliInput(
                command: 'op:run',
                arguments: ['operation' => 'config.set'],
                options: ['dry-run' => true],
                jsonMode: true,
            ),
            $output,
        );

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame([
            'ok' => true,
            'operation' => 'config.set',
            'dry_run' => true,
            'target' => 'system.site',
            'data' => ['updated' => true],
            'diff' => ['site_name' => ['from' => 'Old', 'to' => 'New']],
            'before_hash' => 'sha256:before',
            'after_hash' => 'sha256:after',
            'meta' => ['source' => 'cli'],
        ], $capturedPayload->value);
    }

    /**
     * @return array{0: OperationBus, 1: stdClass}
     */
    private function createBus(?LogContextStoreInterface $logContext): array
    {
        $captured = new stdClass();
        $captured->contextCorrelationIds = [];
        $captured->auditRecords = [];

        $registry = new OperationRegistry();
        $registry->register(new class ($captured) implements OperationInterface {
            public function __construct(
                private stdClass $captured,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'system.ping',
                    description: 'Records ExecutionContext correlation ID',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                /** @var list<string> $ids */
                $ids = $this->captured->contextCorrelationIds;
                $ids[] = $context->correlationId;
                $this->captured->contextCorrelationIds = $ids;

                return new OperationResult(data: ['correlationId' => $context->correlationId]);
            }
        });

        $auditLogger = new class ($captured) implements AuditLoggerInterface {
            public function __construct(
                private stdClass $captured,
            ) {}

            public function record(AuditRecord $record): void
            {
                /** @var list<AuditRecord> $records */
                $records = $this->captured->auditRecords;
                $records[] = $record;
                $this->captured->auditRecords = $records;
            }
        };

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            logContext: $logContext,
        );

        return [$bus, $captured];
    }

    private function createJsonOutput(): CliOutputInterface
    {
        return new class implements CliOutputInterface {
            public function writeln(string $line): void {}

            public function error(string $line): void {}

            public function json(array $payload): void {}

            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return true;
            }
        };
    }
}
