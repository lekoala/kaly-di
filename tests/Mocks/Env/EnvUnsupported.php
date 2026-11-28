<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvUnsupported
{
    /**
     * @param list<string> $items
     */
    public function __construct(
        public array $items = [],
        public mixed $anything = null,
        public string|int $combined = 'x',
        public $untyped = null,
    ) {}
}
