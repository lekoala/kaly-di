<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

class TestInterfaceConsumer
{
    public function __construct(
        public TestInterface $dependency,
    ) {}
}
