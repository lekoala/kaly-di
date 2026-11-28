<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvVariadic
{
    /**
     * @param string ...$tags
     */
    public function __construct(
        public string $name = 'x',
        string ...$tags,
    ) {}
}
