<?php

declare(strict_types=1);

namespace Kaly\Tests\Mocks\Env;

final class EnvNaming
{
    public function __construct(
        public string $XMLHttpRequest = '',
        public string $base64Encode = '',
        #[\SensitiveParameter]
        public string $oauth2Token = '',
        public string $urlValue = '',
        public string $apiId = '',
        public string $XMLId = '',
        #[\SensitiveParameter]
        public string $api_key = '',
    ) {}
}
