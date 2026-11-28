<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\DefinitionException;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\Env\EnvConfig;
use Kaly\Tests\Mocks\Env\EnvConfigContract;
use Kaly\Tests\Mocks\Env\EnvNoConstructor;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;

/**
 * The composition-facing contract: mapped parameters are ordinary parameters,
 * so locking, aliases, overrides and binding-specific values keep their rules.
 */
class EnvParametersDefinitionsTest extends TestCase
{
    public function testRegistersOrdinaryParameters(): void
    {
        $definitions = Definitions::create()->parametersFromEnv(EnvConfig::class, 'STRIPE', [
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'url',
        ]);

        $this->assertSame(
            [
                'apiKey' => 'key',
                'apiURL' => 'url',
            ],
            $definitions->parametersFor(EnvConfig::class),
        );
    }

    public function testGetUsesTheMappedValues(): void
    {
        $container = Definitions::create()->parametersFromEnv(EnvConfig::class, 'STRIPE', [
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'url',
        ])->createContainer();

        $config = $container->get(EnvConfig::class);
        $this->assertInstanceOf(EnvConfig::class, $config);
        $this->assertSame('key', $config->apiKey);
        $this->assertSame('url', $config->apiURL);
        $this->assertSame(3, $config->maxNetworkRetries);
        $this->assertSame(2.5, $config->timeout);
        $this->assertTrue($config->verifySSL);
    }

    public function testLaterExplicitConfigurationWins(): void
    {
        $definitions = Definitions::create()->parametersFromEnv(EnvConfig::class, 'STRIPE', [
            'STRIPE_API_KEY' => 'env',
        ])->parameter(EnvConfig::class, 'apiKey', 'manual');

        $this->assertSame('manual', $definitions->parametersFor(EnvConfig::class)['apiKey']);
    }

    public function testLaterEnvironmentMappingWins(): void
    {
        $definitions = Definitions::create()
            ->parameter(EnvConfig::class, 'apiKey', 'manual')
            ->parametersFromEnv(EnvConfig::class, 'STRIPE', ['STRIPE_API_KEY' => 'env']);

        $this->assertSame('env', $definitions->parametersFor(EnvConfig::class)['apiKey']);
    }

    public function testBindingParametersWinOverClassLevelMapping(): void
    {
        $container = Definitions::create()->parametersFromEnv(EnvConfig::class, 'STRIPE', [
            'STRIPE_API_KEY' => 'env-key',
            'STRIPE_API_URL' => 'env-url',
        ])->bind(EnvConfigContract::class, EnvConfig::class, ['apiKey' => 'binding-key'])->createContainer();

        $config = $container->get(EnvConfigContract::class);
        $this->assertInstanceOf(EnvConfig::class, $config);
        $this->assertSame('binding-key', $config->apiKey);
        $this->assertSame('env-url', $config->apiURL);
    }

    public function testLockedDefinitionsFailBeforeReadingTheEnvironment(): void
    {
        $definitions = Definitions::create()->lock();

        try {
            $definitions->parametersFromEnv(EnvConfig::class, 'STRIPE', [
                'STRIPE_MAX_NETWORK_RETRIES' => 'not-an-integer',
            ]);
            $this->fail('Expected the locked definitions to be rejected');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
    }

    public function testAliasIdFailsEvenWithAnEmptyMapping(): void
    {
        $definitions = Definitions::create()->set(EnvConfig::class, new EnvConfig('key', 'url'))->alias(
            EnvNoConstructor::class,
            EnvConfig::class,
        );

        try {
            $definitions->parametersFromEnv(EnvNoConstructor::class, 'APP', []);
            $this->fail('Expected the alias id to be rejected');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('alias', $e->getMessage());
        }
    }

    public function testMappingIsAtomicOnAnInvalidValue(): void
    {
        $definitions = Definitions::create();

        try {
            $definitions->parametersFromEnv(EnvConfig::class, 'STRIPE', [
                'STRIPE_API_URL' => 'url',
                'STRIPE_MAX_NETWORK_RETRIES' => 'not-an-integer',
            ]);
            $this->fail('Expected the mapping to fail');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('must be an integer', $e->getMessage());
        }

        $this->assertSame([], $definitions->parametersFor(EnvConfig::class));
    }

    public function testSensitiveParameterIsDeclared(): void
    {
        $method = new \ReflectionMethod(Definitions::class, 'parametersFromEnv');
        $this->assertNotEmpty($method->getParameters()[2]->getAttributes(SensitiveParameter::class));
    }
}
