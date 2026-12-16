<?php

declare(strict_types=1);

namespace Spiral\RoadRunnerBridge\GRPC\Internal;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Spiral\Attribute\DispatcherScope;
use Spiral\Boot\DispatcherInterface;
use Spiral\Boot\FinalizerInterface;
use Spiral\Core\Attribute\Proxy;
use Spiral\Exceptions\ExceptionReporterInterface;
use Spiral\RoadRunner\GRPC\Server;
use Spiral\RoadRunner\GRPC\ServiceInterface;
use Spiral\RoadRunner\WorkerInterface;
use Spiral\RoadRunnerBridge\GRPC\Exception\ServiceRegistrationException;
use Spiral\RoadRunnerBridge\GRPC\LocatorInterface;
use Spiral\RoadRunnerBridge\RoadRunnerMode;

/**
 * @internal
 */
#[DispatcherScope(scope: 'grpc')]
final readonly class Dispatcher implements DispatcherInterface
{
    public function __construct(
        #[Proxy] private ContainerInterface $container,
        private FinalizerInterface $finalizer,
    ) {}

    public static function canServe(RoadRunnerMode $mode): bool
    {
        return \PHP_SAPI === 'cli' && $mode === RoadRunnerMode::Grpc;
    }

    #[\Override]
    public function serve(): void
    {
        /** @var ContainerInterface $container */
        $container = $this->container->get(ContainerInterface::class);

        /** @var Server $server */
        $server = $container->get(Server::class);
        /** @var WorkerInterface $worker */
        $worker = $container->get(WorkerInterface::class);
        /** @var LocatorInterface $locator */
        $locator = $container->get(LocatorInterface::class);
        $services = $locator->getServices();

        $services === [] and $this->warn(
            'No gRPC services found, the worker serves no methods. A service is an instantiable class implementing'
            . ' a ServiceInterface descendant in the directories the tokenizer scans (scope `grpc-services`);'
            . ' a custom LocatorInterface gets them only as a TokenizationListenerInterface.',
        );

        foreach ($services as $interface => $service) {
            try {
                /** @var ServiceInterface $instance */
                $instance = $container->get($service->getName());
                $server->registerService($interface, $instance);
            } catch (\Throwable $e) {
                $this->handleException(new ServiceRegistrationException(
                    "Cannot register service `{$service->getName()}`: {$e->getMessage()}",
                    previous: $e,
                ));
            }
        }

        $server->serve(
            $worker,
            function (?\Throwable $e = null): void {
                if ($e !== null) {
                    $this->handleException($e);
                }

                $this->finalizer->finalize(false);
            },
        );
    }

    private function warn(string $message): void
    {
        try {
            /** @var LoggerInterface $logger */
            $logger = $this->container->get(LoggerInterface::class);
            $logger->warning($message);
        } catch (\Throwable) {
            // logging is optional here
        }
    }

    private function handleException(\Throwable $e): void
    {
        try {
            /** @var ExceptionReporterInterface $reporter */
            $reporter = $this->container->get(ExceptionReporterInterface::class);
            $reporter->report($e);
        } catch (\Throwable) {
            // no need to notify when unable to register an exception
        }
    }
}
