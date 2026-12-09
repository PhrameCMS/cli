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
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use Psr\Container\ContainerInterface;
use stdClass;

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
                            return new OperationResult(data: ['pong' => 'ok', 'dryRun' => $context->dryRun]);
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

        $opDescribeStdout = fopen('php://memory', 'r+b');
        self::assertIsResource($opDescribeStdout);
        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'op:describe', 'system.ping', '--json'], $opDescribeStdout, $stderr));
        rewind($opDescribeStdout);
        $opDescribeDecoded = json_decode((string) stream_get_contents($opDescribeStdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($opDescribeDecoded);
        self::assertSame('system.ping', $opDescribeDecoded['name']);

        // Built-in op:run executes the auto-discovered operation
        $opStdout = fopen('php://memory', 'r+b');
        self::assertIsResource($opStdout);
        self::assertSame(ExitCode::Ok, $app->run(['phrame', 'op:run', 'system.ping', '--dry-run', '--json'], $opStdout, $stderr));
        rewind($opStdout);
        $opDecoded = json_decode((string) stream_get_contents($opStdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($opDecoded);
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
}
