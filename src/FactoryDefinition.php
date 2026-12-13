<?php

declare(strict_types=1);

namespace Kaly\Di;

use Closure;

/**
 * Internal wrapper distinguishing a service factory from a closure registered
 * as a service instance.
 *
 * @internal
 */
final class FactoryDefinition
{
    public function __construct(
        public readonly Closure $factory,
    ) {}
}
