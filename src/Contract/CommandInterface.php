<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Contract;

use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;

/**
 * Vendor-neutral CLI command contract discovered via the `phrame.cli_command` service tag.
 */
interface CommandInterface
{
    public function name(): string;

    public function description(): string;

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array;

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array;

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode;
}
