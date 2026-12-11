<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Bridge;

use InvalidArgumentException;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class SymfonyCommandAdapter extends Command
{
    public function __construct(
        private readonly CommandInterface $command,
    ) {
        parent::__construct($command->name());
    }

    protected function configure(): void
    {
        $this->setDescription($this->command->description());

        foreach ($this->command->arguments() as $argument) {
            $mode = $argument->required ? InputArgument::REQUIRED : InputArgument::OPTIONAL;
            if ($argument->isArray) {
                $mode |= InputArgument::IS_ARRAY;
            }

            $this->addArgument(
                name: $argument->name,
                mode: $mode,
                description: $argument->description,
                default: $argument->required ? null : $argument->default,
            );
        }

        foreach ($this->command->options() as $option) {
            if ($option->name === 'json' && $option->acceptsValue) {
                throw new InvalidArgumentException('Option "json" must be a boolean flag (acceptsValue: false).');
            }

            if ($option->acceptsValue) {
                $mode = InputOption::VALUE_REQUIRED;
                if ($option->isArray) {
                    $mode |= InputOption::VALUE_IS_ARRAY;
                }
                $default = $option->default;
            } elseif ($option->default === true) {
                $mode = InputOption::VALUE_NEGATABLE;
                $default = true;
            } else {
                $mode = InputOption::VALUE_NONE;
                $default = null;
            }

            $this->addOption(
                name: $option->name,
                shortcut: $option->shortcut,
                mode: $mode,
                description: $option->description,
                default: $default,
            );
        }

        if (!$this->getDefinition()->hasOption('json')) {
            $this->addOption(
                name: 'json',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Output result as strictly valid JSON',
            );
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $jsonMode = (bool) $input->getOption('json');

        $arguments = [];
        foreach ($this->command->arguments() as $definition) {
            $arguments[$definition->name] = self::normalizeArgumentValue(
                $definition,
                $input->getArgument($definition->name),
            );
        }

        $options = [];
        foreach ($this->command->options() as $definition) {
            $options[$definition->name] = self::normalizeOptionValue(
                $definition,
                $input->getOption($definition->name),
            );
        }

        $cliInput = new CliInput(
            command: $this->command->name(),
            arguments: $arguments,
            options: $options,
            jsonMode: $jsonMode,
        );

        $cliOutput = new SymfonyCliOutput($output, $jsonMode);

        return $this->command->execute($cliInput, $cliOutput)->value;
    }

    /**
     * @return string|list<string>|null
     */
    private static function normalizeArgumentValue(ArgumentDefinition $definition, mixed $raw): string|array|null
    {
        if ($definition->isArray) {
            return self::normalizeStringList($raw);
        }

        return is_scalar($raw) ? (string) $raw : null;
    }

    /**
     * @return string|bool|list<string>|null
     */
    private static function normalizeOptionValue(OptionDefinition $definition, mixed $raw): string|bool|array|null
    {
        if (!$definition->acceptsValue) {
            return (bool) $raw;
        }

        if ($definition->isArray) {
            return self::normalizeStringList($raw);
        }

        return is_scalar($raw) ? (string) $raw : null;
    }

    /**
     * @return list<string>
     */
    private static function normalizeStringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            $result[] = is_scalar($item) ? (string) $item : '';
        }

        return $result;
    }
}
