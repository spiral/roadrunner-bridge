<?php

declare(strict_types=1);

namespace Spiral\Tests\GRPC;

use Spiral\App\GRPC\Ping\PingService;
use Spiral\App\GRPC\Ping\PingServiceInterface;
use Spiral\RoadRunner\GRPC\ServiceInterface;
use Spiral\RoadRunnerBridge\GRPC\Internal\ServiceLocator;
use Spiral\RoadRunnerBridge\GRPC\LocatorInterface;
use Spiral\Tests\GRPC\Stub\Locator\AbstractService;
use Spiral\Tests\GRPC\Stub\Locator\BaseService;
use Spiral\Tests\GRPC\Stub\Locator\BaseServiceInterface;
use Spiral\Tests\GRPC\Stub\Locator\DuplicateBaseService;
use Spiral\Tests\GRPC\Stub\Locator\ExtendedService;
use Spiral\Tests\GRPC\Stub\Locator\ExtendedServiceWithExplicitParent;
use Spiral\Tests\GRPC\Stub\Locator\MultipleService;
use Spiral\Tests\GRPC\Stub\Locator\OtherServiceInterface;
use Spiral\Tests\TestCase;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

final class ServiceLocatorTest extends TestCase
{
    #[Test]
    public function getsServices(): void
    {
        $locator = $this->getContainer()->get(LocatorInterface::class);

        $result = $locator->getServices()[PingServiceInterface::class] ?? null;
        Assert::instanceOf($result, \ReflectionClass::class);
        Assert::notNull($result);
        Assert::same($result->getName(), PingService::class);
    }

    #[Test]
    public function registersServiceUnderItsInterface(): void
    {
        $services = $this->locate(BaseService::class);

        Assert::same($services, [BaseServiceInterface::class => BaseService::class]);
    }

    /**
     * The interface generated from the proto file extends ServiceInterface directly; an interface built on top of it
     * is not a separate gRPC service.
     */
    #[DataSet([ExtendedService::class], 'base comes through the extended interface')]
    #[DataSet([ExtendedServiceWithExplicitParent::class], 'base is listed explicitly')]
    #[Test]
    public function extendedInterfaceIsServedAsItsBase(string $service): void
    {
        $services = $this->locate($service);

        Assert::same($services, [BaseServiceInterface::class => $service]);
    }

    #[Test]
    public function serviceWithSeveralInterfacesIsRegisteredUnderEach(): void
    {
        $services = $this->locate(MultipleService::class);

        Assert::same($services, [
            BaseServiceInterface::class => MultipleService::class,
            OtherServiceInterface::class => MultipleService::class,
        ]);
    }

    #[Test]
    public function abstractServiceIsIgnored(): void
    {
        Assert::same($this->locate(AbstractService::class), []);
    }

    #[Test]
    public function secondServiceForTheSameInterfaceIsRejected(): never
    {
        Expect::exception(\LogicException::class)->withMessage(\sprintf(
            'Can not register service %s for interface %s because it is already registered for %s.',
            DuplicateBaseService::class,
            BaseServiceInterface::class,
            BaseService::class,
        ));

        $this->locate(BaseService::class, DuplicateBaseService::class);
    }

    /**
     * @param class-string<ServiceInterface> ...$classes
     *
     * @return array<class-string<ServiceInterface>, class-string<ServiceInterface>> Interface => service.
     */
    private function locate(string ...$classes): array
    {
        $locator = new ServiceLocator();
        foreach ($classes as $class) {
            $locator->listen(new \ReflectionClass($class));
        }
        $locator->finalize();

        return \array_map(static fn(\ReflectionClass $service): string => $service->getName(), $locator->getServices());
    }
}
