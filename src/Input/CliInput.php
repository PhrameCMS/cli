<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Input;

use InvalidArgumentException;

final readonly class CliInput
{
    /**
     * @param array<string, string|list<string>|null> $arguments
     * @param array<string, string|bool|list<string>|null> $options
     */
    public function __construct(
        public string $command,
        public array $arguments = [],
        public array $options = [],
        public bool $jsonMode = false,
    ) {
        if (trim($command) === '') {
            throw new InvalidArgumentException('Command name cannot be empty.');
        }
    }

    /**
     * @return string|list<string>|null
     */
    public function argument(string $name): string|array|null
    {
        return $this->arguments[$name] ?? null;
    }

    /**
     * @return string|bool|list<string>|null
     */
    public function option(string $name): string|bool|array|null
    {
        return $this->options[$name] ?? null;
    }

    public function flag(string $name): bool
    {
        $value = $this->options[$name] ?? false;
        if (is_bool($value)) {
            return $value;
        }

        throw new InvalidArgumentException(sprintf('Option "%s" is not a boolean flag.', $name));
    }
}
