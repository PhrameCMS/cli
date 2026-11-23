<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ContractBoundaryTest extends TestCase
{
    public function testPublicContractsHaveZeroSymfonyConsoleCoupling(): void
    {
        $srcRoot = dirname(__DIR__) . '/src';
        $pathsToCheck = [
            $srcRoot . '/ExitCode.php',
            $srcRoot . '/Output/CliOutputInterface.php',
        ];

        foreach (['Contract', 'Input'] as $subDir) {
            $dir = $srcRoot . '/' . $subDir;
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $pathsToCheck[] = $file->getPathname();
                }
            }
        }

        self::assertNotEmpty($pathsToCheck);

        foreach ($pathsToCheck as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Symfony\\Component\\Console',
                $contents,
                sprintf('File "%s" must not reference Symfony\\Component\\Console.', $path),
            );
        }
    }
}
