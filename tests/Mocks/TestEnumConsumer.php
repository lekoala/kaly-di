<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

class TestEnumConsumer
{
    public function __construct(
        public TestSuit $suit,
    ) {}
}
