<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests;

use Error;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\CliModule;
use PhrameCms\Cli\Command\ModulesListCommand;
use PhrameCms\Cli\Command\OpDescribeCommand;
use PhrameCms\Cli\Command\OpListCommand;
use PhrameCms\Cli\Command\OpRunCommand;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\InMemoryIdempotencyStore;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Stringable;

final class CliApplicationTest extends TestCase
{
    public function testModulesListHumanAndJsonModes(): void
    {
        $depModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'phrame.alpha';
            }

            public function dependencies(): array
            {
                return ['phrame.cli'];
            }

            public function register(ContainerBuilderInterface $builder): void {}

            public function boot(ContainerInterface $container): void {}
        };

        $cliModule = new CliModule();
        $kernel = new Kernel([$cliModule, $depModule]);
        $kernel->boot();

        $app = new CliApplication([new ModulesListCommand($kernel)]);

        $human = $this->runWithStreams($app, ['phrame', 'modules:list']);
        self::assertSame(ExitCode::Ok, $human['exitCode']);
        self::assertSame('', $human['stderr']);
        self::assertStringContainsString('Name', $human['stdout']);
        self::assertStringContainsString('Dependencies', $human['stdout']);
        self::assertStringContainsString('Class', $human['stdout']);
        self::assertStringContainsString('phrame.cli', $human['stdout']);
        self::assertStringContainsString('-', $human['stdout']);
        self::assertStringContainsString('phrame.alpha', $human['stdout']);
        self::assertStringContainsString(CliModule::class, $human['stdout']);

        $json = $this->runWithStreams($app, ['phrame', 'modules:list', '--json']);
        self::assertSame(ExitCode::Ok, $json['exitCode']);
        self::assertSame('', $json['stderr']);
        $decoded = $this->assertValidJsonWithoutAnsi($json['stdout']);
        self::assertCount(2, $decoded);
        $first = $this->assertArrayItem($decoded, 0);
        $second = $this->assertArrayItem($decoded, 1);
        self::assertSame('phrame.cli', $first['name']);
        self::assertSame([], $first['dependencies']);
        self::assertSame(CliModule::class, $first['class']);
        self::assertSame('phrame.alpha', $second['name']);
        self::assertSame(['phrame.cli'], $second['dependencies']);
    }

    public function testModulesListAndOpListWhenEmpty(): void
    {
        $kernel = new Kernel([]);
        $kernel->boot();
        $registry = new OperationRegistry();

        $app = new CliApplication([
            new ModulesListCommand($kernel),
            new OpListCommand($registry),
        ]);

        $modulesHuman = $this->runWithStreams($app, ['phrame', 'modules:list']);
        self::assertSame(ExitCode::Ok, $modulesHuman['exitCode']);
        self::assertStringContainsString('No modules registered.', $modulesHuman['stdout']);

        $modulesJson = $this->runWithStreams($app, ['phrame', 'modules:list', '--json']);
        self::assertSame(ExitCode::Ok, $modulesJson['exitCode']);
        self::assertSame([], $this->assertValidJsonWithoutAnsi($modulesJson['stdout']));

        $opsHuman = $this->runWithStreams($app, ['phrame', 'op:list']);
        self::assertSame(ExitCode::Ok, $opsHuman['exitCode']);
        self::assertStringContainsString('No operations registered.', $opsHuman['stdout']);

        $opsJson = $this->runWithStreams($app, ['phrame', 'op:list', '--json']);
        self::assertSame(ExitCode::Ok, $opsJson['exitCode']);
        self::assertSame([], $this->assertValidJsonWithoutAnsi($opsJson['stdout']));
    }

    public function testOpListAndOpDescribeHumanAndJsonModes(): void
    {
        $registry = $this->createSampleRegistry();
        $app = new CliApplication([
            new OpListCommand($registry),
            new OpDescribeCommand($registry),
        ]);

        $listHuman = $this->runWithStreams($app, ['phrame', 'op:list']);
        self::assertSame(ExitCode::Ok, $listHuman['exitCode']);
        self::assertStringContainsString('Name', $listHuman['stdout']);
        self::assertStringContainsString('Description', $listHuman['stdout']);
        self::assertStringContainsString('Permissions', $listHuman['stdout']);
        self::assertStringContainsString('Mutates State', $listHuman['stdout']);
        self::assertStringContainsString('Dry Run', $listHuman['stdout']);
        self::assertStringContainsString('content.create', $listHuman['stdout']);
        self::assertStringContainsString('content:write', $listHuman['stdout']);
        self::assertStringContainsString('yes', $listHuman['stdout']);
        self::assertStringContainsString('no', $listHuman['stdout']);
        self::assertStringContainsString('-', $listHuman['stdout']);

        $listJson = $this->runWithStreams($app, ['phrame', 'op:list', '--json']);
        self::assertSame(ExitCode::Ok, $listJson['exitCode']);
        $listDecoded = $this->assertValidJsonWithoutAnsi($listJson['stdout']);
        self::assertCount(3, $listDecoded);
        $firstOp = $this->assertArrayItem($listDecoded, 0);
        self::assertSame('content.create', $firstOp['name']);
        self::assertSame('Create content', $firstOp['description']);
        self::assertTrue($firstOp['mutates_state']);
        self::assertTrue($firstOp['supports_dry_run']);
        self::assertTrue($firstOp['supports_idempotency_replay']);
        self::assertSame(['content:write'], $firstOp['required_permissions']);
        self::assertArrayNotHasKey('mutatesState', $firstOp);
        self::assertArrayNotHasKey('supportsDryRun', $firstOp);
        self::assertArrayNotHasKey('supportsIdempotencyReplay', $firstOp);
        self::assertArrayNotHasKey('requiredPermissions', $firstOp);

        $describeHuman = $this->runWithStreams($app, ['phrame', 'op:describe', 'content.create']);
        self::assertSame(ExitCode::Ok, $describeHuman['exitCode']);
        self::assertStringContainsString('Operation: content.create', $describeHuman['stdout']);
        self::assertStringContainsString('Description: Create content', $describeHuman['stdout']);
        self::assertStringContainsString('Required Permissions: content:write', $describeHuman['stdout']);
        self::assertStringContainsString('Mutates State: yes', $describeHuman['stdout']);
        self::assertStringContainsString('Supports Dry Run: yes', $describeHuman['stdout']);
        self::assertStringContainsString('Supports Idempotency Replay: yes', $describeHuman['stdout']);
        self::assertStringContainsString("Input Schema:\n{", $describeHuman['stdout']);
        self::assertStringContainsString("Output Schema:\n{", $describeHuman['stdout']);
        self::assertStringContainsString('https://example.com/title', $describeHuman['stdout']);

        $describePublicHuman = $this->runWithStreams($app, ['phrame', 'op:describe', 'system.info']);
        self::assertSame(ExitCode::Ok, $describePublicHuman['exitCode']);
        self::assertStringContainsString('Required Permissions: none', $describePublicHuman['stdout']);
        self::assertStringContainsString('Mutates State: no', $describePublicHuman['stdout']);
        self::assertStringContainsString('Supports Dry Run: no', $describePublicHuman['stdout']);
        self::assertStringContainsString('Supports Idempotency Replay: yes', $describePublicHuman['stdout']);

        $describeJson = $this->runWithStreams($app, ['phrame', 'op:describe', 'content.create', '--json']);
        self::assertSame(ExitCode::Ok, $describeJson['exitCode']);
        $describeDecoded = $this->assertValidJsonWithoutAnsi($describeJson['stdout']);
        self::assertSame('content.create', $describeDecoded['name']);
        self::assertSame('Create content', $describeDecoded['description']);
        self::assertSame(['content:write'], $describeDecoded['required_permissions']);
        self::assertArrayHasKey('input_schema', $describeDecoded);
        self::assertArrayHasKey('output_schema', $describeDecoded);
        self::assertTrue($describeDecoded['supports_dry_run']);
        self::assertTrue($describeDecoded['supports_idempotency_replay']);
        self::assertTrue($describeDecoded['mutates_state']);
        self::assertArrayNotHasKey('requiredPermissions', $describeDecoded);
        self::assertArrayNotHasKey('inputSchema', $describeDecoded);
        self::assertArrayNotHasKey('outputSchema', $describeDecoded);
        self::assertArrayNotHasKey('supportsDryRun', $describeDecoded);
        self::assertArrayNotHasKey('supportsIdempotencyReplay', $describeDecoded);
        self::assertArrayNotHasKey('mutatesState', $describeDecoded);

        $missingHuman = $this->runWithStreams($app, ['phrame', 'op:describe', 'missing.op']);
        self::assertSame(ExitCode::NotFound, $missingHuman['exitCode']);
        self::assertStringContainsString('missing.op', $missingHuman['stderr']);

        $missingJson = $this->runWithStreams($app, ['phrame', 'op:describe', 'missing.op', '--json']);
        self::assertSame(ExitCode::NotFound, $missingJson['exitCode']);
        $missingDecoded = $this->assertValidJsonWithoutAnsi($missingJson['stdout']);
        self::assertFalse($missingDecoded['ok']);
        self::assertSame(4, $missingDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $missingDecoded);
        self::assertSame('not_found', $this->assertArrayItem($missingDecoded, 'error')['code']);
    }

    public function testOpRunExecutesThroughOperationBusAndPropagatesContextAndOptions(): void
    {
        $recorder = new stdClass();
        $recorder->contexts = [];
        $recorder->count = 0;

        $op = new class ($recorder) implements OperationInterface {
            public function __construct(
                private stdClass $recorder,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'content.create',
                    description: 'Create content item',
                    inputSchema: [
                        'type' => 'object',
                        'required' => ['title'],
                        'properties' => [
                            'title' => ['type' => 'string'],
                        ],
                    ],
                    outputSchema: [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                        ],
                    ],
                    requiredPermissions: ['content:write'],
                    mutatesState: true,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                /** @var list<ExecutionContext> $contexts */
                $contexts = $this->recorder->contexts;
                $contexts[] = $context;
                $this->recorder->contexts = $contexts;

                /** @var int $count */
                $count = $this->recorder->count;
                $this->recorder->count = $count + 1;

                return new OperationResult(
                    data: ['id' => 42, 'title' => $input['title']],
                    dryRun: $context->dryRun,
                    diff: $context->dryRun ? ['title' => ['from' => null, 'to' => $input['title']]] : null,
                    target: 'content:42',
                );
            }
        };

        $auditLogger = new InMemoryAuditLogger();
        $bus = new OperationBus(
            registry: new OperationRegistry([$op]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: new InMemoryIdempotencyStore(),
        );

        $app = new CliApplication([new OpRunCommand($bus)]);

        // Dry-run in human mode checks (dry-run), Target, Data, Diff, and trimmed scopes
        $dryRunHuman = $this->runWithStreams($app, [
            'phrame',
            'op:run',
            'content.create',
            '--input={"title":"Human Dry"}',
            '--dry-run',
            '--scopes= content:write , , content:read ',
        ]);
        self::assertSame(ExitCode::Ok, $dryRunHuman['exitCode']);
        self::assertStringContainsString('Operation "content.create" executed successfully (dry-run).', $dryRunHuman['stdout']);
        self::assertStringContainsString('Target: content:42', $dryRunHuman['stdout']);
        self::assertStringContainsString("Data: {\n", $dryRunHuman['stdout']);
        self::assertStringContainsString("Diff: {\n", $dryRunHuman['stdout']);

        // Dry-run with inline JSON input + actor options in --json mode
        $dryRun = $this->runWithStreams($app, [
            'phrame',
            'op:run',
            'content.create',
            '--input={"title":"Hello World"}',
            '--dry-run',
            '--idempotency-key=idem-123',
            '--actor-id=agent-7',
            '--actor-type=agent',
            '--scopes=content:write,content:read',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $dryRun['exitCode']);
        self::assertSame('', $dryRun['stderr']);
        $decodedDryRun = $this->assertValidJsonWithoutAnsi($dryRun['stdout']);
        self::assertTrue($decodedDryRun['ok']);
        self::assertSame('content.create', $decodedDryRun['operation']);
        self::assertTrue($decodedDryRun['dry_run']);
        self::assertSame('content:42', $decodedDryRun['target']);
        self::assertSame(['id' => 42, 'title' => 'Hello World'], $decodedDryRun['data']);
        self::assertNotNull($decodedDryRun['diff']);
        self::assertArrayHasKey('before_hash', $decodedDryRun);
        self::assertArrayHasKey('after_hash', $decodedDryRun);
        self::assertArrayHasKey('meta', $decodedDryRun);
        self::assertArrayNotHasKey('dryRun', $decodedDryRun);
        self::assertArrayNotHasKey('beforeHash', $decodedDryRun);
        self::assertArrayNotHasKey('afterHash', $decodedDryRun);

        /** @var list<ExecutionContext> $capturedContexts */
        $capturedContexts = $recorder->contexts;
        self::assertCount(2, $capturedContexts);
        self::assertSame(['content:write', 'content:read'], $capturedContexts[0]->actor->scopes());
        self::assertTrue($capturedContexts[1]->dryRun);
        self::assertSame('idem-123', $capturedContexts[1]->idempotencyKey);
        self::assertSame('agent-7', $capturedContexts[1]->actor->id());
        self::assertSame(ActorType::Agent, $capturedContexts[1]->actor->type());
        self::assertSame(['content:write', 'content:read'], $capturedContexts[1]->actor->scopes());
        self::assertSame(32, strlen($capturedContexts[1]->correlationId));

        // Live execution using --input-file + idempotency key deduplication
        $tmpFile = tempnam(sys_get_temp_dir(), 'phrame_cli_test_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, '{"title":"From File"}');

        try {
            $firstLive = $this->runWithStreams($app, [
                'phrame',
                'op:run',
                'content.create',
                '--input-file=' . $tmpFile,
                '--idempotency-key=live-key-1',
                '--actor-id=user-1',
            ]);
            self::assertSame(ExitCode::Ok, $firstLive['exitCode']);
            self::assertStringContainsString('Operation "content.create" executed successfully.', $firstLive['stdout']);
            self::assertStringNotContainsString('(dry-run)', $firstLive['stdout']);
            self::assertStringContainsString('Target: content:42', $firstLive['stdout']);
            self::assertSame(3, $recorder->count);

            $replayedLive = $this->runWithStreams($app, [
                'phrame',
                'op:run',
                'content.create',
                '--input-file=' . $tmpFile,
                '--idempotency-key=live-key-1',
                '--actor-id=user-1',
                '--json',
            ]);
            self::assertSame(ExitCode::Ok, $replayedLive['exitCode']);
            $replayedDecoded = $this->assertValidJsonWithoutAnsi($replayedLive['stdout']);
            self::assertSame(['id' => 42, 'title' => 'From File'], $replayedDecoded['data']);
            self::assertSame(3, $recorder->count);
        } finally {
            unlink($tmpFile);
        }

        self::assertCount(4, $auditLogger->all());
    }

    public function testHelpAndExitCodeMappingsAcrossAllErrorCategories(): void
    {
        $registry = $this->createSampleRegistry();

        $denyDeletingPolicy = new class implements PolicyEnforcerInterface {
            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                if ($operation === 'content.delete') {
                    throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                }
            }
        };

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: $denyDeletingPolicy,
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        $explodingCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'boom:fail';
            }

            public function description(): string
            {
                return 'Throws a runtime exception';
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
                throw new RuntimeException('Unexpected failure occurred');
            }
        };

        $app = new CliApplication([
            new OpListCommand($registry),
            new OpDescribeCommand($registry),
            new OpRunCommand($bus),
            $explodingCommand,
        ]);

        // --help, list, and completion (human mode)
        $help = $this->runWithStreams($app, ['phrame', 'op:run', '--help']);
        self::assertSame(ExitCode::Ok, $help['exitCode']);
        self::assertStringContainsString('op:run', $help['stdout']);
        self::assertStringContainsString('--dry-run', $help['stdout']);
        self::assertStringContainsString('--json', $help['stdout']);

        $listBuiltIn = $this->runWithStreams($app, ['phrame', 'list']);
        self::assertSame(ExitCode::Ok, $listBuiltIn['exitCode']);
        self::assertStringContainsString('op:list', $listBuiltIn['stdout']);
        self::assertStringContainsString('op:run', $listBuiltIn['stdout']);

        $completion = $this->runWithStreams($app, ['phrame', 'completion', 'bash']);
        self::assertSame(ExitCode::Ok, $completion['exitCode']);
        self::assertStringContainsString('complete', $completion['stdout']);

        // --json before command name works; --json in argv[0] or after '--' is not treated as --json flag; namespace-only command in --json mode still returns valid JSON
        $jsonBeforeCmd = $this->runWithStreams($app, ['phrame', '--json', 'op:list']);
        self::assertSame(ExitCode::Ok, $jsonBeforeCmd['exitCode']);
        self::assertCount(3, $this->assertValidJsonWithoutAnsi($jsonBeforeCmd['stdout']));

        $jsonInProgramName = $this->runWithStreams($app, ['--json', 'op:list']);
        self::assertSame(ExitCode::Ok, $jsonInProgramName['exitCode']);
        self::assertStringContainsString('content.create', $jsonInProgramName['stdout']);
        self::assertStringContainsString('Name', $jsonInProgramName['stdout']);

        $jsonAfterDoubleDash = $this->runWithStreams($app, ['phrame', 'op:describe', '--', '--json']);
        self::assertSame(ExitCode::NotFound, $jsonAfterDoubleDash['exitCode']);
        self::assertSame('', $jsonAfterDoubleDash['stdout']);
        self::assertStringContainsString('Error [4]:', $jsonAfterDoubleDash['stderr']);

        $namespaceInJson = $this->runWithStreams($app, ['phrame', 'op', '--json']);
        self::assertContains($namespaceInJson['exitCode'], [ExitCode::RuntimeError, ExitCode::ValidationError]);
        $nsDecoded = $this->assertValidJsonWithoutAnsi($namespaceInJson['stdout']);
        self::assertFalse($nsDecoded['ok']);
        self::assertSame($namespaceInJson['exitCode']->value, $nsDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $nsDecoded);
        $nsError = $this->assertArrayItem($nsDecoded, 'error');
        self::assertIsString($nsError['code'] ?? null);
        self::assertIsString($nsError['message'] ?? null);

        // Silent non-zero command in --json mode still emits structured cli_error JSON envelope
        $silentFailApp = new CliApplication([
            new class implements CommandInterface {
                public function name(): string
                {
                    return 'test:silent-fail';
                }

                public function description(): string
                {
                    return 'Returns ExitCode::RuntimeError without writing output.';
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
                    return ExitCode::RuntimeError;
                }
            },
        ]);
        $silentFailRes = $this->runWithStreams($silentFailApp, ['phrame', 'test:silent-fail', '--json']);
        self::assertSame(ExitCode::RuntimeError, $silentFailRes['exitCode']);
        $silentDecoded = $this->assertValidJsonWithoutAnsi($silentFailRes['stdout']);
        self::assertFalse($silentDecoded['ok']);
        self::assertSame(1, $silentDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $silentDecoded);
        $silentError = $this->assertArrayItem($silentDecoded, 'error');
        self::assertSame('runtime_error', $silentError['code']);
        self::assertSame('cli_error', $silentError['type']);
        self::assertSame('Command failed with exit code 1.', $silentError['message']);

        // Empty operation name in op:describe / op:run and empty actor/idempotency/input-file options -> ExitCode 2
        $emptyDescribe = $this->runWithStreams($app, ['phrame', 'op:describe', ' ', '--json']);
        self::assertSame(ExitCode::ValidationError, $emptyDescribe['exitCode']);
        $this->assertValidJsonWithoutAnsi($emptyDescribe['stdout']);

        $emptyOpRun = $this->runWithStreams($app, ['phrame', 'op:run', ' ', '--json']);
        self::assertSame(ExitCode::ValidationError, $emptyOpRun['exitCode']);
        $this->assertValidJsonWithoutAnsi($emptyOpRun['stdout']);

        $emptyActorId = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input={"title":"x"}', '--actor-id= ', '--json']);
        self::assertSame(ExitCode::ValidationError, $emptyActorId['exitCode']);
        $this->assertValidJsonWithoutAnsi($emptyActorId['stdout']);

        $emptyIdemKey = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input={"title":"x"}', '--idempotency-key= ', '--json']);
        self::assertSame(ExitCode::ValidationError, $emptyIdemKey['exitCode']);
        $this->assertValidJsonWithoutAnsi($emptyIdemKey['stdout']);

        $emptyInputFile = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input-file= ', '--json']);
        self::assertSame(ExitCode::ValidationError, $emptyInputFile['exitCode']);
        $this->assertValidJsonWithoutAnsi($emptyInputFile['stdout']);

        // Object JSON with string keys (including numeric string key alongside non-numeric key) succeeds; JSON array '[]' is rejected
        $numericKeyInput = $this->runWithStreams($app, ['phrame', 'op:run', 'system.info', '--input={"0":"ok","name":"x"}', '--json']);
        self::assertSame(ExitCode::Ok, $numericKeyInput['exitCode']);
        $this->assertValidJsonWithoutAnsi($numericKeyInput['stdout']);

        $emptyArrayJson = $this->runWithStreams($app, ['phrame', 'op:run', 'system.info', '--input=[]', '--json']);
        self::assertSame(ExitCode::ValidationError, $emptyArrayJson['exitCode']);
        $emptyArrayDecoded = $this->assertValidJsonWithoutAnsi($emptyArrayJson['stdout']);
        $emptyArrayError = $this->assertArrayItem($emptyArrayDecoded, 'error');
        self::assertSame('validation_error', $emptyArrayError['code']);
        self::assertSame('Operation input JSON must decode to a JSON object.', $emptyArrayError['message']);

        // Command throwing \Error is caught cleanly when catchErrors(false) is configured
        $errorCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'boom:error';
            }

            public function description(): string
            {
                return 'Throws an Error';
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
                throw new Error('Fatal PHP error');
            }
        };
        $app->register($errorCommand);
        $fatalErr = $this->runWithStreams($app, ['phrame', 'boom:error', '--json']);
        self::assertSame(ExitCode::RuntimeError, $fatalErr['exitCode']);
        $fatalDecoded = $this->assertValidJsonWithoutAnsi($fatalErr['stdout']);
        $fatalErrObj = $this->assertArrayItem($fatalDecoded, 'error');
        self::assertSame(Error::class, $fatalErrObj['type']);
        self::assertSame('Fatal PHP error', $fatalErrObj['message']);

        // ExitCode 2: dry-run on an operation that does not support dry-run
        $allowAllBus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );
        $allowAllApp = new CliApplication([new OpRunCommand($allowAllBus)]);
        $unsupportedDryRun = $this->runWithStreams($allowAllApp, ['phrame', 'op:run', 'content.delete', '--dry-run', '--json']);
        self::assertSame(ExitCode::ValidationError, $unsupportedDryRun['exitCode']);
        $this->assertValidJsonWithoutAnsi($unsupportedDryRun['stdout']);

        // ExitCode 2: schema validation failure
        $schemaErr = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input={}', '--json']);
        self::assertSame(ExitCode::ValidationError, $schemaErr['exitCode']);
        $schemaDecoded = $this->assertValidJsonWithoutAnsi($schemaErr['stdout']);
        self::assertFalse($schemaDecoded['ok']);
        self::assertSame(2, $schemaDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $schemaDecoded);
        $schemaErrorObj = $this->assertArrayItem($schemaDecoded, 'error');
        self::assertSame('validation_error', $schemaErrorObj['code']);
        $validationObj = $this->assertArrayItem($schemaErrorObj, 'validation');
        self::assertArrayHasKey('errors_by_path', $validationObj);
        self::assertArrayNotHasKey('errorsByPath', $validationObj);

        // ExitCode 2: bad CLI option (Symfony runtime/option parsing error)
        $badOptHuman = $this->runWithStreams($app, ['phrame', 'op:list', '--nonexistent-flag']);
        self::assertSame(ExitCode::ValidationError, $badOptHuman['exitCode']);
        self::assertSame('', $badOptHuman['stdout']);
        self::assertStringContainsString('Error [2]:', $badOptHuman['stderr']);

        $badOptJson = $this->runWithStreams($app, ['phrame', 'op:list', '--nonexistent-flag', '--json']);
        self::assertSame(ExitCode::ValidationError, $badOptJson['exitCode']);
        $badOptDecoded = $this->assertValidJsonWithoutAnsi($badOptJson['stdout']);
        self::assertFalse($badOptDecoded['ok']);
        self::assertSame(2, $badOptDecoded['exit_code']);

        // ExitCode 2: invalid JSON input / invalid actor type / mutually exclusive options
        $badJsonInput = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input={invalid', '--json']);
        self::assertSame(ExitCode::ValidationError, $badJsonInput['exitCode']);
        $this->assertValidJsonWithoutAnsi($badJsonInput['stdout']);

        $bothInputs = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input={}', '--input-file=/tmp/x.json', '--json']);
        self::assertSame(ExitCode::ValidationError, $bothInputs['exitCode']);
        $this->assertValidJsonWithoutAnsi($bothInputs['stdout']);

        $missingInputFile = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input-file=/nonexistent/phrame-cli-missing.json', '--json']);
        self::assertSame(ExitCode::ValidationError, $missingInputFile['exitCode']);
        $this->assertValidJsonWithoutAnsi($missingInputFile['stdout']);

        $invalidActorType = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input={"title":"x"}', '--actor-type=robot', '--json']);
        self::assertSame(ExitCode::ValidationError, $invalidActorType['exitCode']);
        $this->assertValidJsonWithoutAnsi($invalidActorType['stdout']);

        $nonObjectJson = $this->runWithStreams($app, ['phrame', 'op:run', 'content.create', '--input=[1,2]', '--json']);
        self::assertSame(ExitCode::ValidationError, $nonObjectJson['exitCode']);
        $this->assertValidJsonWithoutAnsi($nonObjectJson['stdout']);

        // ExitCode 3: authorization denied
        $authHuman = $this->runWithStreams($app, ['phrame', 'op:run', 'content.delete']);
        self::assertSame(ExitCode::AuthorizationDenied, $authHuman['exitCode']);
        self::assertStringContainsString('Error [3]:', $authHuman['stderr']);

        $authJson = $this->runWithStreams($app, ['phrame', 'op:run', 'content.delete', '--json']);
        self::assertSame(ExitCode::AuthorizationDenied, $authJson['exitCode']);
        $authDecoded = $this->assertValidJsonWithoutAnsi($authJson['stdout']);
        self::assertFalse($authDecoded['ok']);
        self::assertSame(3, $authDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $authDecoded);
        $authErrorObj = $this->assertArrayItem($authDecoded, 'error');
        self::assertSame('authorization_denied', $authErrorObj['code']);
        self::assertSame(['content:delete'], $authErrorObj['required_permissions']);
        self::assertArrayNotHasKey('requiredPermissions', $authErrorObj);

        // ExitCode 4: unknown operation & unknown CLI command
        $unknownOp = $this->runWithStreams($app, ['phrame', 'op:run', 'unknown.op', '--json']);
        self::assertSame(ExitCode::NotFound, $unknownOp['exitCode']);
        $unknownOpDecoded = $this->assertValidJsonWithoutAnsi($unknownOp['stdout']);
        self::assertSame(4, $unknownOpDecoded['exit_code']);
        self::assertSame('not_found', $this->assertArrayItem($unknownOpDecoded, 'error')['code']);

        $unknownCmd = $this->runWithStreams($app, ['phrame', 'does:not:exist', '--json']);
        self::assertSame(ExitCode::NotFound, $unknownCmd['exitCode']);
        $unknownCmdDecoded = $this->assertValidJsonWithoutAnsi($unknownCmd['stdout']);
        self::assertSame(4, $unknownCmdDecoded['exit_code']);
        self::assertSame('not_found', $this->assertArrayItem($unknownCmdDecoded, 'error')['code']);

        // ExitCode 1: runtime exception
        $runtimeHuman = $this->runWithStreams($app, ['phrame', 'boom:fail']);
        self::assertSame(ExitCode::RuntimeError, $runtimeHuman['exitCode']);
        self::assertStringContainsString('Error [1]: Unexpected failure occurred', $runtimeHuman['stderr']);

        $runtimeJson = $this->runWithStreams($app, ['phrame', 'boom:fail', '--json']);
        self::assertSame(ExitCode::RuntimeError, $runtimeJson['exitCode']);
        $runtimeDecoded = $this->assertValidJsonWithoutAnsi($runtimeJson['stdout']);
        self::assertFalse($runtimeDecoded['ok']);
        self::assertSame(1, $runtimeDecoded['exit_code']);
        self::assertSame('runtime_error', $this->assertArrayItem($runtimeDecoded, 'error')['code']);
    }

    public function testSingleAlternativeUnknownCommandInJsonAndNonInteractiveHumanMode(): void
    {
        $kernel = new Kernel([new CliModule()]);
        $kernel->boot();

        $app = new CliApplication([new ModulesListCommand($kernel)]);

        $typoJson = $this->runWithStreams($app, ['phrame', 'modules:list_typo', '--json']);
        self::assertSame(ExitCode::NotFound, $typoJson['exitCode']);
        self::assertSame('', $typoJson['stderr']);
        $decoded = $this->assertValidJsonWithoutAnsi($typoJson['stdout']);
        self::assertFalse($decoded['ok']);
        self::assertSame(4, $decoded['exit_code']);
        $error = $this->assertArrayItem($decoded, 'error');
        self::assertSame('not_found', $error['code']);
        self::assertIsString($error['message']);
        self::assertStringContainsString('modules:list_typo', $error['message']);

        $typoHuman = $this->runWithStreams($app, ['phrame', 'modules:list_typo', '--no-interaction']);
        self::assertSame(ExitCode::NotFound, $typoHuman['exitCode']);
        self::assertSame('', $typoHuman['stdout']);
        self::assertStringContainsString('Error [4]:', $typoHuman['stderr']);

        $validHuman = $this->runWithStreams($app, ['phrame', 'modules:list']);
        self::assertSame(ExitCode::Ok, $validHuman['exitCode']);
        self::assertStringContainsString('phrame.cli', $validHuman['stdout']);
    }

    public function testOpRunDecodesNestedObjectsAsAssociativeArraysAndAcceptsSingleNumericKeyObject(): void
    {
        $echoOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'echo.input',
                    description: 'Echoes input array',
                    inputSchema: [],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: [],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: [
                    'nestedIsArray' => isset($input['nested']) ? is_array($input['nested']) : null,
                    'input' => $input,
                ]);
            }
        };

        $bus = new OperationBus(
            registry: new OperationRegistry([$echoOp]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        $app = new CliApplication([new OpRunCommand($bus)]);

        $singleNumeric = $this->runWithStreams($app, ['phrame', 'op:run', 'echo.input', '--input={"0":"ok"}', '--json']);
        self::assertSame(ExitCode::Ok, $singleNumeric['exitCode']);
        $singleNumericDecoded = $this->assertValidJsonWithoutAnsi($singleNumeric['stdout']);
        $singleNumericData = $this->assertArrayItem($singleNumericDecoded, 'data');
        self::assertNull($singleNumericData['nestedIsArray']);
        self::assertSame(['0' => 'ok'], $singleNumericData['input']);

        $ok = $this->runWithStreams($app, ['phrame', 'op:run', 'echo.input', '--input={"0":"ok","nested":{"a":1}}', '--json']);
        self::assertSame(ExitCode::Ok, $ok['exitCode']);
        $decoded = $this->assertValidJsonWithoutAnsi($ok['stdout']);
        $okData = $this->assertArrayItem($decoded, 'data');
        self::assertTrue($okData['nestedIsArray']);
        self::assertSame(['0' => 'ok', 'nested' => ['a' => 1]], $okData['input']);

        $rejected = $this->runWithStreams($app, ['phrame', 'op:run', 'echo.input', '--input=[]', '--json']);
        self::assertSame(ExitCode::ValidationError, $rejected['exitCode']);
        $rejectedDecoded = $this->assertValidJsonWithoutAnsi($rejected['stdout']);
        $rejectedError = $this->assertArrayItem($rejectedDecoded, 'error');
        self::assertSame('validation_error', $rejectedError['code']);
        self::assertSame('Operation input JSON must decode to a JSON object.', $rejectedError['message']);
    }

    public function testRejectsInvalidCommandOrStreams(): void
    {
        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        new CliApplication(['not-a-command']);
    }

    public function testRejectsInvalidStdoutStream(): void
    {
        $app = new CliApplication();

        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        $app->run(['phrame', 'list'], 'not-a-stream');
    }

    public function testJsonErrorSerializationHandlesInvalidUtf8AndNonEncodableContext(): void
    {
        $registry = $this->createSampleRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        $nonEncodableValidationCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'boom:non-encodable-validation';
            }

            public function description(): string
            {
                return 'Throws a ValidationException whose toArray() contains INF/NAN.';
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
                throw new class ('Validation failed with non-finite float') extends ValidationException {
                    /**
                     * @return array<string, mixed>
                     */
                    public function toArray(): array
                    {
                        return [
                            'message' => $this->getMessage(),
                            'errors' => [],
                            'errors_by_path' => [],
                            'non_finite' => INF,
                            'not_a_number' => NAN,
                        ];
                    }
                };
            }
        };

        $app = new CliApplication([
            new OpDescribeCommand($registry),
            new OpRunCommand($bus),
            $nonEncodableValidationCommand,
        ]);

        $describeInvalidUtf8 = $this->runWithStreams($app, ['phrame', 'op:describe', "\x80\xff", '--json']);
        self::assertSame(ExitCode::NotFound, $describeInvalidUtf8['exitCode']);
        self::assertSame('', $describeInvalidUtf8['stderr']);
        $describeDecoded = $this->assertValidJsonWithoutAnsi($describeInvalidUtf8['stdout']);
        self::assertFalse($describeDecoded['ok']);
        self::assertSame(4, $describeDecoded['exit_code']);
        $describeErr = $this->assertArrayItem($describeDecoded, 'error');
        self::assertSame('not_found', $describeErr['code']);
        self::assertIsString($describeErr['message']);
        self::assertStringContainsString("\u{FFFD}", $describeErr['message']);

        $unknownCmdInvalidUtf8 = $this->runWithStreams($app, ['phrame', "\x80bad", '--json']);
        self::assertSame(ExitCode::NotFound, $unknownCmdInvalidUtf8['exitCode']);
        self::assertSame('', $unknownCmdInvalidUtf8['stderr']);
        $unknownCmdDecoded = $this->assertValidJsonWithoutAnsi($unknownCmdInvalidUtf8['stdout']);
        self::assertFalse($unknownCmdDecoded['ok']);
        self::assertSame(4, $unknownCmdDecoded['exit_code']);
        $unknownCmdErr = $this->assertArrayItem($unknownCmdDecoded, 'error');
        self::assertSame('not_found', $unknownCmdErr['code']);
        self::assertIsString($unknownCmdErr['message']);
        self::assertStringContainsString("\u{FFFD}bad", $unknownCmdErr['message']);

        $invalidActorTypeUtf8 = $this->runWithStreams($app, [
            'phrame',
            'op:run',
            'content.create',
            "--actor-type=\x80",
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $invalidActorTypeUtf8['exitCode']);
        self::assertSame('', $invalidActorTypeUtf8['stderr']);
        $actorTypeDecoded = $this->assertValidJsonWithoutAnsi($invalidActorTypeUtf8['stdout']);
        self::assertFalse($actorTypeDecoded['ok']);
        self::assertSame(2, $actorTypeDecoded['exit_code']);
        $actorTypeErr = $this->assertArrayItem($actorTypeDecoded, 'error');
        self::assertSame('validation_error', $actorTypeErr['code']);
        self::assertIsString($actorTypeErr['message']);
        self::assertStringContainsString("\u{FFFD}", $actorTypeErr['message']);

        $invalidInputFileUtf8 = $this->runWithStreams($app, [
            'phrame',
            'op:run',
            'content.create',
            "--input-file=/tmp/\x80",
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $invalidInputFileUtf8['exitCode']);
        self::assertSame('', $invalidInputFileUtf8['stderr']);
        $inputFileDecoded = $this->assertValidJsonWithoutAnsi($invalidInputFileUtf8['stdout']);
        self::assertFalse($inputFileDecoded['ok']);
        self::assertSame(2, $inputFileDecoded['exit_code']);
        $inputFileErr = $this->assertArrayItem($inputFileDecoded, 'error');
        self::assertSame('validation_error', $inputFileErr['code']);
        self::assertIsString($inputFileErr['message']);
        self::assertStringContainsString("/tmp/\u{FFFD}", $inputFileErr['message']);

        $fallbackJson = $this->runWithStreams($app, ['phrame', 'boom:non-encodable-validation', '--json']);
        self::assertSame(ExitCode::ValidationError, $fallbackJson['exitCode']);
        self::assertSame('', $fallbackJson['stderr']);
        $fallbackDecoded = $this->assertValidJsonWithoutAnsi($fallbackJson['stdout']);
        self::assertFalse($fallbackDecoded['ok']);
        self::assertSame(2, $fallbackDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $fallbackDecoded);
        $fallbackErr = $this->assertArrayItem($fallbackDecoded, 'error');
        self::assertSame('validation_error', $fallbackErr['code']);
        self::assertIsString($fallbackErr['type']);
        self::assertStringContainsString('ValidationException', $fallbackErr['type']);
        self::assertSame('Validation failed with non-finite float', $fallbackErr['message']);
        self::assertArrayNotHasKey('validation', $fallbackErr);
    }

    public function testHumanModeJsonOutputsPreserveUnicodeAndSubstituteInvalidUtf8(): void
    {
        $unicodeAndRawBytesOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'unicode.raw',
                    description: 'Returns Unicode and invalid UTF-8 bytes in schemas, data, and diff',
                    inputSchema: [
                        'type' => 'object',
                        'description' => "æøå-\x80",
                    ],
                    outputSchema: [
                        'type' => 'object',
                        'description' => "日本語-\xff",
                    ],
                    requiredPermissions: [],
                    mutatesState: false,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(
                    data: ['label' => "æøå-\x80"],
                    dryRun: $context->dryRun,
                    diff: ['label' => "日本語-\xff"],
                );
            }
        };

        $registry = new OperationRegistry([$unicodeAndRawBytesOp]);
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        $app = new CliApplication([
            new OpDescribeCommand($registry),
            new OpRunCommand($bus),
        ]);

        $describeHuman = $this->runWithStreams($app, ['phrame', 'op:describe', 'unicode.raw']);
        self::assertSame(ExitCode::Ok, $describeHuman['exitCode']);
        self::assertSame('', $describeHuman['stderr']);
        self::assertStringContainsString("æøå-\u{FFFD}", $describeHuman['stdout']);
        self::assertStringContainsString("日本語-\u{FFFD}", $describeHuman['stdout']);

        $runHuman = $this->runWithStreams($app, ['phrame', 'op:run', 'unicode.raw', '--dry-run']);
        self::assertSame(ExitCode::Ok, $runHuman['exitCode']);
        self::assertSame('', $runHuman['stderr']);
        self::assertStringContainsString("Data: {\n", $runHuman['stdout']);
        self::assertStringContainsString("æøå-\u{FFFD}", $runHuman['stdout']);
        self::assertStringContainsString("Diff: {\n", $runHuman['stdout']);
        self::assertStringContainsString("日本語-\u{FFFD}", $runHuman['stdout']);
    }

    public function testBareRunDoesNotLeakMutatedInputDefinitionIntoSubsequentCommands(): void
    {
        $registry = $this->createSampleRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        $app = new CliApplication([
            new OpDescribeCommand($registry),
            new OpRunCommand($bus),
        ]);

        // Bare invocation with no command name (human mode)
        $bareHuman = $this->runWithStreams($app, ['phrame']);
        self::assertSame(ExitCode::Ok, $bareHuman['exitCode']);
        self::assertStringContainsString('op:describe', $bareHuman['stdout']);
        self::assertStringContainsString('op:run', $bareHuman['stdout']);

        // Subsequent commands with required positional 'operation' argument must succeed
        $describeAfterHuman = $this->runWithStreams($app, ['phrame', 'op:describe', 'content.create', '--json']);
        self::assertSame(ExitCode::Ok, $describeAfterHuman['exitCode']);
        self::assertSame('', $describeAfterHuman['stderr']);
        $describeDecoded = $this->assertValidJsonWithoutAnsi($describeAfterHuman['stdout']);
        self::assertSame('content.create', $describeDecoded['name']);

        $runAfterHuman = $this->runWithStreams($app, [
            'phrame',
            'op:run',
            'content.create',
            '--input={"title":"After bare human"}',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $runAfterHuman['exitCode']);
        self::assertSame('', $runAfterHuman['stderr']);
        $runDecoded = $this->assertValidJsonWithoutAnsi($runAfterHuman['stdout']);
        self::assertTrue($runDecoded['ok']);
        self::assertSame('content.create', $runDecoded['operation']);

        // Bare invocation with --json
        $bareJson = $this->runWithStreams($app, ['phrame', '--json']);
        self::assertSame(ExitCode::ValidationError, $bareJson['exitCode']);
        self::assertSame('', $bareJson['stderr']);
        $bareJsonDecoded = $this->assertValidJsonWithoutAnsi($bareJson['stdout']);
        self::assertFalse($bareJsonDecoded['ok']);
        self::assertSame(2, $bareJsonDecoded['exit_code']);

        // Subsequent commands with required positional 'operation' argument must still succeed
        $describeAfterJson = $this->runWithStreams($app, ['phrame', 'op:describe', 'system.info']);
        self::assertSame(ExitCode::Ok, $describeAfterJson['exitCode']);
        self::assertSame('', $describeAfterJson['stderr']);
        self::assertStringContainsString('Operation: system.info', $describeAfterJson['stdout']);

        $runAfterJson = $this->runWithStreams($app, ['phrame', 'op:run', 'system.info', '--json']);
        self::assertSame(ExitCode::Ok, $runAfterJson['exitCode']);
        self::assertSame('', $runAfterJson['stderr']);
        $runAfterJsonDecoded = $this->assertValidJsonWithoutAnsi($runAfterJson['stdout']);
        self::assertTrue($runAfterJsonDecoded['ok']);
        self::assertSame('system.info', $runAfterJsonDecoded['operation']);
    }

    public function testQuietFlagAndShellVerbosityPreserveStderrErrorsAndJsonOutput(): void
    {
        $registry = $this->createSampleRegistry();
        $app = new CliApplication([
            new OpListCommand($registry),
            new OpDescribeCommand($registry),
        ]);

        $previousGetenv = getenv('SHELL_VERBOSITY');
        $hadEnv = array_key_exists('SHELL_VERBOSITY', $_ENV);
        $previousEnv = $hadEnv ? $_ENV['SHELL_VERBOSITY'] : null;
        $hadServer = array_key_exists('SHELL_VERBOSITY', $_SERVER);
        $previousServer = $hadServer ? $_SERVER['SHELL_VERBOSITY'] : null;

        try {
            // --quiet in human mode still emits stderr error diagnostics
            $quietHumanErr = $this->runWithStreams($app, ['phrame', 'op:describe', 'missing.op', '--quiet']);
            self::assertSame(ExitCode::NotFound, $quietHumanErr['exitCode']);
            self::assertSame('', $quietHumanErr['stdout']);
            self::assertStringContainsString('Error [4]:', $quietHumanErr['stderr']);

            // --quiet in --json mode still emits valid JSON on both success and failure
            $quietJsonOk = $this->runWithStreams($app, ['phrame', 'op:list', '--quiet', '--json']);
            self::assertSame(ExitCode::Ok, $quietJsonOk['exitCode']);
            self::assertSame('', $quietJsonOk['stderr']);
            self::assertCount(3, $this->assertValidJsonWithoutAnsi($quietJsonOk['stdout']));

            $quietJsonErr = $this->runWithStreams($app, ['phrame', 'op:describe', 'missing.op', '-q', '--json']);
            self::assertSame(ExitCode::NotFound, $quietJsonErr['exitCode']);
            self::assertSame('', $quietJsonErr['stderr']);
            $quietErrDecoded = $this->assertValidJsonWithoutAnsi($quietJsonErr['stdout']);
            self::assertFalse($quietErrDecoded['ok']);
            self::assertSame(4, $quietErrDecoded['exit_code']);

            // SHELL_VERBOSITY=-1 behaves identically for human errors and --json success/failure
            putenv('SHELL_VERBOSITY=-1');
            $_ENV['SHELL_VERBOSITY'] = '-1';
            $_SERVER['SHELL_VERBOSITY'] = '-1';

            $envHumanErr = $this->runWithStreams($app, ['phrame', 'op:describe', 'missing.op']);
            self::assertSame(ExitCode::NotFound, $envHumanErr['exitCode']);
            self::assertSame('', $envHumanErr['stdout']);
            self::assertStringContainsString('Error [4]:', $envHumanErr['stderr']);

            putenv('SHELL_VERBOSITY=-1');
            $_ENV['SHELL_VERBOSITY'] = '-1';
            $_SERVER['SHELL_VERBOSITY'] = '-1';

            $envJsonOk = $this->runWithStreams($app, ['phrame', 'op:list', '--json']);
            self::assertSame(ExitCode::Ok, $envJsonOk['exitCode']);
            self::assertSame('', $envJsonOk['stderr']);
            self::assertCount(3, $this->assertValidJsonWithoutAnsi($envJsonOk['stdout']));

            putenv('SHELL_VERBOSITY=-1');
            $_ENV['SHELL_VERBOSITY'] = '-1';
            $_SERVER['SHELL_VERBOSITY'] = '-1';

            $envJsonErr = $this->runWithStreams($app, ['phrame', 'op:describe', 'missing.op', '--json']);
            self::assertSame(ExitCode::NotFound, $envJsonErr['exitCode']);
            self::assertSame('', $envJsonErr['stderr']);
            $envErrDecoded = $this->assertValidJsonWithoutAnsi($envJsonErr['stdout']);
            self::assertFalse($envErrDecoded['ok']);
            self::assertSame(4, $envErrDecoded['exit_code']);
        } finally {
            if ($previousGetenv === false) {
                putenv('SHELL_VERBOSITY');
            } else {
                putenv('SHELL_VERBOSITY=' . $previousGetenv);
            }

            if ($hadEnv) {
                $_ENV['SHELL_VERBOSITY'] = $previousEnv;
            } else {
                unset($_ENV['SHELL_VERBOSITY']);
            }

            if ($hadServer) {
                $_SERVER['SHELL_VERBOSITY'] = $previousServer;
            } else {
                unset($_SERVER['SHELL_VERBOSITY']);
            }
        }
    }

    public function testCustomJsonOptionShortcutAndNegatableDefaultAlignWithCliApplication(): void
    {
        $shortJsonCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'custom:shortjson';
            }

            public function description(): string
            {
                return 'Command with -j shortcut for json option';
            }

            public function arguments(): array
            {
                return [];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('json', 'j', 'Output JSON', acceptsValue: false, default: false),
                    new OptionDefinition('format', 'f', 'Optional format', acceptsValue: true),
                    new OptionDefinition('fail', null, 'Throw an exception', acceptsValue: false, default: false),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                if ($input->flag('fail')) {
                    throw new RuntimeException('Short json boom');
                }

                if ($output->isJsonMode()) {
                    $output->json([
                        'ok' => true,
                        'format' => $input->option('format'),
                        'jsonFlag' => $input->flag('json'),
                    ]);

                    return ExitCode::Ok;
                }

                $format = $input->option('format');
                $output->table(['Format'], [[is_string($format) ? $format : 'plain']]);

                return ExitCode::Ok;
            }
        };

        $defaultJsonCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'custom:defaultjson';
            }

            public function description(): string
            {
                return 'Command with negatable default-true json option';
            }

            public function arguments(): array
            {
                return [];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('json', 'j', 'Output JSON by default', acceptsValue: false, default: true),
                    new OptionDefinition('fail', null, 'Throw an exception', acceptsValue: false, default: false),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                if ($input->flag('fail')) {
                    throw new RuntimeException('Default json boom');
                }

                if ($output->isJsonMode()) {
                    $output->json(['ok' => true, 'mode' => 'json']);
                } else {
                    $output->writeln('human mode');
                }

                return ExitCode::Ok;
            }
        };

        $app = new CliApplication([$shortJsonCommand, $defaultJsonCommand]);

        $hadForceColor = array_key_exists('FORCE_COLOR', $_SERVER);
        $previousForceColor = $hadForceColor ? $_SERVER['FORCE_COLOR'] : null;

        try {
            $_SERVER['FORCE_COLOR'] = '1';

            // Invoking via -j emits valid JSON with no ANSI escape codes even when FORCE_COLOR=1
            $shortOk = $this->runWithStreams($app, ['phrame', 'custom:shortjson', '-j']);
            self::assertSame(ExitCode::Ok, $shortOk['exitCode']);
            self::assertSame('', $shortOk['stderr']);
            $shortOkDecoded = $this->assertValidJsonWithoutAnsi($shortOk['stdout']);
            self::assertTrue($shortOkDecoded['ok']);
            self::assertTrue($shortOkDecoded['jsonFlag']);

            // Clustered short options (-qj) still trigger JSON mode cleanly
            $clusteredOk = $this->runWithStreams($app, ['phrame', 'custom:shortjson', '-qj']);
            self::assertSame(ExitCode::Ok, $clusteredOk['exitCode']);
            self::assertSame('', $clusteredOk['stderr']);
            self::assertTrue($this->assertValidJsonWithoutAnsi($clusteredOk['stdout'])['jsonFlag']);

            // -fj passes "j" as the value of -f, NOT as the -j JSON flag
            $valueShortcut = $this->runWithStreams($app, ['phrame', 'custom:shortjson', '-fj', '--fail']);
            self::assertSame(ExitCode::RuntimeError, $valueShortcut['exitCode']);
            self::assertSame('', $valueShortcut['stdout']);
            self::assertStringContainsString('Error [1]: Short json boom', $valueShortcut['stderr']);

            // Exception with -j emits a structured JSON error envelope on stdout (no stderr, no ANSI)
            $shortFail = $this->runWithStreams($app, ['phrame', 'custom:shortjson', '-j', '--fail']);
            self::assertSame(ExitCode::RuntimeError, $shortFail['exitCode']);
            self::assertSame('', $shortFail['stderr']);
            $shortFailDecoded = $this->assertValidJsonWithoutAnsi($shortFail['stdout']);
            self::assertFalse($shortFailDecoded['ok']);
            self::assertSame(1, $shortFailDecoded['exit_code']);
            $shortFailErr = $this->assertArrayItem($shortFailDecoded, 'error');
            self::assertSame('runtime_error', $shortFailErr['code']);
            self::assertSame('Short json boom', $shortFailErr['message']);

            // Negatable default: true enters JSON mode by default (including exception envelope)
            $defaultFail = $this->runWithStreams($app, ['phrame', 'custom:defaultjson', '--fail']);
            self::assertSame(ExitCode::RuntimeError, $defaultFail['exitCode']);
            self::assertSame('', $defaultFail['stderr']);
            $defaultFailDecoded = $this->assertValidJsonWithoutAnsi($defaultFail['stdout']);
            self::assertFalse($defaultFailDecoded['ok']);
            self::assertSame('Default json boom', $this->assertArrayItem($defaultFailDecoded, 'error')['message']);

            // --no-json disables JSON mode so exceptions emit human stderr diagnostics
            $negatedFail = $this->runWithStreams($app, ['phrame', 'custom:defaultjson', '--no-json', '--fail']);
            self::assertSame(ExitCode::RuntimeError, $negatedFail['exitCode']);
            self::assertSame('', $negatedFail['stdout']);
            self::assertStringContainsString('Error [1]: Default json boom', $negatedFail['stderr']);

            // Re-enabling after --no-json via -j or --json switches back to JSON mode
            $reEnabled = $this->runWithStreams($app, ['phrame', 'custom:defaultjson', '--no-json', '-j', '--fail']);
            self::assertSame(ExitCode::RuntimeError, $reEnabled['exitCode']);
            self::assertSame('', $reEnabled['stderr']);
            $reEnabledDecoded = $this->assertValidJsonWithoutAnsi($reEnabled['stdout']);
            self::assertFalse($reEnabledDecoded['ok']);

            // --no-json after '--' does not negate default: true JSON mode
            $noJsonAfterDoubleDash = $this->runWithStreams($app, ['phrame', 'custom:defaultjson', '--fail', '--', '--no-json']);
            self::assertSame(ExitCode::ValidationError, $noJsonAfterDoubleDash['exitCode']);
            self::assertSame('', $noJsonAfterDoubleDash['stderr']);
            $noJsonAfterDashDecoded = $this->assertValidJsonWithoutAnsi($noJsonAfterDoubleDash['stdout']);
            self::assertFalse($noJsonAfterDashDecoded['ok']);
            self::assertSame(2, $noJsonAfterDashDecoded['exit_code']);
        } finally {
            if ($hadForceColor) {
                $_SERVER['FORCE_COLOR'] = $previousForceColor;
            } else {
                unset($_SERVER['FORCE_COLOR']);
            }
        }
    }

    public function testRegisterRejectsReservedGlobalOptionNamesAndShortcutsImmediately(): void
    {
        $makeCommand = static fn(string $name, OptionDefinition $option): CommandInterface => new class ($name, $option) implements CommandInterface {
            public function __construct(
                private string $commandName,
                private OptionDefinition $option,
            ) {}

            public function name(): string
            {
                return $this->commandName;
            }

            public function description(): string
            {
                return 'Command testing reserved option validation';
            }

            public function arguments(): array
            {
                return [];
            }

            public function options(): array
            {
                return [$this->option];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                return ExitCode::Ok;
            }
        };

        foreach (['help', 'quiet', 'silent', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction'] as $reservedName) {
            try {
                new CliApplication([$makeCommand('custom:bad-name', new OptionDefinition($reservedName))]);
                self::fail(sprintf('Expected InvalidArgumentException for reserved option "--%s".', $reservedName));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('--' . $reservedName, $e->getMessage());
            }
        }

        $app = new CliApplication();
        foreach (['h', 'q', 'v', 'V', 'n'] as $reservedShortcut) {
            try {
                $app->register($makeCommand('custom:bad-shortcut', new OptionDefinition('custom-opt', $reservedShortcut, acceptsValue: true)));
                self::fail(sprintf('Expected InvalidArgumentException for reserved shortcut "-%s".', $reservedShortcut));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('-' . $reservedShortcut, $e->getMessage());
            }
        }

        // Negatable option whose negated name collides with --no-interaction fails fast
        try {
            $app->register($makeCommand('custom:bad-negated', new OptionDefinition('interaction', null, 'Collides via --no-interaction', acceptsValue: false, default: true)));
            self::fail('Expected InvalidArgumentException for negatable option colliding with --no-interaction.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('--no-interaction', $e->getMessage());
        }

        // Non-negatable "interaction" flag (default: false) and value option do not collide
        $app->register($makeCommand('custom:ok-flag', new OptionDefinition('interaction', null, 'Safe non-negatable flag', acceptsValue: false, default: false)));
        $app->register($makeCommand('custom:ok-value', new OptionDefinition('interaction', null, 'Safe value option', acceptsValue: true)));
        self::assertSame(ExitCode::Ok, $this->runWithStreams($app, ['phrame', 'custom:ok-flag'])['exitCode']);
        self::assertSame(ExitCode::Ok, $this->runWithStreams($app, ['phrame', 'custom:ok-value'])['exitCode']);
    }

    public function testHelpAndVersionWithJsonEmitValidationErrorEnvelopeAndNoAnsi(): void
    {
        $registry = $this->createSampleRegistry();

        $defaultJsonCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'custom:defaultjson';
            }

            public function description(): string
            {
                return 'Default JSON command';
            }

            public function arguments(): array
            {
                return [];
            }

            public function options(): array
            {
                return [
                    new OptionDefinition('json', 'j', 'Output JSON by default', acceptsValue: false, default: true),
                ];
            }

            public function execute(CliInput $input, CliOutputInterface $output): ExitCode
            {
                $output->json(['ok' => true]);

                return ExitCode::Ok;
            }
        };

        $app = new CliApplication([
            new OpListCommand($registry),
            new OpDescribeCommand($registry),
            $defaultJsonCommand,
        ]);

        $hadForceColor = array_key_exists('FORCE_COLOR', $_SERVER);
        $previousForceColor = $hadForceColor ? $_SERVER['FORCE_COLOR'] : null;

        try {
            $_SERVER['FORCE_COLOR'] = '1';

            $rejectedCases = [
                ['phrame', 'op:list', '--help', '--json'],
                ['phrame', 'op:list', '-h', '--json'],
                ['phrame', '--help', '--json'],
                ['phrame', '-h', '--json'],
                ['phrame', 'help', 'op:list', '--json'],
                ['phrame', 'help', '--json'],
                ['phrame', '--version', '--json'],
                ['phrame', '-V', '--json'],
                ['phrame', 'op:list', '--version', '--json'],
                ['phrame', 'custom:defaultjson', '--help', '--json'],
                ['phrame', 'custom:defaultjson', '--help', '-j'],
            ];

            foreach ($rejectedCases as $argv) {
                $res = $this->runWithStreams($app, $argv);
                self::assertSame(ExitCode::ValidationError, $res['exitCode'], implode(' ', $argv));
                self::assertSame('', $res['stderr'], implode(' ', $argv));
                $decoded = $this->assertValidJsonWithoutAnsi($res['stdout']);
                self::assertFalse($decoded['ok'], implode(' ', $argv));
                self::assertSame(2, $decoded['exit_code'], implode(' ', $argv));
                $error = $this->assertArrayItem($decoded, 'error');
                self::assertSame('validation_error', $error['code'], implode(' ', $argv));
                self::assertIsString($error['message'], implode(' ', $argv));
                self::assertStringContainsString('--json', $error['message'], implode(' ', $argv));
            }

            // Human-mode help and version remain intact (including on default: true json commands when --json is not passed)
            $humanHelp = $this->runWithStreams($app, ['phrame', 'help', 'op:list']);
            self::assertSame(ExitCode::Ok, $humanHelp['exitCode']);
            self::assertStringContainsString('op:list', $humanHelp['stdout']);

            $humanVersion = $this->runWithStreams($app, ['phrame', '--version']);
            self::assertSame(ExitCode::Ok, $humanVersion['exitCode']);
            self::assertStringContainsString('PhrameCMS', $humanVersion['stdout']);
            self::assertStringContainsString('0.2.0', $humanVersion['stdout']);

            $humanVersionNoAnsi = $this->runWithStreams($app, ['phrame', '--version', '--no-ansi']);
            self::assertSame(ExitCode::Ok, $humanVersionNoAnsi['exitCode']);
            self::assertSame("PhrameCMS 0.2.0\n", $humanVersionNoAnsi['stdout']);

            $defaultJsonHelp = $this->runWithStreams($app, ['phrame', 'custom:defaultjson', '--help']);
            self::assertSame(ExitCode::Ok, $defaultJsonHelp['exitCode']);
            self::assertStringContainsString('custom:defaultjson', $defaultJsonHelp['stdout']);

            $defaultJsonVersion = $this->runWithStreams($app, ['phrame', 'custom:defaultjson', '--version']);
            self::assertSame(ExitCode::Ok, $defaultJsonVersion['exitCode']);
            self::assertStringContainsString('PhrameCMS', $defaultJsonVersion['stdout']);

            // '--help' and '--version' after '--' are positional arguments, not global flags
            $helpAfterDoubleDash = $this->runWithStreams($app, ['phrame', 'op:describe', '--json', '--', '--help']);
            self::assertSame(ExitCode::NotFound, $helpAfterDoubleDash['exitCode']);
            $helpAfterDashDecoded = $this->assertValidJsonWithoutAnsi($helpAfterDoubleDash['stdout']);
            self::assertSame('not_found', $this->assertArrayItem($helpAfterDashDecoded, 'error')['code']);

            $versionAfterDoubleDash = $this->runWithStreams($app, ['phrame', 'op:describe', '--json', '--', '--version']);
            self::assertSame(ExitCode::NotFound, $versionAfterDoubleDash['exitCode']);
            $versionAfterDashDecoded = $this->assertValidJsonWithoutAnsi($versionAfterDoubleDash['stdout']);
            self::assertSame('not_found', $this->assertArrayItem($versionAfterDashDecoded, 'error')['code']);
        } finally {
            if ($hadForceColor) {
                $_SERVER['FORCE_COLOR'] = $previousForceColor;
            } else {
                unset($_SERVER['FORCE_COLOR']);
            }
        }
    }

    public function testCommandExecutionScopesAmbientLogContextAndRestoresAfterSuccessAndFailure(): void
    {
        $logContext = new AmbientLogContextStore();
        $observed = new stdClass();
        $observed->snapshots = [];

        $inspectCommand = new class ($logContext, $observed) implements CommandInterface {
            public function __construct(
                private LogContextStoreInterface $logContext,
                private stdClass $observed,
            ) {}

            public function name(): string
            {
                return 'context:inspect';
            }

            public function description(): string
            {
                return 'Captures active ambient log context';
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
                /** @var list<array<string, string|int|float|bool>> $snapshots */
                $snapshots = $this->observed->snapshots;
                $snapshots[] = $this->logContext->all();
                $this->observed->snapshots = $snapshots;

                $this->logContext->set('transient', 'command-scope-only');

                if ($output->isJsonMode()) {
                    $output->json(['ok' => true]);
                } else {
                    $output->writeln('ok');
                }

                return ExitCode::Ok;
            }
        };

        $failingCommand = new class ($logContext) implements CommandInterface {
            public function __construct(
                private LogContextStoreInterface $logContext,
            ) {}

            public function name(): string
            {
                return 'context:fail';
            }

            public function description(): string
            {
                return 'Mutates ambient context and throws';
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
                $this->logContext->set('transient_failure', 'must-not-leak');

                throw new RuntimeException('Command failed after mutating ambient context');
            }
        };

        $app = new CliApplication(
            commands: [$inspectCommand, $failingCommand],
            logContext: $logContext,
        );

        // Starting from empty context: scoped during execution, cleanly empty afterward
        $firstRun = $this->runWithStreams($app, ['phrame', 'context:inspect', '--json']);
        self::assertSame(ExitCode::Ok, $firstRun['exitCode']);
        self::assertSame(['ok' => true], $this->assertValidJsonWithoutAnsi($firstRun['stdout']));
        self::assertSame([], $logContext->all());

        // Pre-existing outer context is preserved and restored after both success and exception
        $logContext->set('outer', 'kept');
        $logContext->set('transport', 'internal');

        $secondRun = $this->runWithStreams($app, ['phrame', 'context:inspect']);
        self::assertSame(ExitCode::Ok, $secondRun['exitCode']);
        self::assertSame(['outer' => 'kept', 'transport' => 'internal'], $logContext->all());

        $failedRun = $this->runWithStreams($app, ['phrame', 'context:fail', '--json']);
        self::assertSame(ExitCode::RuntimeError, $failedRun['exitCode']);
        self::assertSame(['outer' => 'kept', 'transport' => 'internal'], $logContext->all());

        /** @var list<array<string, string|int|float|bool>> $snapshots */
        $snapshots = $observed->snapshots;
        self::assertCount(2, $snapshots);

        self::assertSame('cli', $snapshots[0]['transport'] ?? null);
        self::assertIsString($snapshots[0]['correlation_id'] ?? null);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $snapshots[0]['correlation_id']);
        self::assertArrayNotHasKey('outer', $snapshots[0]);

        self::assertSame('cli', $snapshots[1]['transport'] ?? null);
        self::assertSame('kept', $snapshots[1]['outer'] ?? null);
        self::assertIsString($snapshots[1]['correlation_id'] ?? null);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $snapshots[1]['correlation_id']);
        self::assertNotSame($snapshots[0]['correlation_id'], $snapshots[1]['correlation_id']);
    }

    public function testUncaughtCommandExceptionsLogOnCliChannelWithoutCorruptingJsonStdout(): void
    {
        $logContext = new AmbientLogContextStore();
        $logRecords = new stdClass();
        $logRecords->entries = [];

        $stderrLogSink = fopen('php://memory', 'r+b');
        self::assertIsResource($stderrLogSink);

        $loggerFactory = new class ($logContext, $logRecords, $stderrLogSink) implements LoggerChannelFactoryInterface {
            /**
             * @param resource $stderrLogSink
             */
            public function __construct(
                private LogContextStoreInterface $logContext,
                private stdClass $logRecords,
                private mixed $stderrLogSink,
            ) {}

            public function channel(string $channel): LoggerInterface
            {
                $logContext = $this->logContext;
                $logRecords = $this->logRecords;
                $stderrLogSink = $this->stderrLogSink;

                return new class ($channel, $logContext, $logRecords, $stderrLogSink) extends AbstractLogger {
                    /**
                     * @param resource $stderrLogSink
                     */
                    public function __construct(
                        private string $channel,
                        private LogContextStoreInterface $logContext,
                        private stdClass $logRecords,
                        private mixed $stderrLogSink,
                    ) {}

                    /**
                     * @param array<mixed> $context
                     */
                    public function log($level, string|Stringable $message, array $context = []): void
                    {
                        $levelString = is_string($level) ? $level : get_debug_type($level);

                        /** @var list<array{channel: string, level: string, message: string, context: array<mixed>, ambient: array<string, string|int|float|bool>}> $entries */
                        $entries = $this->logRecords->entries;
                        $entries[] = [
                            'channel' => $this->channel,
                            'level' => $levelString,
                            'message' => (string) $message,
                            'context' => $context,
                            'ambient' => $this->logContext->all(),
                        ];
                        $this->logRecords->entries = $entries;

                        fwrite($this->stderrLogSink, sprintf("[%s.%s] %s\n", $this->channel, $levelString, (string) $message));
                    }
                };
            }
        };

        $runtimeException = new RuntimeException('Disk full while writing export');
        $fatalError = new Error('Unexpected internal error');
        $capturedCommandContext = new stdClass();
        $capturedCommandContext->correlationIds = [];

        $runtimeFailCommand = new class ($runtimeException, $logContext, $capturedCommandContext) implements CommandInterface {
            public function __construct(
                private RuntimeException $exception,
                private LogContextStoreInterface $logContext,
                private stdClass $capturedCommandContext,
            ) {}

            public function name(): string
            {
                return 'export:run';
            }

            public function description(): string
            {
                return 'Throws a RuntimeException';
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
                /** @var list<string> $ids */
                $ids = $this->capturedCommandContext->correlationIds;
                $correlationId = $this->logContext->all()['correlation_id'] ?? '';
                $ids[] = is_string($correlationId) ? $correlationId : '';
                $this->capturedCommandContext->correlationIds = $ids;

                throw $this->exception;
            }
        };

        $fatalFailCommand = new class ($fatalError, $logContext, $capturedCommandContext) implements CommandInterface {
            public function __construct(
                private Error $error,
                private LogContextStoreInterface $logContext,
                private stdClass $capturedCommandContext,
            ) {}

            public function name(): string
            {
                return 'export:fatal';
            }

            public function description(): string
            {
                return 'Throws an Error';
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
                /** @var list<string> $ids */
                $ids = $this->capturedCommandContext->correlationIds;
                $correlationId = $this->logContext->all()['correlation_id'] ?? '';
                $ids[] = is_string($correlationId) ? $correlationId : '';
                $this->capturedCommandContext->correlationIds = $ids;

                throw $this->error;
            }
        };

        $validationCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'export:validate';
            }

            public function description(): string
            {
                return 'Throws a ValidationException';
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
                throw new ValidationException('Invalid export format');
            }
        };

        $authCommand = new class implements CommandInterface {
            public function name(): string
            {
                return 'export:secret';
            }

            public function description(): string
            {
                return 'Throws an AuthorizationException';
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
                throw AuthorizationException::denied('cli', 'export.run', ['export.read']);
            }
        };

        $app = new CliApplication(
            commands: [$runtimeFailCommand, $fatalFailCommand, $validationCommand, $authCommand],
            loggerFactory: $loggerFactory,
            logContext: $logContext,
        );

        // 1. Uncaught RuntimeException in human mode logs on 'cli' channel at error level
        $humanResult = $this->runWithStreams($app, ['phrame', 'export:run']);
        self::assertSame(ExitCode::RuntimeError, $humanResult['exitCode']);
        self::assertSame('', $humanResult['stdout']);
        self::assertStringContainsString('Error [1]: Disk full while writing export', $humanResult['stderr']);
        self::assertSame([], $logContext->all());

        // 2. Uncaught Error in --json mode logs on 'cli' channel while stdout stays strictly valid JSON
        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        $jsonExitCode = $app->run(['phrame', 'export:fatal', '--json'], $stdout, $stderrLogSink);
        rewind($stdout);
        $jsonStdout = (string) stream_get_contents($stdout);

        self::assertSame(ExitCode::RuntimeError, $jsonExitCode);
        $decoded = $this->assertValidJsonWithoutAnsi($jsonStdout);
        self::assertFalse($decoded['ok']);
        self::assertSame(1, $decoded['exit_code']);
        $errorPayload = $this->assertArrayItem($decoded, 'error');
        self::assertSame('runtime_error', $errorPayload['code']);
        self::assertSame(Error::class, $errorPayload['type']);
        self::assertSame('Unexpected internal error', $errorPayload['message']);
        self::assertSame([], $logContext->all());

        // 3. Expected CLI rejections (validation, authorization, not found) do not emit error logs
        $validationResult = $this->runWithStreams($app, ['phrame', 'export:validate', '--json']);
        self::assertSame(ExitCode::ValidationError, $validationResult['exitCode']);
        $this->assertValidJsonWithoutAnsi($validationResult['stdout']);

        $authResult = $this->runWithStreams($app, ['phrame', 'export:secret', '--json']);
        self::assertSame(ExitCode::AuthorizationDenied, $authResult['exitCode']);
        $this->assertValidJsonWithoutAnsi($authResult['stdout']);

        $notFoundResult = $this->runWithStreams($app, ['phrame', 'missing:command', '--json']);
        self::assertSame(ExitCode::NotFound, $notFoundResult['exitCode']);
        $this->assertValidJsonWithoutAnsi($notFoundResult['stdout']);

        /** @var list<array{channel: string, level: string, message: string, context: array<mixed>, ambient: array<string, string|int|float|bool>}> $entries */
        $entries = $logRecords->entries;
        self::assertCount(2, $entries);

        /** @var list<string> $correlationIds */
        $correlationIds = $capturedCommandContext->correlationIds;
        self::assertCount(2, $correlationIds);

        self::assertSame('cli', $entries[0]['channel']);
        self::assertSame('error', $entries[0]['level']);
        self::assertSame('Unhandled exception in CLI command.', $entries[0]['message']);
        self::assertSame('export:run', $entries[0]['context']['command'] ?? null);
        self::assertSame($runtimeException, $entries[0]['context']['exception'] ?? null);
        self::assertSame('cli', $entries[0]['ambient']['transport'] ?? null);
        self::assertSame($correlationIds[0], $entries[0]['ambient']['correlation_id'] ?? null);

        self::assertSame('cli', $entries[1]['channel']);
        self::assertSame('error', $entries[1]['level']);
        self::assertSame('Unhandled exception in CLI command.', $entries[1]['message']);
        self::assertSame('export:fatal', $entries[1]['context']['command'] ?? null);
        self::assertSame($fatalError, $entries[1]['context']['exception'] ?? null);
        self::assertSame('cli', $entries[1]['ambient']['transport'] ?? null);
        self::assertSame($correlationIds[1], $entries[1]['ambient']['correlation_id'] ?? null);

        rewind($stderrLogSink);
        $sinkContent = (string) stream_get_contents($stderrLogSink);
        self::assertStringContainsString('[cli.error] Unhandled exception in CLI command.', $sinkContent);
    }

    public function testValidationErrorEnvelopeAlwaysEmitsSnakeCaseErrorsByPath(): void
    {
        $makeCommand = static fn(string $name, ValidationException $exception): CommandInterface => new class ($name, $exception) implements CommandInterface {
            public function __construct(
                private string $commandName,
                private ValidationException $exception,
            ) {}

            public function name(): string
            {
                return $this->commandName;
            }

            public function description(): string
            {
                return 'Throws a ValidationException';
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
                throw $this->exception;
            }
        };

        $snakeCaseException = new class ('Snake case validation error') extends ValidationException {
            /**
             * @return array<string, mixed>
             */
            public function toArray(): array
            {
                return [
                    'message' => $this->getMessage(),
                    'errors' => [['path' => 'title', 'message' => 'Required', 'keyword' => 'required']],
                    'errors_by_path' => ['title' => ['Required']],
                ];
            }
        };

        $legacyCamelCaseException = new class ('Legacy camelCase validation error') extends ValidationException {
            /**
             * @return array<string, mixed>
             */
            public function toArray(): array
            {
                return [
                    'message' => $this->getMessage(),
                    'errors' => [['path' => 'slug', 'message' => 'Invalid slug', 'keyword' => 'pattern']],
                    'errorsByPath' => ['slug' => ['Invalid slug']],
                ];
            }
        };

        $bothKeysException = new class ('Both keys validation error') extends ValidationException {
            /**
             * @return array<string, mixed>
             */
            public function toArray(): array
            {
                return [
                    'message' => $this->getMessage(),
                    'errors' => [['path' => 'name', 'message' => 'Canonical wins', 'keyword' => 'required']],
                    'errors_by_path' => ['name' => ['Canonical wins']],
                    'errorsByPath' => ['name' => ['Legacy ignored']],
                ];
            }
        };

        $app = new CliApplication([
            $makeCommand('val:snake', $snakeCaseException),
            $makeCommand('val:legacy', $legacyCamelCaseException),
            $makeCommand('val:both', $bothKeysException),
        ]);

        // 1. Canonical core#34 snake_case payload passes through unchanged
        $snakeRes = $this->runWithStreams($app, ['phrame', 'val:snake', '--json']);
        self::assertSame(ExitCode::ValidationError, $snakeRes['exitCode']);
        $snakeDecoded = $this->assertValidJsonWithoutAnsi($snakeRes['stdout']);
        self::assertFalse($snakeDecoded['ok']);
        self::assertSame(2, $snakeDecoded['exit_code']);
        self::assertArrayNotHasKey('exitCode', $snakeDecoded);
        $snakeValidation = $this->assertArrayItem($this->assertArrayItem($snakeDecoded, 'error'), 'validation');
        self::assertSame(['title' => ['Required']], $snakeValidation['errors_by_path']);
        self::assertArrayNotHasKey('errorsByPath', $snakeValidation);

        // 2. Legacy core 0.3.1/0.3.2 camelCase payload is normalized to snake_case
        $legacyRes = $this->runWithStreams($app, ['phrame', 'val:legacy', '--json']);
        self::assertSame(ExitCode::ValidationError, $legacyRes['exitCode']);
        $legacyDecoded = $this->assertValidJsonWithoutAnsi($legacyRes['stdout']);
        $legacyValidation = $this->assertArrayItem($this->assertArrayItem($legacyDecoded, 'error'), 'validation');
        self::assertSame(['slug' => ['Invalid slug']], $legacyValidation['errors_by_path']);
        self::assertArrayNotHasKey('errorsByPath', $legacyValidation);

        // 3. When both keys exist, canonical errors_by_path is preserved and errorsByPath is removed
        $bothRes = $this->runWithStreams($app, ['phrame', 'val:both', '--json']);
        self::assertSame(ExitCode::ValidationError, $bothRes['exitCode']);
        $bothDecoded = $this->assertValidJsonWithoutAnsi($bothRes['stdout']);
        $bothValidation = $this->assertArrayItem($this->assertArrayItem($bothDecoded, 'error'), 'validation');
        self::assertSame(['name' => ['Canonical wins']], $bothValidation['errors_by_path']);
        self::assertArrayNotHasKey('errorsByPath', $bothValidation);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{exitCode: ExitCode, stdout: string, stderr: string}
     */
    private function runWithStreams(CliApplication $app, array $argv): array
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $exitCode = $app->run($argv, $stdout, $stderr);

        rewind($stdout);
        rewind($stderr);

        return [
            'exitCode' => $exitCode,
            'stdout' => (string) stream_get_contents($stdout),
            'stderr' => (string) stream_get_contents($stderr),
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function assertValidJsonWithoutAnsi(string $stdout): array
    {
        self::assertStringNotContainsString("\e", $stdout);
        self::assertStringNotContainsString("\x1b", $stdout);

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function assertArrayItem(array $data, int|string $key): array
    {
        self::assertArrayHasKey($key, $data);
        $item = $data[$key];
        self::assertIsArray($item);

        return $item;
    }

    private function createSampleRegistry(): OperationRegistry
    {
        $createOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'content.create',
                    description: 'Create content',
                    inputSchema: [
                        'type' => 'object',
                        'required' => ['title'],
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'https://example.com/title'],
                        ],
                    ],
                    outputSchema: [
                        'type' => 'object',
                        'properties' => ['id' => ['type' => 'integer', 'description' => 'https://example.com/id']],
                    ],
                    requiredPermissions: ['content:write'],
                    mutatesState: true,
                    supportsDryRun: true,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: ['id' => 1]);
            }
        };

        $deleteOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'content.delete',
                    description: 'Delete content',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: ['content:delete'],
                    mutatesState: true,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult();
            }
        };

        $infoOp = new class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'system.info',
                    description: 'System info',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: [],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: ['status' => 'ok']);
            }
        };

        return new OperationRegistry([$createOp, $deleteOp, $infoOp]);
    }
}
