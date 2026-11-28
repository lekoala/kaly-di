<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvUnionNullable
{
    public function __construct(
        public ?string $value = null,
        public ?int $count = null,
        public ?bool $enabled = null,
    ) {}
}
