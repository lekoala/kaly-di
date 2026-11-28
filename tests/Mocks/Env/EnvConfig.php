<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvConfig implements EnvConfigContract
{
    public function __construct(
        #[\SensitiveParameter]
        public string $apiKey,
        public string $apiURL,
        public int $maxNetworkRetries = 3,
        public float $timeout = 2.5,
        public bool $verifySSL = true,
        public ?string $optional = null,
        public ?int $retries = null,
    ) {}
}
