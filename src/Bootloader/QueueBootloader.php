<?php

declare(strict_types=1);

namespace Spiral\RoadRunnerBridge\Bootloader;

use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\KernelInterface;
use Spiral\Core\ConfigsInterface;
use Spiral\Queue\Bootloader\QueueBootloader as BaseQueueBootloader;
use Spiral\RoadRunner\Jobs\Consumer;
use Spiral\RoadRunner\Jobs\ConsumerInterface;
use Spiral\RoadRunner\Jobs\Jobs;
use Spiral\RoadRunner\Jobs\JobsInterface;
use Spiral\RoadRunnerBridge\Config\QueueConfig;
use Spiral\RoadRunnerBridge\Queue\Internal\Dispatcher;
use Spiral\RoadRunnerBridge\Queue\Internal\PayloadDeserializer;
use Spiral\RoadRunnerBridge\Queue\Internal\Queue;
use Spiral\RoadRunnerBridge\Queue\Internal\RPCPipelineRegistry;
use Spiral\RoadRunnerBridge\Queue\PayloadDeserializerInterface;
use Spiral\RoadRunnerBridge\Queue\PipelineRegistryInterface;
use Spiral\Serializer\Bootloader\SerializerBootloader;

/**
 * @psalm-import-type TPipeline from QueueConfig
 *
 * @api
 */
final class QueueBootloader extends Bootloader
{
    #[\Override]
    public function defineDependencies(): array
    {
        return [
            RoadRunnerBootloader::class,
            SerializerBootloader::class,
            LockBootloader::class,
        ];
    }

    #[\Override]
    public function defineSingletons(): array
    {
        return [
            ConsumerInterface::class => Consumer::class,
            JobsInterface::class => Jobs::class,
            PipelineRegistryInterface::class => RPCPipelineRegistry::class,
            PayloadDeserializerInterface::class => PayloadDeserializer::class,

            QueueConfig::class => static function (ConfigsInterface $configs): QueueConfig {
                /** @var array{pipelines?: array<non-empty-string, TPipeline>, lockPrefix?: scalar} $config */
                $config = $configs->getConfig('queue');

                return new QueueConfig(
                    $config['pipelines'] ?? [],
                    (string) ($config['lockPrefix'] ?? QueueConfig::DEFAULT_LOCK_PREFIX),
                );
            },
        ];
    }

    public function init(BaseQueueBootloader $bootloader, KernelInterface $kernel): void
    {
        $bootloader->registerDriverAlias(Queue::class, 'roadrunner');
        /** @psalm-suppress InvalidArgument KernelInterface lacks the class-name form the kernel accepts */
        $kernel->addDispatcher(Dispatcher::class);
    }

    public function boot(PipelineRegistryInterface $registry): void
    {
        $registry->declareConsumerPipelines();
    }
}
