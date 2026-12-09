<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

/**
 * `PostsRepository` does not exist in this namespace: the DX-013 shape, a
 * class file without its namespace under a PSR-4 root. Declaration is legal
 * PHP; only resolution discovers that the type cannot be loaded.
 */
class TestMissingTypeController
{
    public function __construct(
        public PostsRepository $postsRepository,
    ) {}
}
