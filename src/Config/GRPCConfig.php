<?php

declare(strict_types=1);

namespace Spiral\RoadRunnerBridge\Config;

use Spiral\Core\Container\Autowire;
use Spiral\Core\CoreInterceptorInterface;
use Spiral\Core\InjectableConfig;
use Spiral\Grpc\Client\Config\GrpcClientConfig;
use Spiral\Grpc\Client\Config\ServiceConfig;
use Spiral\Interceptors\InterceptorInterface;
use Spiral\RoadRunnerBridge\GRPC\Generator\GeneratorInterface;

/**
 * @api
 */
final class GRPCConfig extends InjectableConfig
{
    public const CONFIG = 'grpc';

    /**
     * @var array{
     *     bufPath?: string|null,
     *     protocPath?: string|null,
     *     pluginPath?: string|null,
     *     bufTemplate?: string|null,
     *     generatedPath?: non-empty-string|null,
     *     namespace?: string|null,
     *     servicesBasePath?: string|null,
     *     services?: array<non-empty-string>|non-empty-string|null,
     *     interceptors?: array<Autowire<*>|class-string<InterceptorInterface>|class-string<CoreInterceptorInterface>>|class-string<InterceptorInterface>|class-string<CoreInterceptorInterface>|null,
     *     generators?: array<Autowire<*>|class-string<GeneratorInterface>|GeneratorInterface>|class-string<GeneratorInterface>|null,
     *     client?: GrpcClientConfig|array{
     *         interceptors?: array<Autowire<InterceptorInterface>|class-string<InterceptorInterface>|InterceptorInterface>,
     *         services?: array<ServiceConfig>
     *     }|null
     * }
     *
     * @psalm-suppress NonInvariantDocblockPropertyType InjectableConfig only fills it with the application config
     */
    protected array $config = [
        'bufPath' => null,
        'protocPath' => null,
        'pluginPath' => null,
        'bufTemplate' => null,
        'generatedPath' => null,
        'namespace' => null,
        'servicesBasePath' => null,
        'services' => [],
        'interceptors' => [],
        'generators' => [],
        'client' => [],
    ];

    /**
     * @psalm-capabilities read-props
     */
    public function getClientConfig(): GrpcClientConfig
    {
        // Map Client options
        return match (true) {
            !isset($this->config['client']) => new GrpcClientConfig(),
            \is_array($this->config['client']) => new GrpcClientConfig(
                interceptors: $this->config['client']['interceptors'] ?? [],
                services: $this->config['client']['services'] ?? [],
            ),
            default => $this->config['client'],
        };
    }

    /**
     * Path to the buf binary.
     */
    public function getBufPath(): ?string
    {
        return $this->config['bufPath'] ?? null;
    }

    /**
     * Path to the protoc binary that buf runs for the built-in PHP generator.
     */
    public function getProtocPath(): ?string
    {
        return $this->config['protocPath'] ?? null;
    }

    /**
     * Path to the protoc-gen-php-grpc plugin binary.
     */
    public function getPluginPath(): ?string
    {
        return $this->config['pluginPath'] ?? null;
    }

    /**
     * Path to a user-owned buf.gen.yaml template.
     *
     * The template is used as is: its plugins and output directories replace the built-in ones,
     * so `generatedPath` and `namespace` do not relocate the generated files.
     */
    public function getBufTemplate(): ?string
    {
        return $this->config['bufTemplate'] ?? null;
    }

    /**
     * Path, where generated DTO files should be stored.
     *
     * @return non-empty-string|null
     */
    public function getGeneratedPath(): ?string
    {
        return $this->config['generatedPath'] ?? null;
    }

    /**
     * Base namespace for generated proto files.
     */
    public function getNamespace(): ?string
    {
        return $this->config['namespace'] ?? null;
    }

    /**
     * Root directory of the proto files: the buf input that all imports are resolved from.
     */
    public function getServicesBasePath(): ?string
    {
        return $this->config['servicesBasePath'] ?? null;
    }

    /**
     * @return array<non-empty-string> Paths of the proto files to generate code from.
     *
     * @psalm-capabilities read-props
     */
    public function getServices(): array
    {
        return (array) ($this->config['services'] ?? []);
    }

    /**
     * @return array<Autowire<*>|class-string<InterceptorInterface>|class-string<CoreInterceptorInterface>>
     */
    public function getInterceptors(): array
    {
        return (array) ($this->config['interceptors'] ?? []);
    }

    /**
     * @return array<Autowire<*>|class-string<GeneratorInterface>|GeneratorInterface>
     */
    public function getGenerators(): array
    {
        return (array) ($this->config['generators'] ?? []);
    }
}
