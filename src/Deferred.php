<?php

declare(strict_types=1);

namespace Kaly\Di;

use Closure;
use Psr\Container\ContainerInterface;

/**
 * Explicit marker for a parameter value resolved when its service is built.
 *
 * Values are otherwise literal: closures configured as parameters are passed
 * as closures. Wrap a computation in Deferred only when it must be evaluated
 * against the container at resolution time.
 */
final class Deferred
{
    /**
     * @param Closure(ContainerInterface): mixed $factory Computation receiving the container as its only argument
     */
    public function __construct(
        private readonly Closure $factory,
    ) {}

    /**
     * @internal Runtime helper used by the Container.
     */
    public function resolve(ContainerInterface $container): mixed
    {
        return ($this->factory)($container);
    }
}
