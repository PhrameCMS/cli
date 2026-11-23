<?php

declare(strict_types=1);

namespace PhrameCms\Cli;

enum ExitCode: int
{
    case Ok = 0;
    case RuntimeError = 1;
    case ValidationError = 2;
    case AuthorizationDenied = 3;
    case NotFound = 4;
}
