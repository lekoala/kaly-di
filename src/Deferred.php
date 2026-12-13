<?php

declare(strict_types=1);

namespace Kaly\Di;

use Closure;
use Psr\Container\ContainerInterface;

/**
 * Internal marker for a parameter value resolved when its service is built.
 *
 * Values configured with Definitions::parameters() are literal values: closures
 * are passed as closures. This wrapper only distinguishes the computations that
 * Definitions::deferred() explicitly marked for evaluation against the container
 * while the consuming object is being built.
 *
 * @internal Runtime representation of Definitions::deferred().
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
