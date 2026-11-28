<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvCollision
{
    public function __construct(
        public string $apiURL,
        public string $apiUrl,
    ) {}
}
