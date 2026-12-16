<?php

declare(strict_types=1);

namespace Spiral\Tests\GRPC\Stub\Locator;

final class MultipleService implements BaseServiceInterface, OtherServiceInterface, \Countable
{
    public function count(): int
    {
        return 0;
    }
}
