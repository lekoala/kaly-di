<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

use Kaly\Tests\Mocks\TestObject;

final class EnvMixedOrder
{
    /**
     * @param list<string> $items
     */
    public function __construct(
        public TestObject $dependency,
        public array $items = [],
        public string $mapped = 'default',
        public string $name = 'x',
    ) {}
}
