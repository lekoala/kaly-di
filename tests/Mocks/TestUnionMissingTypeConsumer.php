<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

class TestUnionMissingTypeConsumer
{
    public function __construct(
        public PostsRepository|string $dependency,
    ) {}
}
