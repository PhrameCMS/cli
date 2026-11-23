<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Input;

use InvalidArgumentException;

final readonly class OptionDefinition
{
    /**
     * @param string|bool|list<string>|null $default
     */
    public function __construct(
        public string $name,
        public ?string $shortcut = null,
        public string $description = '',
        public bool $acceptsValue = false,
        public bool $isArray = false,
        public string|bool|array|null $default = null,
    ) {
        if ($name === '' || str_starts_with($name, '-') || preg_match('/\s/', $name) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid CLI option name "%s".', $name));
        }

        if ($shortcut !== null && (strlen($shortcut) !== 1 || $shortcut === '-' || preg_match('/\s/', $shortcut) === 1)) {
            throw new InvalidArgumentException(sprintf('Invalid shortcut "%s" for option "%s"; must be a single non-whitespace character.', $shortcut, $name));
        }

        if ($isArray && !$acceptsValue) {
            throw new InvalidArgumentException(sprintf('Array option "%s" must accept a value.', $name));
        }

        if (!$acceptsValue && $default !== null && !is_bool($default)) {
            throw new InvalidArgumentException(sprintf('Flag option "%s" cannot define a non-boolean default value.', $name));
        }

        if ($acceptsValue && is_bool($default)) {
            throw new InvalidArgumentException(sprintf('Value option "%s" cannot define a boolean default value.', $name));
        }

        if ($isArray && $default !== null && !is_array($default)) {
            throw new InvalidArgumentException(sprintf('Array option "%s" default value must be a list of strings or null.', $name));
        }

        if (!$isArray && is_array($default)) {
            throw new InvalidArgumentException(sprintf('Non-array option "%s" cannot define an array default value.', $name));
        }
    }
}
