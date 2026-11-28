<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvByRef
{
    public function __construct(
        public string &$reference,
    ) {}
}
