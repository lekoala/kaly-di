<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

/**
 * Registered application state fetched from inside a factory, mirroring
 * Kaly's App::isDebug() in the documented factory recipe.
 */
class TestAppState
{
    public function __construct(
        private readonly bool $debug,
    ) {}

    public function isDebug(): bool
    {
        return $this->debug;
    }
}
