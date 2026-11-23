<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Bridge;

use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * @internal Splits stdout and stderr across injectable PHP stream resources.
 */
final class StreamConsoleOutput extends StreamOutput implements ConsoleOutputInterface
{
    private OutputInterface $errorOutput;

    /** @var array<ConsoleSectionOutput> */
    private array $sections = [];

    private bool $hasWritten = false;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct($stdout, $stderr, int $verbosity = self::VERBOSITY_NORMAL, ?bool $decorated = null)
    {
        parent::__construct($stdout, $verbosity, $decorated);
        $this->errorOutput = new StreamOutput($stderr, $verbosity, $decorated);
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->errorOutput;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        $this->errorOutput = $error;
    }

    public function section(): ConsoleSectionOutput
    {
        return new ConsoleSectionOutput(
            $this->getStream(),
            $this->sections,
            $this->getVerbosity(),
            $this->isDecorated(),
            $this->getFormatter(),
        );
    }

    public function setDecorated(bool $decorated): void
    {
        parent::setDecorated($decorated);
        $this->errorOutput->setDecorated($decorated);
    }

    public function setFormatter(OutputFormatterInterface $formatter): void
    {
        parent::setFormatter($formatter);
        $this->errorOutput->setFormatter($formatter);
    }

    public function setVerbosity(int $level): void
    {
        parent::setVerbosity($level);
        $this->errorOutput->setVerbosity($level);
    }

    public function hasWritten(): bool
    {
        return $this->hasWritten;
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $this->hasWritten = true;
        parent::doWrite($message, $newline);
    }
}
