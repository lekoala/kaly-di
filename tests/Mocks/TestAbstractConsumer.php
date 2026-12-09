<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

use Kaly\Tests\Mocks\Env\EnvAbstract;

class TestAbstractConsumer
{
    public function __construct(
        public EnvAbstract $dependency,
    ) {}
}
