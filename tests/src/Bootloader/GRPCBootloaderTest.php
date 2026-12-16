<?php

declare(strict_types=1);

namespace Spiral\Tests\Bootloader;

use Mockery as m;
use Spiral\Config\ConfigManager;
use Spiral\Config\ConfiguratorInterface;
use Spiral\Config\LoaderInterface;
use Spiral\Core\ConfigsInterface;
use Spiral\Core\Container\Autowire;
use Spiral\Core\CoreInterceptorInterface;
use Spiral\Grpc\Client\Config\ConnectionConfig;
use Spiral\Grpc\Client\Config\GrpcClientConfig;
use Spiral\Grpc\Client\Config\ServiceConfig;
use Spiral\Grpc\Client\Interceptor\RetryInterceptor;
use Spiral\RoadRunner\GRPC\InvokerInterface;
use Spiral\RoadRunner\GRPC\Server;
use Spiral\RoadRunnerBridge\Bootloader\GRPCBootloader;
use Spiral\RoadRunnerBridge\Config\GRPCConfig;
use Spiral\RoadRunnerBridge\GRPC\Client\TracingInterceptor;
use Spiral\RoadRunnerBridge\GRPC\Generator\GeneratorInterface;
use Spiral\RoadRunnerBridge\GRPC\Generator\GeneratorRegistryInterface;
use Spiral\RoadRunnerBridge\GRPC\Internal\Compiler\GeneratorRegistry;
use Spiral\RoadRunnerBridge\GRPC\Internal\Dispatcher;
use Spiral\RoadRunnerBridge\GRPC\Internal\Invoker;
use Spiral\RoadRunnerBridge\GRPC\Internal\ProtoRepository\FileRepository;
use Spiral\RoadRunnerBridge\GRPC\Internal\ServiceLocator;
use Spiral\RoadRunnerBridge\GRPC\LocatorInterface;
use Spiral\RoadRunnerBridge\GRPC\ProtoRepository\ProtoFilesRepositoryInterface;
use Spiral\Telemetry\Exception\TracerException;
use Spiral\Telemetry\TracerFactoryInterface;
use Spiral\Tests\TestCase;
use Spiral\Tokenizer\TokenizerListenerRegistryInterface;
use Testo\Assert;
use Testo\Test;

final class GRPCBootloaderTest extends TestCase
{
    #[Test]
    public function getsServerAsASingleton(): void
    {
        $this->assertContainerBoundAsSingleton(
            Server::class,
            Server::class,
        );
    }

    #[Test]
    public function getsInvoker(): void
    {
        $this->assertContainerBoundAsSingleton(
            InvokerInterface::class,
            Invoker::class,
        );
    }

    #[Test]
    public function surfacesBrokenTelemetryConfig(): void
    {
        $this->getContainer()->bindSingleton(
            TracerFactoryInterface::class,
            static fn(): never => throw new TracerException('Unknown driver'),
        );

        $e = null;
        try {
            $this->getContainer()->get(InvokerInterface::class);
        } catch (\Throwable $e) {
        }

        # The container wraps the failure of a dependency.
        while ($e !== null && !$e instanceof TracerException) {
            $e = $e->getPrevious();
        }
        Assert::instanceOf($e, TracerException::class);
    }

    #[Test]
    public function getsServiceLocator(): void
    {
        $this->assertContainerBoundAsSingleton(
            LocatorInterface::class,
            ServiceLocator::class,
        );
    }

    #[Test]
    public function getsProtoFilesRepository(): void
    {
        $this->assertContainerBoundAsSingleton(
            ProtoFilesRepositoryInterface::class,
            FileRepository::class,
        );
    }

    #[Test]
    public function dispatcherShouldBeRegistered(): void
    {
        $this->assertDispatcherRegistered(Dispatcher::class);
    }

    #[Test]
    public function odlBootloaderShouldNotBeRegistered(): void
    {
        $this->assertBootloaderMissed('Spiral\Bootloader\GRPC');
    }

    #[Test]
    public function generatorRegistryShouldBeBoundAsSingleton(): void
    {
        $this->assertContainerBoundAsSingleton(
            GeneratorRegistryInterface::class,
            GeneratorRegistry::class,
        );
    }

    #[Test]
    public function generatorsAreResolvedFromConfig(): void
    {
        // The registry keeps one generator per class, so each needs its own.
        $instance = new class implements GeneratorInterface {
            #[\Override]
            public function run(array $files, string $targetPath, string $namespace): void {}
        };
        $byName = new class implements GeneratorInterface {
            #[\Override]
            public function run(array $files, string $targetPath, string $namespace): void {}
        };
        $autowired = new class implements GeneratorInterface {
            #[\Override]
            public function run(array $files, string $targetPath, string $namespace): void {}
        };
        $container = $this->getContainer();
        $container->bindSingleton('generator.by-name', $byName);
        $container->bindSingleton('generator.autowired', $autowired);
        $container->bindSingleton(GRPCConfig::class, new GRPCConfig([
            'generators' => [$instance, 'generator.by-name', new Autowire('generator.autowired')],
        ]));

        $registry = $container->get(GeneratorRegistryInterface::class);

        Assert::same([...$registry->getGenerators()], [$instance, $byName, $autowired]);
    }

    #[Test]
    public function configShouldBeDefined(): void
    {
        $configurator = $this->getContainer()->get(ConfigsInterface::class);
        $config = $configurator->getConfig('grpc');

        Assert::same($config, [
            'bufPath' => $this->binary('buf'),
            'protocPath' => $this->binary('protoc'),
            'pluginPath' => $this->binary('protoc-gen-php-grpc'),
            'bufTemplate' => null,
            'generatedPath' => null,
            'namespace' => null,
            'servicesBasePath' => $this->getDirectoryByAlias('app') . 'proto',
            'services' => [
                $this->getDirectoryByAlias('app') . 'proto/service.proto',
                $this->getDirectoryByAlias('app') . 'proto/foo.proto',
            ],
            'interceptors' => [],
            'generators' => [],
            'client' => [
                'interceptors' => [],
            ],
        ]);
    }

    #[Test]
    public function addInterceptor(): void
    {
        $configs = new ConfigManager(m::mock(LoaderInterface::class)->shouldIgnoreMissing());
        $configs->setDefaults(GRPCConfig::CONFIG, ['interceptors' => []]);

        $interceptor = m::mock(CoreInterceptorInterface::class);
        $autowire = new Autowire('test');

        $bootloader = new GRPCBootloader($configs);
        $bootloader->addInterceptor('foo');
        $bootloader->addInterceptor($interceptor);
        $bootloader->addInterceptor($autowire);

        Assert::same($configs->getConfig(GRPCConfig::CONFIG)['interceptors'], [
            'foo', $interceptor, $autowire,
        ]);
    }

    #[Test]
    public function addGenerator(): void
    {
        $configs = new ConfigManager(m::mock(LoaderInterface::class)->shouldIgnoreMissing());
        $configs->setDefaults(GRPCConfig::CONFIG, ['generators' => []]);

        $generator = m::mock(GeneratorInterface::class);
        $autowire = new Autowire('test');

        $bootloader = new GRPCBootloader($configs);
        $bootloader->addGenerator('foo');
        $bootloader->addGenerator($generator);
        $bootloader->addGenerator($autowire);

        Assert::same($configs->getConfig(GRPCConfig::CONFIG)['generators'], [
            'foo', $generator, $autowire,
        ]);
    }

    #[Test]
    public function putsTracingFirstAmongClientInterceptors(): void
    {
        $config = $this->getContainer()->get(GrpcClientConfig::class);

        Assert::same($config->interceptors, [TracingInterceptor::class]);
    }

    #[Test]
    public function keepsTracingWhereTheApplicationListsIt(): void
    {
        $listed = [RetryInterceptor::class, new Autowire(TracingInterceptor::class)];
        $method = new \ReflectionMethod(GRPCBootloader::class, 'initClientConfig');

        $config = $method->invoke(
            new GRPCBootloader(m::mock(ConfiguratorInterface::class)),
            new GRPCConfig(['client' => ['interceptors' => $listed]]),
        );

        Assert::same($config->interceptors, $listed);
    }

    #[Test]
    public function addsTracingEvenWhenOneServiceListsIt(): void
    {
        $service = new ServiceConfig(
            connections: new ConnectionConfig('localhost:9001'),
            interceptors: [TracingInterceptor::class],
        );
        $method = new \ReflectionMethod(GRPCBootloader::class, 'initClientConfig');

        $config = $method->invoke(
            new GRPCBootloader(m::mock(ConfiguratorInterface::class)),
            new GRPCConfig(['client' => ['interceptors' => [RetryInterceptor::class], 'services' => [$service]]]),
        );

        Assert::same($config->interceptors, [TracingInterceptor::class, RetryInterceptor::class]);
    }

    #[Test]
    public function registersTokenizerListenerLocator(): void
    {
        $configs = new ConfigManager(m::mock(LoaderInterface::class)->shouldIgnoreMissing());
        $locator = new ServiceLocator();
        $registry = m::mock(TokenizerListenerRegistryInterface::class);
        $registry->shouldReceive('addListener')->once()->with($locator);

        (new GRPCBootloader($configs))->init($registry, $locator);
    }

    #[Test]
    public function acceptsLocatorThatIsNotTokenizerListener(): void
    {
        $configs = new ConfigManager(m::mock(LoaderInterface::class)->shouldIgnoreMissing());
        $locator = m::mock(LocatorInterface::class);
        $registry = m::mock(TokenizerListenerRegistryInterface::class);
        $registry->shouldNotReceive('addListener');

        (new GRPCBootloader($configs))->init($registry, $locator);

        Assert::true($configs->exists(GRPCConfig::CONFIG));
    }

    private function binary(string $name): string
    {
        return \dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . $name . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    }
}
