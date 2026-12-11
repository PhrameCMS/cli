<?php

declare(strict_types=1);

namespace PhrameCms\Cli\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use PhrameCms\Cli\Bridge\StreamConsoleOutput;
use PhrameCms\Cli\Bridge\SymfonyCliOutput;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

final class SymfonyCliOutputTest extends TestCase
{
    public function testWritelnAndErrorRouteToStdoutAndStderrRespectively(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $consoleOutput = new StreamConsoleOutput($stdout, $stderr, decorated: false);
        $cliOutput = new SymfonyCliOutput($consoleOutput, jsonMode: false);

        self::assertFalse($cliOutput->isJsonMode());

        $cliOutput->writeln('hello <info>world</info>');
        $cliOutput->error('diagnostic <error>failure</error>');

        rewind($stdout);
        rewind($stderr);

        self::assertSame("hello <info>world</info>\n", stream_get_contents($stdout));
        self::assertSame("diagnostic <error>failure</error>\n", stream_get_contents($stderr));
    }

    public function testErrorFallsBackToProvidedErrorOutputOrPrimaryOutput(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $primary = new StreamOutput($stdout, decorated: false);
        $explicitErr = new StreamOutput($stderr, decorated: false);

        $withExplicitErr = new SymfonyCliOutput($primary, jsonMode: false, errorOutput: $explicitErr);
        $withExplicitErr->error('to explicit stderr');

        $withoutConsole = new SymfonyCliOutput($primary, jsonMode: false);
        $withoutConsole->error('fallback primary');

        rewind($stdout);
        rewind($stderr);

        self::assertSame("to explicit stderr\n", stream_get_contents($stderr));
        self::assertSame("fallback primary\n", stream_get_contents($stdout));
    }

    public function testJsonEmitsStrictlyValidRawJsonEvenWhenOutputIsDecorated(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);

        $decoratedOutput = new StreamOutput($stdout, decorated: true);
        $cliOutput = new SymfonyCliOutput($decoratedOutput, jsonMode: true);

        self::assertTrue($cliOutput->isJsonMode());

        $payload = [
            'status' => 'ok',
            'tag' => '<info>raw-preserved</info>',
            'unicode' => 'æøå',
            'url' => 'https://github.com/PhrameCMS/cli',
        ];
        $cliOutput->json($payload);

        rewind($stdout);
        $raw = stream_get_contents($stdout);
        self::assertIsString($raw);
        self::assertStringNotContainsString("\e", $raw);
        self::assertStringContainsString('<info>raw-preserved</info>', $raw);
        self::assertStringContainsString('https://github.com/PhrameCMS/cli', $raw);
        self::assertStringContainsString('æøå', $raw);

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($payload, $decoded);
    }

    public function testJsonSubstitutesInvalidUtf8Bytes(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);

        $output = new StreamOutput($stdout, decorated: false);
        $cliOutput = new SymfonyCliOutput($output, jsonMode: true);

        $cliOutput->json([
            'message' => "bad\x80\xffbytes",
        ]);

        rewind($stdout);
        $raw = stream_get_contents($stdout);
        self::assertIsString($raw);

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['message' => "bad\u{FFFD}\u{FFFD}bytes"], $decoded);
    }

    public function testErrorAndJsonEmitUnderQuietVerbosity(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $consoleOutput = new StreamConsoleOutput($stdout, $stderr, OutputInterface::VERBOSITY_QUIET, decorated: false);
        $cliOutput = new SymfonyCliOutput($consoleOutput, jsonMode: true);

        $cliOutput->writeln('suppressed-normal-line');
        $cliOutput->error('visible-quiet-error');
        $cliOutput->json(['ok' => true]);

        rewind($stdout);
        rewind($stderr);

        $stdoutContent = stream_get_contents($stdout);
        $stderrContent = stream_get_contents($stderr);
        self::assertIsString($stdoutContent);
        self::assertIsString($stderrContent);
        self::assertStringNotContainsString('suppressed-normal-line', $stdoutContent);
        self::assertSame(['ok' => true], json_decode($stdoutContent, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame("visible-quiet-error\n", $stderrContent);
    }

    public function testTableRendersFormattedRows(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);

        $output = new StreamOutput($stdout, decorated: false);
        $cliOutput = new SymfonyCliOutput($output, jsonMode: false);

        $cliOutput->table(['Name', 'State'], [['phrame.cli', 'booted']]);

        rewind($stdout);
        $rendered = stream_get_contents($stdout);
        self::assertIsString($rendered);
        self::assertStringContainsString('Name', $rendered);
        self::assertStringContainsString('State', $rendered);
        self::assertStringContainsString('phrame.cli', $rendered);
        self::assertStringContainsString('booted', $rendered);
    }

    public function testStreamConsoleOutputForwardsDecorationFormatterVerbosityAndErrorOutput(): void
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        $customStderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        self::assertIsResource($customStderr);

        $consoleOutput = new StreamConsoleOutput($stdout, $stderr, decorated: false);
        self::assertFalse($consoleOutput->hasWritten());

        $consoleOutput->setDecorated(true);
        self::assertTrue($consoleOutput->isDecorated());
        self::assertTrue($consoleOutput->getErrorOutput()->isDecorated());

        $formatter = new OutputFormatter(true);
        $consoleOutput->setFormatter($formatter);
        self::assertSame($formatter, $consoleOutput->getFormatter());
        self::assertSame($formatter, $consoleOutput->getErrorOutput()->getFormatter());

        $consoleOutput->setVerbosity(OutputInterface::VERBOSITY_VERBOSE);
        self::assertSame(OutputInterface::VERBOSITY_VERBOSE, $consoleOutput->getVerbosity());
        self::assertSame(OutputInterface::VERBOSITY_VERBOSE, $consoleOutput->getErrorOutput()->getVerbosity());

        $section = $consoleOutput->section();
        $section->writeln('section line');
        $consoleOutput->writeln('direct line');
        self::assertTrue($consoleOutput->hasWritten());

        $replacementErr = new StreamOutput($customStderr, decorated: false);
        $consoleOutput->setErrorOutput($replacementErr);
        self::assertSame($replacementErr, $consoleOutput->getErrorOutput());
    }
}
