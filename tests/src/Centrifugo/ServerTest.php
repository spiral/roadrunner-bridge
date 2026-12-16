<?php

declare(strict_types=1);

namespace Spiral\Tests\Centrifugo;

use Mockery as m;
use RoadRunner\Centrifugo\CentrifugoWorkerInterface;
use RoadRunner\Centrifugo\Request\Publish;
use RoadRunner\Centrifugo\Request\RequestInterface;
use RoadRunner\Centrifugo\Request\RequestType;
use Spiral\Boot\FinalizerInterface;
use Spiral\Core\ContainerScope;
use Spiral\Interceptors\Context\CallContextInterface;
use Spiral\Interceptors\HandlerInterface;
use Spiral\Interceptors\PipelineBuilderInterface;
use Spiral\RoadRunner\WorkerInterface;
use Spiral\RoadRunnerBridge\Centrifugo\ErrorHandlerInterface;
use Spiral\RoadRunnerBridge\Centrifugo\Interceptor\RegistryInterface as InterceptorRegistry;
use Spiral\RoadRunnerBridge\Centrifugo\Internal\Server;
use Spiral\RoadRunnerBridge\Centrifugo\RegistryInterface;
use Spiral\RoadRunnerBridge\Centrifugo\ServiceInterface;
use Spiral\Tests\TestCase;
use Testo\Assert;
use Testo\Test;

final class ServerTest extends TestCase
{
    #[Test]
    public function passesRequestThroughGivenPipeline(): void
    {
        $request = new Publish(m::mock(WorkerInterface::class)->shouldIgnoreMissing(), '', '', '', '', '', '', [], [], []);
        $worker = m::mock(CentrifugoWorkerInterface::class);
        $worker->shouldReceive('waitRequest')->twice()->andReturn($request, null);
        $services = m::mock(RegistryInterface::class);
        $services->shouldReceive('getService')->with(RequestType::Publish)->andReturn(m::mock(ServiceInterface::class));
        $interceptors = m::mock(InterceptorRegistry::class);
        $interceptors->shouldReceive('getInterceptors')->with(RequestType::Publish->value)->andReturn([]);
        $errorHandler = m::mock(ErrorHandlerInterface::class);
        $errorHandler->shouldNotReceive('handle');
        $finalizer = m::mock(FinalizerInterface::class);
        $finalizer->shouldReceive('finalize')->once();

        $context = null;
        $scoped = null;
        $handler = m::mock(HandlerInterface::class);
        $handler->shouldReceive('handle')->once()->andReturnUsing(
            static function (CallContextInterface $call) use (&$context, &$scoped): void {
                $context = $call;
                $scoped = ContainerScope::getContainer()?->get(RequestInterface::class);
            },
        );
        $builder = m::mock(PipelineBuilderInterface::class);
        $builder->shouldReceive('withInterceptors')->andReturnSelf();
        $builder->shouldReceive('build')->andReturn($handler);

        (new Server($interceptors, $services, $this->getContainer(), $finalizer, $errorHandler, $builder))->serve($worker);

        \assert($context instanceof CallContextInterface);
        Assert::same($context->getArguments(), [$request]);
        Assert::same($context->getAttribute(RequestType::class), RequestType::Publish);
        Assert::same($scoped, $request);
    }
}
