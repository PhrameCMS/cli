<?php

declare(strict_types=1);

namespace PhrameCms\Cli;

use PhrameCms\Cli\Command\ModulesListCommand;
use PhrameCms\Cli\Command\OpDescribeCommand;
use PhrameCms\Cli\Command\OpListCommand;
use PhrameCms\Cli\Command\OpRunCommand;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use Psr\Container\ContainerInterface;

final class CliModule implements ModuleInterface
{
    public function name(): string
    {
        return 'phrame.cli';
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(
            ModulesListCommand::class,
            static fn(TaggedContainerInterface $container): ModulesListCommand => new ModulesListCommand(
                self::resolveTypedService($container, Kernel::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            OpListCommand::class,
            static fn(TaggedContainerInterface $container): OpListCommand => new OpListCommand(
                self::resolveTypedService($container, OperationRegistry::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            OpDescribeCommand::class,
            static fn(TaggedContainerInterface $container): OpDescribeCommand => new OpDescribeCommand(
                self::resolveTypedService($container, OperationRegistry::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            OpRunCommand::class,
            static fn(TaggedContainerInterface $container): OpRunCommand => new OpRunCommand(
                operationBus: self::resolveTypedService($container, OperationBus::class),
                logContext: self::resolveTypedService($container, LogContextStoreInterface::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            CliApplication::class,
            static function (TaggedContainerInterface $container): CliApplication {
                $commands = [];

                foreach ($container->tagged(CliApplication::COMMAND_TAG) as $service) {
                    if (!$service instanceof CommandInterface) {
                        throw new CoreException(sprintf(
                            'Service tagged "%s" must implement %s, got %s.',
                            CliApplication::COMMAND_TAG,
                            CommandInterface::class,
                            get_debug_type($service),
                        ));
                    }

                    $commands[] = $service;
                }

                return new CliApplication(
                    commands: $commands,
                    loggerFactory: self::resolveTypedService($container, LoggerChannelFactoryInterface::class),
                    logContext: self::resolveTypedService($container, LogContextStoreInterface::class),
                );
            },
        );
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTypedService(TaggedContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new CoreException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
