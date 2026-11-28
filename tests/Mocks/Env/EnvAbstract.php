<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

abstract class EnvAbstract
{
    public function __construct(
        public string $name,
    ) {}
}
