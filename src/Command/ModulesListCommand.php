<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Command;

use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Kernel;

final readonly class ModulesListCommand implements CommandInterface
{
    public function __construct(
        private Kernel $kernel,
    ) {}

    public function name(): string
    {
        return 'modules:list';
    }

    public function description(): string
    {
        return 'List booted PhrameCMS modules in resolved dependency order';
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
        $modules = [];
        $rows = [];

        foreach ($this->kernel->modules() as $module) {
            $dependencies = $module->dependencies();
            $modules[] = [
                'name' => $module->name(),
                'dependencies' => $dependencies,
                'class' => $module::class,
            ];
            $rows[] = [
                $module->name(),
                $dependencies === [] ? '-' : implode(', ', $dependencies),
                $module::class,
            ];
        }

        if ($output->isJsonMode()) {
            $output->json($modules);

            return ExitCode::Ok;
        }

        if ($rows === []) {
            $output->writeln('No modules registered.');

            return ExitCode::Ok;
        }

        $output->table(['Name', 'Dependencies', 'Class'], $rows);

        return ExitCode::Ok;
    }
}
