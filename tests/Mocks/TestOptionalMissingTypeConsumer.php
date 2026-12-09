<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

class TestOptionalMissingTypeConsumer
{
    public function __construct(
        public ?PostsRepository $postsRepository = null,
    ) {}
}
