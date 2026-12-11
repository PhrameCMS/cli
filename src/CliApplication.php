<?php

declare(strict_types=1);

namespace PhrameCms\Cli;

use InvalidArgumentException;
use JsonException;
use PhrameCms\Cli\Bridge\StreamConsoleOutput;
use PhrameCms\Cli\Bridge\SymfonyCliOutput;
use PhrameCms\Cli\Bridge\SymfonyCommandAdapter;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use RuntimeException;
use Symfony\Component\Console\Application;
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

    private readonly Application $application;

    private readonly InputDefinition $baseDefinition;

    /**
     * @param iterable<CommandInterface> $commands
     */
    public function __construct(
        iterable $commands = [],
        string $name = 'PhrameCMS',
        string $version = '0.1.0',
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
        $jsonMode = self::hasJsonFlag($argv);

        $consoleOutput = new StreamConsoleOutput(
            stdout: $stdoutStream,
            stderr: $stderrStream,
            decorated: $jsonMode ? false : null,
        );

        try {
            $this->application->setDefinition(clone $this->baseDefinition);

            $input = new ArgvInput($argv);
            if ($jsonMode) {
                $input->setInteractive(false);
            }

            $rawExitCode = $this->application->run($input, $consoleOutput);
            $exitCode = ExitCode::tryFrom($rawExitCode) ?? ($rawExitCode === 0 ? ExitCode::Ok : ExitCode::RuntimeError);

            if ($jsonMode && $exitCode !== ExitCode::Ok && !$consoleOutput->hasWritten()) {
                $consoleOutput->setDecorated(false);
                (new SymfonyCliOutput($consoleOutput, true))->json([
                    'ok' => false,
                    'exitCode' => $exitCode->value,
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

            if ($jsonMode) {
                $consoleOutput->setDecorated(false);
                $cliOutput = new SymfonyCliOutput($consoleOutput, true);

                try {
                    $cliOutput->json(self::formatJsonError($e, $exitCode));
                } catch (JsonException) {
                    $cliOutput->json([
                        'ok' => false,
                        'exitCode' => $exitCode->value,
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
                    OutputInterface::OUTPUT_RAW,
                );
            }

            return $exitCode;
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
    private static function hasJsonFlag(array $argv): bool
    {
        foreach (array_slice($argv, 1) as $token) {
            if ($token === '--') {
                return false;
            }

            if ($token === '--json') {
                return true;
            }
        }

        return false;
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
     *     exitCode: int,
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
            $error['validation'] = $e->toArray();
        }

        if ($e instanceof AuthorizationException) {
            $error['requiredPermissions'] = $e->requiredPermissions();
        }

        return [
            'ok' => false,
            'exitCode' => $exitCode->value,
            'error' => $error,
        ];
    }
}
