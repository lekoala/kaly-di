<?php

declare(strict_types=1);

namespace Kaly\Di;

/**
 * Marks a configured constructor parameter as a literal value.
 *
 * Closures configured in Definitions are normally evaluated with the container
 * while the consuming object is built. Wrapping a closure in Literal prevents
 * that evaluation so the constructor receives the closure itself. The wrapper
 * is unwrapped once; its content is never interpreted recursively.
 */
final readonly class Literal
{
    public function __construct(
        public mixed $value,
    ) {}
}
