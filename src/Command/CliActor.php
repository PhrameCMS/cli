<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Command;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Security\ActorType;

/**
 * @internal Actor value object constructed from CLI options for OperationBus execution.
 */
final readonly class CliActor implements ActorInterface
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        private string $id,
        private ActorType $type,
        private array $scopes = [],
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function type(): ActorType
    {
        return $this->type;
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    public function onBehalfOf(): ?string
    {
        return null;
    }

    public function sessionId(): ?string
    {
        return null;
    }
}
