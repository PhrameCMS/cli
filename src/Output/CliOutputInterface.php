<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Output;

interface CliOutputInterface
{
    public function writeln(string $line): void;

    public function error(string $line): void;

    /**
     * @param array<array-key, mixed> $payload
     */
    public function json(array $payload): void;

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function table(array $headers, array $rows): void;

    public function isJsonMode(): bool;
}
