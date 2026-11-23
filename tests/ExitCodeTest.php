<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\ExitCode;

final class ExitCodeTest extends TestCase
{
    public function testExitCodeIntegerValues(): void
    {
        self::assertSame(0, ExitCode::Ok->value);
        self::assertSame(1, ExitCode::RuntimeError->value);
        self::assertSame(2, ExitCode::ValidationError->value);
        self::assertSame(3, ExitCode::AuthorizationDenied->value);
        self::assertSame(4, ExitCode::NotFound->value);
        self::assertCount(5, ExitCode::cases());
    }
}
