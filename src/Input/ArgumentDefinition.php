<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Input;

use InvalidArgumentException;

final readonly class ArgumentDefinition
{
    public function __construct(
        public string $name,
        public string $description = '',
        public bool $required = true,
        public ?string $default = null,
        public bool $isArray = false,
    ) {
        if ($name === '' || str_starts_with($name, '-') || preg_match('/\s/', $name) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid CLI argument name "%s".', $name));
        }

        if ($required && $default !== null) {
            throw new InvalidArgumentException(sprintf('Required argument "%s" cannot define a default value.', $name));
        }

        if ($isArray && $default !== null) {
            throw new InvalidArgumentException(sprintf('Array argument "%s" cannot define a string default value.', $name));
        }
    }
}
