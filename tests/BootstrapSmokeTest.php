<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use PhrameCms\Core\Contract\ModuleInterface;
use Symfony\Component\Console\Application;

final class BootstrapSmokeTest extends TestCase
{
    public function testAutoloaderRegistersCliNamespacesAndDependencies(): void
    {
        $autoloader = require dirname(__DIR__) . '/vendor/autoload.php';
        self::assertInstanceOf(ClassLoader::class, $autoloader);

        $psr4 = $autoloader->getPrefixesPsr4();
        self::assertArrayHasKey('PhrameCms\\Cli\\', $psr4);
        self::assertArrayHasKey('PhrameCms\\Cli\\Tests\\', $psr4);

        self::assertNotFalse($autoloader->findFile(ModuleInterface::class));
        self::assertNotFalse($autoloader->findFile(Application::class));
    }
}
