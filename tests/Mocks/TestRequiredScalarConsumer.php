<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

class TestRequiredScalarConsumer
{
    public function __construct(
        public string $label,
    ) {}
}
