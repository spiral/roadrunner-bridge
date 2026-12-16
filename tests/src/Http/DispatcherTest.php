<?php

declare(strict_types=1);

namespace Spiral\Tests\Http;

use Mockery\MockInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Spiral\Boot\FinalizerInterface;
use Spiral\Exceptions\ExceptionHandlerInterface;
use Spiral\Exceptions\Verbosity;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;
use Spiral\RoadRunnerBridge\Http\Internal\Dispatcher;
use Spiral\RoadRunnerBridge\RoadRunnerMode;
use Spiral\Testing\Attribute\Config;
use Spiral\Tests\TestCase;
use Testo\Assert;
use Testo\Test;

final class DispatcherTest extends TestCase
{
    #[Test]
    public function canServeShouldReturnFalseWithWrongEnvironment(): void
    {
        $this->assertDispatcherCannotBeServed(Dispatcher::class);
    }

    #[Test]
    public function canServe(): void
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Http);

        $this->assertDispatcherCanBeServed(Dispatcher::class);
    }

    /**
     * There two requests sent to the worker.
     * The first request is handled and response is sent to the worker.
     * The second request is handled and exception is thrown. It should stop the worker.
     */
    #[Test]
    public function serve(): void
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Http);

        $finalizer = $this->mockContainer(FinalizerInterface::class);
        $finalizer->shouldReceive('finalize')->twice()->with(false);

        $httpHandler = $this->mockContainer(RequestHandlerInterface::class);

        $worker = $this->mockContainer(PSR7WorkerInterface::class);
        $worker->shouldReceive('waitRequest')->twice()->andReturn(
            $request1 = new ServerRequest('GET', '/'),
            $request2 = new ServerRequest('GET', '/'),
        );

        $httpHandler->shouldReceive('handle')->once()->with($request1)->andReturn($response1 = new Response());
        $httpHandler->shouldReceive('handle')->once()->with($request2)->andReturn($response2 = new Response());

        $worker->shouldReceive('respond')->once()->with($response1)->andReturnNull();
        $worker->shouldReceive('respond')->once()->with($response2)->andThrow(new \Exception());

        $this->serveDispatcher(Dispatcher::class);
    }

    /**
     * Test exit command
     */
    #[Test]
    public function exit(): void
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Http);

        $finalizer = $this->mockContainer(FinalizerInterface::class);
        $finalizer->shouldNotReceive('finalize');

        $httpHandler = $this->mockContainer(RequestHandlerInterface::class);
        $httpHandler->shouldNotReceive('handle');

        $worker = $this->mockContainer(PSR7WorkerInterface::class);
        $worker->shouldNotReceive('respond');

        $worker = $this->mockContainer(PSR7WorkerInterface::class);
        $worker->shouldReceive('waitRequest')->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);
    }

    #[Test]
    public function serverSuperglobalIsNotPopulatedByDefault(): void
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Http);

        $this->mockContainer(RequestHandlerInterface::class)->shouldNotReceive('handle');
        $worker = $this->mockContainer(PSR7WorkerInterface::class, PSR7Worker::class);
        $worker->shouldReceive('waitRequest')->once()->with(false)->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);
    }

    #[Config('http-worker.populateServer', true)]
    #[Test]
    public function serverSuperglobalIsPopulatedWhenEnabled(): void
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Http);

        $this->mockContainer(RequestHandlerInterface::class)->shouldNotReceive('handle');
        $worker = $this->mockContainer(PSR7WorkerInterface::class, PSR7Worker::class);
        $worker->shouldReceive('waitRequest')->once()->with(true)->andReturnNull();

        $this->serveDispatcher(Dispatcher::class);
    }

    #[Test]
    public function handlerFailureIsAnsweredWithServerError(): void
    {
        $failure = new \RuntimeException('Handler failed.');
        $this->mockContainer(RequestHandlerInterface::class)->shouldReceive('handle')->once()->andThrow($failure);
        $finalizer = $this->mockContainer(FinalizerInterface::class);
        $finalizer->shouldReceive('finalize')->once()->with(false);
        $worker = $this->mockContainer(PSR7WorkerInterface::class);
        $worker->shouldReceive('waitRequest')->twice()->andReturn(new ServerRequest('GET', '/'), null);

        $response = $this->serveWithFailure($worker, $failure);

        Assert::same($response->getStatusCode(), 500);
        Assert::same((string) $response->getBody(), 'rendered');
    }

    /**
     * A malformed request must not restart the worker: the client gets an error and the next request is awaited.
     */
    #[Test]
    public function requestParsingFailureIsAnsweredWithServerError(): void
    {
        $failure = new \RuntimeException('Malformed request.');
        $this->mockContainer(RequestHandlerInterface::class)->shouldNotReceive('handle');
        $this->mockContainer(FinalizerInterface::class)->shouldNotReceive('finalize');
        $worker = $this->mockContainer(PSR7WorkerInterface::class);
        $worker->shouldReceive('waitRequest')->once()->ordered()->andThrow($failure);
        $worker->shouldReceive('waitRequest')->once()->ordered()->andReturnNull();

        $response = $this->serveWithFailure($worker, $failure);

        Assert::same($response->getStatusCode(), 500);
        Assert::same((string) $response->getBody(), 'rendered');
    }

    /**
     * @return ResponseInterface The only response sent to the worker.
     */
    private function serveWithFailure(MockInterface $worker, \Throwable $failure): ResponseInterface
    {
        $this->getContainer()->bind(RoadRunnerMode::class, RoadRunnerMode::Http);
        $handler = $this->mockContainer(ExceptionHandlerInterface::class);
        $handler->shouldReceive('report')->once()->with($failure);
        $handler->shouldReceive('render')->once()->with($failure, Verbosity::VERBOSE)->andReturn('rendered');
        $sent = null;
        $worker->shouldReceive('respond')->once()->andReturnUsing(
            static function (ResponseInterface $response) use (&$sent): void {
                $sent = $response;
            },
        );

        $this->serveDispatcher(Dispatcher::class);

        \assert($sent instanceof ResponseInterface);
        return $sent;
    }
}
