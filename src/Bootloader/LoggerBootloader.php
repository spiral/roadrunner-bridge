<?php

declare(strict_types=1);

namespace Spiral\RoadRunnerBridge\Bootloader;

use Monolog\Handler\ErrorLogHandler;
use Monolog\Level;
use Monolog\Logger as Monologger;
use RoadRunner\Logger\Logger;
use RoadRunner\PsrLogger\Context\FlattenProcessor;
use RoadRunner\PsrLogger\RpcLogger;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\EnvironmentInterface;
use Spiral\Monolog\Bootloader\MonologBootloader;
use Spiral\RoadRunnerBridge\Logger\Handler;
use Spiral\RoadRunnerBridge\RoadRunnerMode;

/**
 * @api
 */
final class LoggerBootloader extends Bootloader
{
    #[\Override]
    public function defineDependencies(): array
    {
        return [
            RoadRunnerBootloader::class,
        ];
    }

    public function init(
        MonologBootloader $bootloader,
        Logger $logger,
        RoadRunnerMode $mode,
        EnvironmentInterface $env,
    ): void {
        /** @var value-of<Level::NAMES>|value-of<Level::VALUES> $level Monolog itself rejects an unknown level. */
        $level = $env->get('MONOLOG_DEFAULT_LEVEL', 'INFO');

        $bootloader->addHandler('roadrunner', $mode === RoadRunnerMode::Unknown
            ? new ErrorLogHandler()
            : new Handler(
                logger: new RpcLogger($logger, new FlattenProcessor()),
                loggerPrefix: (string) $env->get('RR_LOGGER_PREFIX'),
                level: Monologger::toMonologLevel($level),
            ));
    }
}
