<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvMixedSkip
{
    public function __construct(
        public string &$reference,
        public string $mapped = 'x',
    ) {}
}
