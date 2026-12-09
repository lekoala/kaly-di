<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks;

use Psr\Container\ContainerInterface;

class TestContainerResolvingConsumer
{
    public function __construct(
        public ContainerInterface $container,
    ) {
        $container->get('inner');
    }
}
