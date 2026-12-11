<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Bridge;

use PhrameCms\Cli\Output\CliOutputInterface;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class SymfonyCliOutput implements CliOutputInterface
{
    public function __construct(
        private OutputInterface $output,
        private bool $jsonMode = false,
        private ?OutputInterface $errorOutput = null,
    ) {}

    public function writeln(string $line): void
    {
        $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
    }

    public function error(string $line): void
    {
        $target = $this->errorOutput
            ?? ($this->output instanceof ConsoleOutputInterface ? $this->output->getErrorOutput() : $this->output);

        $target->writeln($line, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public function json(array $payload): void
    {
        $encoded = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $this->output->writeln($encoded, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function table(array $headers, array $rows): void
    {
        $table = new Table($this->output);
        $table->setHeaders($headers);
        $table->setRows($rows);
        $table->render();
    }

    public function isJsonMode(): bool
    {
        return $this->jsonMode;
    }
}
