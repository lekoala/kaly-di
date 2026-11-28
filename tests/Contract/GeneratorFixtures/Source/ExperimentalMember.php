<?php

declare(strict_types=1);

namespace Kaly\Tests\Contract\GeneratorFixtures\Source;

/**
 * The class stays stable; only the tagged member leaves the promise.
 */
final class ExperimentalMember
{
    public function stable(): void {}

    /**
     * @experimental
     */
    public function upcoming(): void {}
}
