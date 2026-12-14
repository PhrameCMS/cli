<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Command;

use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\OperationRegistry;

final readonly class OpDescribeCommand implements CommandInterface
{
    public function __construct(
        private OperationRegistry $registry,
    ) {}

    public function name(): string
    {
        return 'op:describe';
    }

    public function description(): string
    {
        return 'Print full metadata and schemas for a registered Core operation';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [
            new ArgumentDefinition(
                name: 'operation',
                description: 'Registered operation name',
                required: true,
            ),
        ];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $operationName = $input->argument('operation');
        if (!is_string($operationName) || trim($operationName) === '') {
            throw new ValidationException('Operation name must be a non-empty string.');
        }

        $metadata = $this->registry->get($operationName)->metadata();

        $payload = [
            'name' => $metadata->name,
            'description' => $metadata->description,
            'required_permissions' => $metadata->requiredPermissions,
            'mutates_state' => $metadata->mutatesState,
            'supports_dry_run' => $metadata->supportsDryRun,
            'supports_idempotency_replay' => $metadata->supportsIdempotencyReplay,
            'input_schema' => $metadata->inputSchema,
            'output_schema' => $metadata->outputSchema,
        ];

        if ($output->isJsonMode()) {
            $output->json($payload);

            return ExitCode::Ok;
        }

        $output->writeln(sprintf('Operation: %s', $metadata->name));
        $output->writeln(sprintf('Description: %s', $metadata->description));
        $output->writeln(sprintf(
            'Required Permissions: %s',
            $metadata->requiredPermissions === [] ? 'none' : implode(', ', $metadata->requiredPermissions),
        ));
        $output->writeln(sprintf('Mutates State: %s', $metadata->mutatesState ? 'yes' : 'no'));
        $output->writeln(sprintf('Supports Dry Run: %s', $metadata->supportsDryRun ? 'yes' : 'no'));
        $output->writeln(sprintf('Supports Idempotency Replay: %s', $metadata->supportsIdempotencyReplay ? 'yes' : 'no'));
        $output->writeln('Input Schema:');
        $output->writeln(json_encode(
            $metadata->inputSchema,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ));
        $output->writeln('Output Schema:');
        $output->writeln(json_encode(
            $metadata->outputSchema,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ));

        return ExitCode::Ok;
    }
}
