<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

/**
 * A union with two available candidates must fail even when the parameter has
 * a default: a default is not a reason to guess an implementation here.
 */
class TestAmbiguousDefaultArg
{
    public function __construct(
        public TestObject|TestObjectB|null $v = null,
    ) {}
}
