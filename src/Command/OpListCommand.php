<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Command;

use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Operation\OperationRegistry;

final readonly class OpListCommand implements CommandInterface
{
    public function __construct(
        private OperationRegistry $registry,
    ) {}

    public function name(): string
    {
        return 'op:list';
    }

    public function description(): string
    {
        return 'List all registered Core operations';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [];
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
        $operations = [];
        $rows = [];

        foreach ($this->registry->all() as $operation) {
            $meta = $operation->metadata();
            $operations[] = [
                'name' => $meta->name,
                'description' => $meta->description,
                'required_permissions' => $meta->requiredPermissions,
                'mutates_state' => $meta->mutatesState,
                'supports_dry_run' => $meta->supportsDryRun,
                'supports_idempotency_replay' => $meta->supportsIdempotencyReplay,
            ];
            $rows[] = [
                $meta->name,
                $meta->description,
                $meta->requiredPermissions === [] ? '-' : implode(', ', $meta->requiredPermissions),
                $meta->mutatesState ? 'yes' : 'no',
                $meta->supportsDryRun ? 'yes' : 'no',
            ];
        }

        if ($output->isJsonMode()) {
            $output->json($operations);

            return ExitCode::Ok;
        }

        if ($rows === []) {
            $output->writeln('No operations registered.');

            return ExitCode::Ok;
        }

        $output->table(['Name', 'Description', 'Permissions', 'Mutates State', 'Dry Run'], $rows);

        return ExitCode::Ok;
    }
}
