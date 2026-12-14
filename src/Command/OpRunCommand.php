<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Command;

use JsonException;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use stdClass;

final readonly class OpRunCommand implements CommandInterface
{
    public function __construct(
        private OperationBus $operationBus,
        private ?LogContextStoreInterface $logContext = null,
    ) {}

    public function name(): string
    {
        return 'op:run';
    }

    public function description(): string
    {
        return 'Execute a registered Core operation through OperationBus';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [
            new ArgumentDefinition(
                name: 'operation',
                description: 'Registered operation name to execute',
                required: true,
            ),
        ];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [
            new OptionDefinition(
                name: 'input',
                shortcut: 'i',
                description: 'JSON object string of operation input',
                acceptsValue: true,
            ),
            new OptionDefinition(
                name: 'input-file',
                shortcut: 'f',
                description: 'Path to a JSON file containing operation input',
                acceptsValue: true,
            ),
            new OptionDefinition(
                name: 'dry-run',
                description: 'Execute in dry-run mode when supported by the operation',
                acceptsValue: false,
                default: false,
            ),
            new OptionDefinition(
                name: 'idempotency-key',
                description: 'Idempotency key for deduplicating live executions',
                acceptsValue: true,
            ),
            new OptionDefinition(
                name: 'actor-id',
                description: 'Actor identifier for execution context',
                acceptsValue: true,
                default: 'cli',
            ),
            new OptionDefinition(
                name: 'actor-type',
                description: 'Actor type (human, agent, or system)',
                acceptsValue: true,
                default: ActorType::Human->value,
            ),
            new OptionDefinition(
                name: 'scopes',
                description: 'Comma-separated permission scopes for the actor',
                acceptsValue: true,
            ),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $operationName = $input->argument('operation');
        if (!is_string($operationName) || trim($operationName) === '') {
            throw self::validationError('operation', 'Operation name must be a non-empty string.');
        }

        $operationInput = self::resolveInputPayload($input);
        $actor = self::resolveActor($input);
        $dryRun = $input->flag('dry-run');

        $idempotencyKey = $input->option('idempotency-key');
        if ($idempotencyKey !== null && (!is_string($idempotencyKey) || trim($idempotencyKey) === '')) {
            throw self::validationError('idempotency-key', 'Idempotency key must be a non-empty string when provided.');
        }

        $context = new ExecutionContext(
            actor: $actor,
            correlationId: $this->resolveCorrelationId(),
            dryRun: $dryRun,
            idempotencyKey: $idempotencyKey,
        );

        $result = $this->operationBus->execute(new OperationRequest(
            operation: $operationName,
            input: $operationInput,
            context: $context,
        ));

        $payload = [
            'ok' => true,
            'operation' => $operationName,
            'dry_run' => $result->dryRun,
            'target' => $result->target,
            'data' => $result->data,
            'diff' => $result->diff,
            'before_hash' => $result->beforeHash,
            'after_hash' => $result->afterHash,
            'meta' => $result->meta,
        ];

        if ($output->isJsonMode()) {
            $output->json($payload);

            return ExitCode::Ok;
        }

        $output->writeln(sprintf(
            'Operation "%s" executed successfully%s.',
            $operationName,
            $result->dryRun ? ' (dry-run)' : '',
        ));

        if ($result->target !== null) {
            $output->writeln(sprintf('Target: %s', $result->target));
        }

        if ($result->data !== []) {
            $output->writeln('Data: ' . json_encode(
                $result->data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ));
        }

        if ($result->diff !== null) {
            $output->writeln('Diff: ' . json_encode(
                $result->diff,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ));
        }

        return ExitCode::Ok;
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveInputPayload(CliInput $input): array
    {
        $inlineInput = $input->option('input');
        $inputFile = $input->option('input-file');

        if ($inlineInput !== null && $inputFile !== null) {
            throw self::validationError('input', 'Options --input and --input-file are mutually exclusive.');
        }

        if ($inputFile !== null) {
            if (!is_string($inputFile) || trim($inputFile) === '') {
                throw self::validationError('input-file', 'Option --input-file requires a non-empty file path.');
            }

            if (!is_file($inputFile) || !is_readable($inputFile)) {
                throw self::validationError('input-file', sprintf('Input file "%s" does not exist or is not readable.', $inputFile));
            }

            $rawJson = file_get_contents($inputFile);
            if ($rawJson === false) {
                throw self::validationError('input-file', sprintf('Failed to read input file "%s".', $inputFile));
            }
        } elseif ($inlineInput !== null) {
            if (!is_string($inlineInput)) {
                throw self::validationError('input', 'Option --input must be a JSON string.');
            }

            $rawJson = $inlineInput;
        } else {
            return [];
        }

        try {
            $decoded = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw self::validationError('input', sprintf('Invalid JSON input: %s', $e->getMessage()), $e);
        }

        if (!$decoded instanceof stdClass) {
            throw self::validationError('input', 'Operation input JSON must decode to a JSON object.');
        }

        /** @var array<array-key, mixed> $decodedArray */
        $decodedArray = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);

        $normalized = [];
        foreach ($decodedArray as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    private static function resolveActor(CliInput $input): CliActor
    {
        $actorIdRaw = $input->option('actor-id');
        if ($actorIdRaw === null) {
            $actorId = 'cli';
        } elseif (is_string($actorIdRaw) && trim($actorIdRaw) !== '') {
            $actorId = $actorIdRaw;
        } else {
            throw self::validationError('actor-id', 'Actor ID must be a non-empty string.');
        }

        $actorTypeRaw = $input->option('actor-type');
        $actorTypeValue = is_string($actorTypeRaw) ? $actorTypeRaw : ActorType::Human->value;
        $actorType = ActorType::tryFrom($actorTypeValue);
        if ($actorType === null) {
            throw self::validationError(
                'actor-type',
                sprintf('Invalid actor type "%s". Expected one of: human, agent, system.', $actorTypeValue),
            );
        }

        $scopesRaw = $input->option('scopes');
        $scopes = [];
        if (is_string($scopesRaw) && trim($scopesRaw) !== '') {
            $scopes = array_values(array_filter(
                array_map(trim(...), explode(',', $scopesRaw)),
                static fn(string $scope): bool => $scope !== '',
            ));
        }

        return new CliActor($actorId, $actorType, $scopes);
    }

    private static function validationError(string $path, string $message, ?JsonException $previous = null): ValidationException
    {
        return ValidationException::fromResult(
            result: ValidationResult::invalid([
                new ValidationError(
                    path: $path,
                    message: $message,
                    keyword: 'cli',
                ),
            ]),
            message: $message,
            previous: $previous,
        );
    }

    private function resolveCorrelationId(): string
    {
        $ambientCorrelationId = $this->logContext?->all()['correlation_id'] ?? null;

        if (is_string($ambientCorrelationId) && trim($ambientCorrelationId) !== '') {
            return $ambientCorrelationId;
        }

        return self::generateCorrelationId();
    }

    private static function generateCorrelationId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
