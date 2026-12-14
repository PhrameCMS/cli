<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\CliModule;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Stringable;

final class CliModuleTest extends TestCase
{
    public function testBootsKernelAndAutoDiscoversTaggedCliCommandsAndOperations(): void
    {
        $customModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'phrame.custom';
            }

            public function dependencies(): array
            {
                return ['phrame.cli'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);

                $builder->singleton(
                    'custom.cli_command',
                    static fn(): CommandInterface => new class implements CommandInterface {
                        public function name(): string
                        {
                            return 'custom:ping';
                        }

                        public function description(): string
                        {
                            return 'Ping command';
                        }

                        public function arguments(): array
                        {
                            return [];
                        }

                        public function options(): array
                        {
                            return [];
                        }

                        public function execute(CliInput $input, CliOutputInterface $output): ExitCode
                        {
                            $output->json(['pong' => true]);

                            return ExitCode::Ok;
                        }
                    },
                    [CliApplication::COMMAND_TAG],
                );

                $builder->singleton(
                    'custom.operation',
                    static fn(): OperationInterface => new class implements OperationInterface {
                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'system.ping',
                                description: 'Ping core operation',
                                inputSchema: ['type' => 'object'],
                                outputSchema: ['type' => 'object'],
                                supportsDryRun: true,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            return new OperationResult(
                                data: ['pong' => 'ok', 'dryRun' => $context->dryRun],
                                dryRun: $context->dryRun,
                            );
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $cliModule = new CliModule();
        self::assertSame('phrame.cli', $cliModule->name());
        self::assertSame([], $cliModule->dependencies());

        $kernel = new Kernel([$customModule, $cliModule]);
        $kernel->boot();

        $app = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $app);

        // Built-in modules:list reflects resolved topological order (phrame.cli before phrame.custom)
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'modules:list', '--json'], $stdout, $stderr));
        rewind($stdout);
        $modules = json_decode((string) stream_get_contents($stdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($modules);
        self::assertIsArray($modules[0] ?? null);
        self::assertIsArray($modules[1] ?? null);
        self::assertSame('phrame.cli', $modules[0]['name']);
        self::assertSame('phrame.custom', $modules[1]['name']);

        // Auto-discovered custom tagged CLI command works
        $customStdout = fopen('php://memory', 'r+b');
        self::assertIsResource($customStdout);
        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'custom:ping', '--json'], $customStdout, $stderr));
        rewind($customStdout);
        self::assertSame(
            ['pong' => true],
            json_decode((string) stream_get_contents($customStdout), true, 512, JSON_THROW_ON_ERROR),
        );

        // Built-in op:list and op:describe are wired via CliModule
        $opListStdout = fopen('php://memory', 'r+b');
        self::assertIsResource($opListStdout);
        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'op:list', '--json'], $opListStdout, $stderr));
        rewind($opListStdout);
        $opListDecoded = json_decode((string) stream_get_contents($opListStdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($opListDecoded);
        self::assertIsArray($opListDecoded[0] ?? null);
        self::assertSame('system.ping', $opListDecoded[0]['name']);
        self::assertTrue($opListDecoded[0]['supports_dry_run']);
        self::assertTrue($opListDecoded[0]['supports_idempotency_replay']);

        $opDescribeStdout = fopen('php://memory', 'r+b');
        self::assertIsResource($opDescribeStdout);
        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'op:describe', 'system.ping', '--json'], $opDescribeStdout, $stderr));
        rewind($opDescribeStdout);
        $opDescribeDecoded = json_decode((string) stream_get_contents($opDescribeStdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($opDescribeDecoded);
        self::assertSame('system.ping', $opDescribeDecoded['name']);
        self::assertTrue($opDescribeDecoded['supports_dry_run']);
        self::assertTrue($opDescribeDecoded['supports_idempotency_replay']);
        self::assertArrayHasKey('input_schema', $opDescribeDecoded);
        self::assertArrayHasKey('output_schema', $opDescribeDecoded);

        // Built-in op:run executes the auto-discovered operation
        $opStdout = fopen('php://memory', 'r+b');
        self::assertIsResource($opStdout);
        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'op:run', 'system.ping', '--dry-run', '--json'], $opStdout, $stderr));
        rewind($opStdout);
        $opDecoded = json_decode((string) stream_get_contents($opStdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($opDecoded);
        self::assertTrue($opDecoded['dry_run']);
        self::assertSame(['pong' => 'ok', 'dryRun' => true], $opDecoded['data']);
    }

    public function testRejectsInvalidTaggedCliCommandService(): void
    {
        $badModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'phrame.bad';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                $builder->singleton('bad.command', static fn(): stdClass => new stdClass(), [CliApplication::COMMAND_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new CliModule(), $badModule]);
        $kernel->boot();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('must implement');
        $kernel->container()->get(CliApplication::class);
    }

    public function testCliModuleWiresLoggerChannelFactoryAndLogContextStoreIntoCliApplication(): void
    {
        $logContext = new AmbientLogContextStore();
        $records = new stdClass();
        $records->entries = [];
        $records->observedContext = null;

        $loggerFactory = new class ($logContext, $records) implements LoggerChannelFactoryInterface {
            public function __construct(
                private LogContextStoreInterface $logContext,
                private stdClass $records,
            ) {}

            public function channel(string $channel): LoggerInterface
            {
                $logContext = $this->logContext;
                $records = $this->records;

                return new class ($channel, $logContext, $records) extends AbstractLogger {
                    public function __construct(
                        private string $channel,
                        private LogContextStoreInterface $logContext,
                        private stdClass $records,
                    ) {}

                    /**
                     * @param array<mixed> $context
                     */
                    public function log($level, string|Stringable $message, array $context = []): void
                    {
                        /** @var list<array{channel: string, level: string, message: string, context: array<mixed>, ambient: array<string, string|int|float|bool>}> $entries */
                        $entries = $this->records->entries;
                        $entries[] = [
                            'channel' => $this->channel,
                            'level' => is_string($level) ? $level : get_debug_type($level),
                            'message' => (string) $message,
                            'context' => $context,
                            'ambient' => $this->logContext->all(),
                        ];
                        $this->records->entries = $entries;
                    }
                };
            }
        };

        $thrown = new RuntimeException('Container wired command boom');

        $observabilityModule = new class ($logContext, $loggerFactory, $records, $thrown) implements ModuleInterface {
            public function __construct(
                private LogContextStoreInterface $logContext,
                private LoggerChannelFactoryInterface $loggerFactory,
                private stdClass $records,
                private RuntimeException $thrown,
            ) {}

            public function name(): string
            {
                return 'phrame.observability_test';
            }

            public function dependencies(): array
            {
                return ['phrame.cli'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $logContext = $this->logContext;
                $loggerFactory = $this->loggerFactory;
                $records = $this->records;
                $thrown = $this->thrown;

                $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                $builder->singleton(LogContextStoreInterface::class, static fn(): LogContextStoreInterface => $logContext);
                $builder->singleton(LoggerChannelFactoryInterface::class, static fn(): LoggerChannelFactoryInterface => $loggerFactory);

                $builder->singleton(
                    'test.context_cmd',
                    static fn(): CommandInterface => new class ($logContext, $records) implements CommandInterface {
                        public function __construct(
                            private LogContextStoreInterface $logContext,
                            private stdClass $records,
                        ) {}

                        public function name(): string
                        {
                            return 'test:context';
                        }

                        public function description(): string
                        {
                            return 'Records ambient context';
                        }

                        public function arguments(): array
                        {
                            return [];
                        }

                        public function options(): array
                        {
                            return [];
                        }

                        public function execute(CliInput $input, CliOutputInterface $output): ExitCode
                        {
                            $this->records->observedContext = $this->logContext->all();
                            $output->json(['ok' => true]);

                            return ExitCode::Ok;
                        }
                    },
                    [CliApplication::COMMAND_TAG],
                );

                $builder->singleton(
                    'test.boom_cmd',
                    static fn(): CommandInterface => new class ($thrown) implements CommandInterface {
                        public function __construct(
                            private RuntimeException $thrown,
                        ) {}

                        public function name(): string
                        {
                            return 'test:boom';
                        }

                        public function description(): string
                        {
                            return 'Throws uncaught exception';
                        }

                        public function arguments(): array
                        {
                            return [];
                        }

                        public function options(): array
                        {
                            return [];
                        }

                        public function execute(CliInput $input, CliOutputInterface $output): ExitCode
                        {
                            throw $this->thrown;
                        }
                    },
                    [CliApplication::COMMAND_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new CliModule(), $observabilityModule]);
        $kernel->boot();

        $app = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $app);

        $stdoutOk = fopen('php://memory', 'r+b');
        $stderrOk = fopen('php://memory', 'r+b');
        self::assertIsResource($stdoutOk);
        self::assertIsResource($stderrOk);

        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'test:context', '--json'], $stdoutOk, $stderrOk));
        self::assertSame([], $logContext->all());
        self::assertIsArray($records->observedContext);
        self::assertSame('cli', $records->observedContext['transport'] ?? null);
        self::assertIsString($records->observedContext['correlation_id'] ?? null);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $records->observedContext['correlation_id']);

        $stdoutFail = fopen('php://memory', 'r+b');
        $stderrFail = fopen('php://memory', 'r+b');
        self::assertIsResource($stdoutFail);
        self::assertIsResource($stderrFail);

        self::assertSame(ExitCode::RuntimeError, $app->run(['phrame', 'test:boom', '--json'], $stdoutFail, $stderrFail));
        self::assertSame([], $logContext->all());

        rewind($stdoutFail);
        $decodedFail = json_decode((string) stream_get_contents($stdoutFail), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedFail);
        self::assertFalse($decodedFail['ok']);
        self::assertSame(1, $decodedFail['exit_code']);

        /** @var list<array{channel: string, level: string, message: string, context: array<mixed>, ambient: array<string, string|int|float|bool>}> $entries */
        $entries = $records->entries;
        self::assertCount(1, $entries);
        self::assertSame('cli', $entries[0]['channel']);
        self::assertSame('error', $entries[0]['level']);
        self::assertSame('test:boom', $entries[0]['context']['command'] ?? null);
        self::assertSame($thrown, $entries[0]['context']['exception'] ?? null);
        self::assertSame('cli', $entries[0]['ambient']['transport'] ?? null);
        self::assertIsString($entries[0]['ambient']['correlation_id'] ?? null);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $entries[0]['ambient']['correlation_id']);
    }

    public function testOpRunInheritsCliApplicationAmbientCorrelationIdAcrossAuditAndLogs(): void
    {
        $logContext = new AmbientLogContextStore();
        $state = new stdClass();
        $state->logEntries = [];
        $state->auditRecords = [];
        $state->observedContextCorrelationIds = [];
        $state->observedAmbientSnapshots = [];

        $loggerFactory = new class ($logContext, $state) implements LoggerChannelFactoryInterface {
            public function __construct(
                private LogContextStoreInterface $logContext,
                private stdClass $state,
            ) {}

            public function channel(string $channel): LoggerInterface
            {
                $logContext = $this->logContext;
                $state = $this->state;

                return new class ($channel, $logContext, $state) extends AbstractLogger {
                    public function __construct(
                        private string $channel,
                        private LogContextStoreInterface $logContext,
                        private stdClass $state,
                    ) {}

                    /**
                     * @param array<mixed> $context
                     */
                    public function log($level, string|Stringable $message, array $context = []): void
                    {
                        /** @var list<array{channel: string, level: string, message: string, context: array<mixed>, ambient: array<string, string|int|float|bool>}> $entries */
                        $entries = $this->state->logEntries;
                        $entries[] = [
                            'channel' => $this->channel,
                            'level' => is_string($level) ? $level : get_debug_type($level),
                            'message' => (string) $message,
                            'context' => $context,
                            'ambient' => $this->logContext->all(),
                        ];
                        $this->state->logEntries = $entries;
                    }
                };
            }
        };

        $auditLogger = new class ($state) implements AuditLoggerInterface {
            public function __construct(
                private stdClass $state,
            ) {}

            public function record(AuditRecord $record): void
            {
                /** @var list<AuditRecord> $records */
                $records = $this->state->auditRecords;
                $records[] = $record;
                $this->state->auditRecords = $records;
            }
        };

        $failure = new RuntimeException('Operation boom inside bus');

        $module = new class ($logContext, $loggerFactory, $auditLogger, $state, $failure) implements ModuleInterface {
            public function __construct(
                private LogContextStoreInterface $logContext,
                private LoggerChannelFactoryInterface $loggerFactory,
                private AuditLoggerInterface $auditLogger,
                private stdClass $state,
                private RuntimeException $failure,
            ) {}

            public function name(): string
            {
                return 'phrame.op_correlation_test';
            }

            public function dependencies(): array
            {
                return ['phrame.cli'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $logContext = $this->logContext;
                $loggerFactory = $this->loggerFactory;
                $auditLogger = $this->auditLogger;
                $state = $this->state;
                $failure = $this->failure;

                $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                $builder->singleton(LogContextStoreInterface::class, static fn(): LogContextStoreInterface => $logContext);
                $builder->singleton(LoggerChannelFactoryInterface::class, static fn(): LoggerChannelFactoryInterface => $loggerFactory);
                $builder->singleton(AuditLoggerInterface::class, static fn(): AuditLoggerInterface => $auditLogger);

                $builder->singleton(
                    'test.op.ok',
                    static fn(): OperationInterface => new class ($logContext, $state) implements OperationInterface {
                        public function __construct(
                            private LogContextStoreInterface $logContext,
                            private stdClass $state,
                        ) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'test.ok',
                                description: 'Succeeds and captures ambient correlation ID',
                                inputSchema: ['type' => 'object'],
                                outputSchema: ['type' => 'object'],
                                mutatesState: true,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            /** @var list<string> $ids */
                            $ids = $this->state->observedContextCorrelationIds;
                            $ids[] = $context->correlationId;
                            $this->state->observedContextCorrelationIds = $ids;

                            /** @var list<array<string, string|int|float|bool>> $snapshots */
                            $snapshots = $this->state->observedAmbientSnapshots;
                            $snapshots[] = $this->logContext->all();
                            $this->state->observedAmbientSnapshots = $snapshots;

                            return new OperationResult(data: ['ok' => true]);
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );

                $builder->singleton(
                    'test.op.fail',
                    static fn(): OperationInterface => new class ($logContext, $state, $failure) implements OperationInterface {
                        public function __construct(
                            private LogContextStoreInterface $logContext,
                            private stdClass $state,
                            private RuntimeException $failure,
                        ) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'test.fail',
                                description: 'Fails with unhandled exception inside OperationBus',
                                inputSchema: ['type' => 'object'],
                                outputSchema: ['type' => 'object'],
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            /** @var list<string> $ids */
                            $ids = $this->state->observedContextCorrelationIds;
                            $ids[] = $context->correlationId;
                            $this->state->observedContextCorrelationIds = $ids;

                            /** @var list<array<string, string|int|float|bool>> $snapshots */
                            $snapshots = $this->state->observedAmbientSnapshots;
                            $snapshots[] = $this->logContext->all();
                            $this->state->observedAmbientSnapshots = $snapshots;

                            throw $this->failure;
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new CliModule(), $module]);
        $kernel->boot();

        $app = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $app);

        // 1. Successful op:run propagates CliApplication's ambient correlation_id
        $stdoutOk = fopen('php://memory', 'r+b');
        $stderrOk = fopen('php://memory', 'r+b');
        self::assertIsResource($stdoutOk);
        self::assertIsResource($stderrOk);

        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'op:run', 'test.ok', '--json'], $stdoutOk, $stderrOk));
        self::assertSame([], $logContext->all());

        // 2. Failing op:run shares the exact same correlation_id across AuditRecord, core log, and cli log
        $stdoutFail = fopen('php://memory', 'r+b');
        $stderrFail = fopen('php://memory', 'r+b');
        self::assertIsResource($stdoutFail);
        self::assertIsResource($stderrFail);

        self::assertSame(ExitCode::RuntimeError, $app->run(['phrame', 'op:run', 'test.fail', '--json'], $stdoutFail, $stderrFail));
        self::assertSame([], $logContext->all());

        rewind($stdoutFail);
        rewind($stderrFail);
        self::assertSame('', (string) stream_get_contents($stderrFail));
        $decodedFail = json_decode((string) stream_get_contents($stdoutFail), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedFail);
        self::assertFalse($decodedFail['ok']);
        self::assertSame(1, $decodedFail['exit_code']);

        /** @var list<string> $observedContextIds */
        $observedContextIds = $state->observedContextCorrelationIds;
        /** @var list<array<string, string|int|float|bool>> $observedSnapshots */
        $observedSnapshots = $state->observedAmbientSnapshots;
        /** @var list<AuditRecord> $auditRecords */
        $auditRecords = $state->auditRecords;
        /** @var list<array{channel: string, level: string, message: string, context: array<mixed>, ambient: array<string, string|int|float|bool>}> $logEntries */
        $logEntries = $state->logEntries;

        self::assertCount(2, $observedContextIds);
        self::assertCount(2, $observedSnapshots);
        self::assertCount(2, $auditRecords);
        self::assertCount(2, $logEntries);

        // Invocation 1 (success)
        $okCorrelationId = $observedContextIds[0];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $okCorrelationId);
        self::assertSame($okCorrelationId, $observedSnapshots[0]['correlation_id'] ?? null);
        self::assertSame('cli', $observedSnapshots[0]['transport'] ?? null);
        self::assertTrue($auditRecords[0]->success);
        self::assertSame($okCorrelationId, $auditRecords[0]->correlationId);

        // Invocation 2 (failure inside OperationBus)
        $failCorrelationId = $observedContextIds[1];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $failCorrelationId);
        self::assertNotSame($okCorrelationId, $failCorrelationId);
        self::assertSame($failCorrelationId, $observedSnapshots[1]['correlation_id'] ?? null);
        self::assertSame('cli', $observedSnapshots[1]['transport'] ?? null);

        self::assertFalse($auditRecords[1]->success);
        self::assertSame($failCorrelationId, $auditRecords[1]->correlationId);

        self::assertSame('core', $logEntries[0]['channel']);
        self::assertSame('error', $logEntries[0]['level']);
        self::assertSame($failure, $logEntries[0]['context']['exception'] ?? null);
        self::assertSame('cli', $logEntries[0]['ambient']['transport'] ?? null);
        self::assertSame($failCorrelationId, $logEntries[0]['ambient']['correlation_id'] ?? null);

        self::assertSame('cli', $logEntries[1]['channel']);
        self::assertSame('error', $logEntries[1]['level']);
        self::assertSame('op:run', $logEntries[1]['context']['command'] ?? null);
        self::assertSame($failure, $logEntries[1]['context']['exception'] ?? null);
        self::assertSame('cli', $logEntries[1]['ambient']['transport'] ?? null);
        self::assertSame($failCorrelationId, $logEntries[1]['ambient']['correlation_id'] ?? null);
    }
}
