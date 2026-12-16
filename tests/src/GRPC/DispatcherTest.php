<?php

declare(strict_types=1);

namespace Spiral\Tests\GRPC;

use Psr\Log\LoggerInterface;
use Spiral\App\GRPC\Ping\PingResponse;
use Spiral\App\GRPC\Ping\PingService;
use Spiral\App\GRPC\Ping\PingServiceInterface;
use Spiral\Boot\FinalizerInterface;
use Spiral\Exceptions\ExceptionReporterInterface;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\Worker;
use Spiral\RoadRunner\WorkerInterface;
use Spiral\RoadRunnerBridge\GRPC\Exception\ServiceRegistrationException;
use Spiral\RoadRunnerBridge\GRPC\Internal\Dispatcher;
use Spiral\RoadRunnerBridge\GRPC\LocatorInterface;
use Spiral\RoadRunnerBridge\RoadRunnerMode;
use Spiral\Tests\ConsoleTestCase;
use Testo\Assert;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

final class DispatcherTest extends ConsoleTestCase
{
    #[Test]
    public function canServeShouldReturnFalseWithWrongEnvironment(): void
    {
        $this->assertDispatcherCannotBeServed(Dispatcher::class);
    }

    #[Test]
    public function canServe(): void
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Grpc);
        $this->assertDispatcherCanBeServed(Dispatcher::class);
    }

    #[Test]
    public function serve(): void
    {
        $worker = $this->mockContainer(WorkerInterface::class, Worker::class);
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Grpc);

        $finalizer = $this->mockContainer(FinalizerInterface::class);
        $finalizer->shouldReceive('finalize')->once()->with(false);

        $worker->shouldReceive('waitPayload')->once()->andReturn(
            new Payload(
                (new PingResponse())->serializeToString(),
                \json_encode(['service' => 'service.Echo', 'method' => 'Ping', 'context' => []]),
            ),
        );

        $worker->shouldReceive('respond')->once()->withArgs(static function (Payload $payload) {
            Assert::same($payload->body, (new PingResponse())->serializeToString());
            return true;
        });

        $worker->shouldReceive('waitPayload')->once()->with()->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);
    }

    #[Test]
    public function foundServiceAnswersCalls(): void
    {
        $worker = $this->mockContainer(WorkerInterface::class, Worker::class);
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Grpc);
        $this->mockContainer(FinalizerInterface::class)->shouldReceive('finalize')->once()->with(false);
        $worker->shouldReceive('waitPayload')->twice()->andReturn(
            new Payload('', \json_encode(['service' => PingServiceInterface::NAME, 'method' => 'Ping', 'context' => []])),
            null,
        );
        $response = null;
        $worker->shouldReceive('respond')->once()->andReturnUsing(
            static function (Payload $payload) use (&$response): void {
                $response = $payload;
            },
        );

        $this->serveDispatcher(Dispatcher::class);

        \assert($response instanceof Payload);
        // The body of an empty message is empty, like the body of an error: only the header tells them apart.
        Assert::false(\array_key_exists('error', \json_decode($response->header, true, flags: \JSON_THROW_ON_ERROR)));
    }

    #[Test]
    public function warnsWhenNoServicesFound(): void
    {
        $worker = $this->mockContainer(WorkerInterface::class, Worker::class);
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Grpc);
        $this->mockContainer(FinalizerInterface::class)->shouldReceive('finalize');
        $this->mockContainer(LocatorInterface::class)->shouldReceive('getServices')->andReturn([]);
        $logger = $this->mockContainer(LoggerInterface::class);
        $logger->shouldReceive('warning')->once()->with(\Mockery::pattern('/^No gRPC services found/'));

        $worker->shouldReceive('waitPayload')->once()->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);
    }

    #[Test]
    public function brokenServiceIsReportedAndWorkerKeepsServing(): void
    {
        $worker = $this->mockContainer(WorkerInterface::class, Worker::class);
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Grpc);
        $this->mockContainer(FinalizerInterface::class)->shouldReceive('finalize');
        $this->getContainer()->bind(PingService::class, static fn(): never => throw new \RuntimeException('No database.'));
        $reported = null;
        $this->mockContainer(ExceptionReporterInterface::class)->shouldReceive('report')->once()->andReturnUsing(
            static function (\Throwable $e) use (&$reported): void {
                $reported = $e;
            },
        );

        $worker->shouldReceive('waitPayload')->once()->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);

        Assert::instanceOf($reported, ServiceRegistrationException::class);
        Assert::string($reported->getMessage())
            ->contains('Cannot register service `' . PingService::class . '`')
            ->contains('No database.');
    }

    #[Test]
    public function servesWithoutLogger(): void
    {
        $worker = $this->mockContainer(WorkerInterface::class, Worker::class);
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Grpc);
        $this->mockContainer(FinalizerInterface::class)->shouldReceive('finalize');
        $this->mockContainer(LocatorInterface::class)->shouldReceive('getServices')->andReturn([]);
        $this->getContainer()->bind(LoggerInterface::class, static fn(): never => throw new \RuntimeException('No logger.'));

        $worker->shouldReceive('waitPayload')->once()->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);
    }

    #[BeforeTest]
    protected function prepare(): void
    {
        $this->generateGRPCService();
    }

    #[AfterTest]
    protected function cleanUp(): void
    {
        $this->deleteGRPCService();
    }
}
