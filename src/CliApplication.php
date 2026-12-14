<?php

declare(strict_types=1);

namespace PhrameCms\Cli;

use InvalidArgumentException;
use JsonException;
use PhrameCms\Cli\Bridge\StreamConsoleOutput;
use PhrameCms\Cli\Bridge\SymfonyCliOutput;
use PhrameCms\Cli\Bridge\SymfonyCommandAdapter;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Exception\InvalidArgumentException as SymfonyInvalidArgumentException;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RuntimeException as SymfonyRuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class CliApplication
{
    public const string COMMAND_TAG = 'phrame.cli_command';
    public const string LOG_CHANNEL = 'cli';

    private readonly Application $application;

    private readonly InputDefinition $baseDefinition;

    /**
     * @param iterable<CommandInterface> $commands
     */
    public function __construct(
        iterable $commands = [],
        string $name = 'PhrameCMS',
        string $version = '0.2.0',
        private readonly ?LoggerChannelFactoryInterface $loggerFactory = null,
        private readonly ?LogContextStoreInterface $logContext = null,
    ) {
        $this->application = new Application($name, $version);
        $this->application->setAutoExit(false);
        $this->application->setCatchExceptions(false);
        $this->application->setCatchErrors(false);
        $this->baseDefinition = $this->application->getDefinition();

        foreach ($commands as $command) {
            if (!$command instanceof CommandInterface) {
                throw new InvalidArgumentException(sprintf(
                    'CLI command must implement %s, got %s.',
                    CommandInterface::class,
                    get_debug_type($command),
                ));
            }

            $this->register($command);
        }
    }

    public function register(CommandInterface $command): void
    {
        $this->assertNoReservedOptionCollisions($command);
        $this->application->addCommand(new SymfonyCommandAdapter($command));
    }

    /**
     * @param list<string> $argv Command-line arguments including program name at index 0
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function run(array $argv, mixed $stdout = null, mixed $stderr = null): ExitCode
    {
        $stdoutStream = self::resolveStream($stdout, 'php://stdout', 'stdout');
        $stderrStream = self::resolveStream($stderr, 'php://stderr', 'stderr');
        $execute = fn(): ExitCode => $this->executeRun($argv, $stdoutStream, $stderrStream);

        if ($this->logContext === null) {
            return $execute();
        }

        return $this->logContext->with([
            'transport' => 'cli',
            'correlation_id' => self::generateCorrelationId(),
        ], $execute);
    }

    /**
     * @param list<string> $argv
     * @param resource $stdoutStream
     * @param resource $stderrStream
     */
    private function executeRun(array $argv, mixed $stdoutStream, mixed $stderrStream): ExitCode
    {
        $input = new ArgvInput($argv);
        $matchedCommand = $this->findMatchedCommand($argv);
        $isVersionRequest = $input->hasParameterOption(['--version', '-V'], true);
        $isHelpFlagRequest = $input->hasParameterOption(['--help', '-h'], true);
        $isHelpCommandRequest = $matchedCommand instanceof HelpCommand;
        $jsonMode = $this->resolveJsonMode(
            $argv,
            $matchedCommand,
            $isVersionRequest || $isHelpFlagRequest,
        );

        $consoleOutput = new StreamConsoleOutput(
            stdout: $stdoutStream,
            stderr: $stderrStream,
            decorated: $jsonMode ? false : null,
        );

        try {
            $this->application->setDefinition(clone $this->baseDefinition);

            if ($jsonMode) {
                $input->setInteractive(false);

                if ($isVersionRequest) {
                    throw new ValidationException('Option "--json" is not supported with "--version" / "-V".');
                }

                if ($isHelpFlagRequest) {
                    throw new ValidationException('Option "--json" is not supported with "--help" / "-h".');
                }

                if ($isHelpCommandRequest) {
                    throw new ValidationException('Option "--json" is not supported with the "help" command.');
                }
            }

            $rawExitCode = $this->application->run($input, $consoleOutput);
            $exitCode = ExitCode::tryFrom($rawExitCode) ?? ($rawExitCode === 0 ? ExitCode::Ok : ExitCode::RuntimeError);

            if ($jsonMode && $exitCode !== ExitCode::Ok && !$consoleOutput->hasWritten()) {
                $consoleOutput->setDecorated(false);
                (new SymfonyCliOutput($consoleOutput, true))->json([
                    'ok' => false,
                    'exit_code' => $exitCode->value,
                    'error' => [
                        'code' => self::errorCodeLabel($exitCode),
                        'type' => 'cli_error',
                        'message' => sprintf('Command failed with exit code %d.', $exitCode->value),
                    ],
                ]);
            }

            return $exitCode;
        } catch (Throwable $e) {
            $exitCode = self::mapExceptionToExitCode($e);

            if ($exitCode === ExitCode::RuntimeError) {
                $this->cliLogger()?->error('Unhandled exception in CLI command.', [
                    'command' => $matchedCommand?->getName(),
                    'exception' => $e,
                ]);
            }

            if ($jsonMode) {
                $consoleOutput->setDecorated(false);
                $cliOutput = new SymfonyCliOutput($consoleOutput, true);

                try {
                    $cliOutput->json(self::formatJsonError($e, $exitCode));
                } catch (JsonException) {
                    $cliOutput->json([
                        'ok' => false,
                        'exit_code' => $exitCode->value,
                        'error' => [
                            'code' => self::errorCodeLabel($exitCode),
                            'type' => $e::class,
                            'message' => $e->getMessage(),
                        ],
                    ]);
                }
            } else {
                $consoleOutput->getErrorOutput()->writeln(
                    sprintf('Error [%d]: %s', $exitCode->value, $e->getMessage()),
                    OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET,
                );
            }

            return $exitCode;
        }
    }

    private function cliLogger(): ?LoggerInterface
    {
        return $this->loggerFactory?->channel(self::LOG_CHANNEL);
    }

    private static function generateCorrelationId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function assertNoReservedOptionCollisions(CommandInterface $command): void
    {
        foreach ($command->options() as $option) {
            if ($this->baseDefinition->hasOption($option->name) || $this->baseDefinition->hasNegation($option->name)) {
                throw new InvalidArgumentException(sprintf(
                    'Command "%s" defines option "--%s", which collides with a reserved global CLI option.',
                    $command->name(),
                    $option->name,
                ));
            }

            if (!$option->acceptsValue && $option->default === true && $this->baseDefinition->hasOption('no-' . $option->name)) {
                throw new InvalidArgumentException(sprintf(
                    'Command "%s" defines negatable option "--%s", whose negated form "--no-%s" collides with a reserved global CLI option.',
                    $command->name(),
                    $option->name,
                    $option->name,
                ));
            }

            if ($option->shortcut !== null && $this->baseDefinition->hasShortcut($option->shortcut)) {
                throw new InvalidArgumentException(sprintf(
                    'Command "%s" defines shortcut "-%s" on option "--%s", which collides with a reserved global CLI shortcut.',
                    $command->name(),
                    $option->shortcut,
                    $option->name,
                ));
            }
        }
    }

    /**
     * @return resource
     */
    private static function resolveStream(mixed $stream, string $defaultUri, string $label): mixed
    {
        if ($stream === null) {
            $opened = fopen($defaultUri, 'wb');
            if ($opened === false) {
                throw new RuntimeException(sprintf('Unable to open default %s stream "%s".', $label, $defaultUri));
            }

            return $opened;
        }

        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException(sprintf('Invalid %s stream provided; expected a stream resource.', $label));
        }

        return $stream;
    }

    /**
     * @param list<string> $argv
     */
    private function resolveJsonMode(array $argv, ?Command $matchedCommand, bool $ignoreDefault): bool
    {
        $shortcut = null;
        $negatable = false;
        $default = false;
        $valueShortcuts = [];

        if ($matchedCommand instanceof SymfonyCommandAdapter) {
            $definition = $matchedCommand->getNativeDefinition();
            $jsonOption = $definition->getOption('json');
            $shortcut = $jsonOption->getShortcut();
            $negatable = $jsonOption->isNegatable();
            $default = $ignoreDefault ? false : (bool) $jsonOption->getDefault();

            foreach ($definition->getOptions() as $option) {
                $optionShortcut = $option->getShortcut();
                if ($option->acceptValue() && $optionShortcut !== null) {
                    $valueShortcuts[$optionShortcut] = true;
                }
            }
        }

        $jsonMode = $default;

        foreach (array_slice($argv, 1) as $token) {
            if ($token === '--') {
                break;
            }

            if ($token === '--json') {
                $jsonMode = true;
                continue;
            }

            if ($negatable && $token === '--no-json') {
                $jsonMode = false;
                continue;
            }

            if ($shortcut !== null && str_starts_with($token, '-') && !str_starts_with($token, '--')) {
                $chars = substr($token, 1);
                $len = strlen($chars);
                for ($i = 0; $i < $len; ++$i) {
                    $char = $chars[$i];
                    if ($char === $shortcut) {
                        $jsonMode = true;
                        break;
                    }

                    if (isset($valueShortcuts[$char])) {
                        break;
                    }
                }
            }
        }

        return $jsonMode;
    }

    /**
     * @param list<string> $argv
     */
    private function findMatchedCommand(array $argv): ?Command
    {
        $probeInput = new ArgvInput($argv);
        try {
            $probeInput->bind($this->baseDefinition);
        } catch (Throwable) {
            // Ignore option/argument binding errors while probing for the command name
        }

        $commandName = $probeInput->getFirstArgument();
        if ($commandName === null || $commandName === '') {
            return null;
        }

        try {
            return $this->application->find($commandName);
        } catch (Throwable) {
            return null;
        }
    }

    private static function mapExceptionToExitCode(Throwable $e): ExitCode
    {
        return match (true) {
            $e instanceof ValidationException => ExitCode::ValidationError,
            $e instanceof AuthorizationException => ExitCode::AuthorizationDenied,
            $e instanceof OperationNotFoundException,
            $e instanceof CommandNotFoundException => ExitCode::NotFound,
            $e instanceof InvalidOptionException,
            $e instanceof SymfonyInvalidArgumentException,
            $e instanceof SymfonyRuntimeException => ExitCode::ValidationError,
            default => ExitCode::RuntimeError,
        };
    }

    private static function errorCodeLabel(ExitCode $exitCode): string
    {
        return match ($exitCode) {
            ExitCode::Ok => 'ok',
            ExitCode::RuntimeError => 'runtime_error',
            ExitCode::ValidationError => 'validation_error',
            ExitCode::AuthorizationDenied => 'authorization_denied',
            ExitCode::NotFound => 'not_found',
        };
    }

    /**
     * @return array{
     *     ok: false,
     *     exit_code: int,
     *     error: array<string, mixed>,
     * }
     */
    private static function formatJsonError(Throwable $e, ExitCode $exitCode): array
    {
        $error = [
            'code' => self::errorCodeLabel($exitCode),
            'type' => $e::class,
            'message' => $e->getMessage(),
        ];

        if ($e instanceof ValidationException) {
            $validation = $e->toArray();
            if (array_key_exists('errorsByPath', $validation)) {
                $validation['errors_by_path'] ??= $validation['errorsByPath'];
                unset($validation['errorsByPath']);
            }

            $error['validation'] = $validation;
        }

        if ($e instanceof AuthorizationException) {
            $error['required_permissions'] = $e->requiredPermissions();
        }

        return [
            'ok' => false,
            'exit_code' => $exitCode->value,
            'error' => $error,
        ];
    }
}
