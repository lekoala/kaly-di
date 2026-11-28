<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\DefinitionException;
use Kaly\Di\EnvParameters;
use Kaly\Tests\Mocks\Env\EnvAbstract;
use Kaly\Tests\Mocks\Env\EnvByRef;
use Kaly\Tests\Mocks\Env\EnvCollision;
use Kaly\Tests\Mocks\Env\EnvConfig;
use Kaly\Tests\Mocks\Env\EnvInterface;
use Kaly\Tests\Mocks\Env\EnvMixedOrder;
use Kaly\Tests\Mocks\Env\EnvMixedSkip;
use Kaly\Tests\Mocks\Env\EnvNaming;
use Kaly\Tests\Mocks\Env\EnvNoConstructor;
use Kaly\Tests\Mocks\Env\EnvNonConvertible;
use Kaly\Tests\Mocks\Env\EnvUnionNullable;
use Kaly\Tests\Mocks\Env\EnvUnsupported;
use Kaly\Tests\Mocks\Env\EnvVariadic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;

/**
 * The mapping contract: naming, supported types, strict conversions and the
 * distinction between absent, empty and explicit null.
 */
class EnvParametersTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $envBackup = [];

    /** @var list<string> */
    private array $putenvKeys = [];

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        foreach ($this->putenvKeys as $key) {
            putenv($key);
        }
    }

    /**
     * @param array<string, string|null> $env
     * @return array<string, string|int|float|bool|null>
     */
    private function map(array $env, string $prefix = 'STRIPE', string $class = EnvConfig::class): array
    {
        return EnvParameters::map($class, $prefix, $env);
    }

    public function testMapsEveryPresentScalarWithItsType(): void
    {
        $mapped = $this->map([
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'https://search.example.com',
            'STRIPE_MAX_NETWORK_RETRIES' => '5',
            'STRIPE_TIMEOUT' => '2.5',
            'STRIPE_VERIFY_SSL' => 'true',
            'STRIPE_OPTIONAL' => 'optional',
            'STRIPE_RETRIES' => '7',
        ]);

        $this->assertSame(
            [
                'apiKey' => 'key',
                'apiURL' => 'https://search.example.com',
                'maxNetworkRetries' => 5,
                'timeout' => 2.5,
                'verifySSL' => true,
                'optional' => 'optional',
                'retries' => 7,
            ],
            $mapped,
        );
    }

    public function testAcronymsDigitsAndSeparators(): void
    {
        $mapped = $this->map(
            [
                'HTTP_XML_HTTP_REQUEST' => 'a',
                'HTTP_BASE64_ENCODE' => 'b',
                'HTTP_OAUTH2_TOKEN' => 'c',
                'HTTP_URL_VALUE' => 'd',
                'HTTP_API_KEY' => 'e',
                'HTTP_API_ID' => 'f',
                'HTTP_XML_ID' => 'g',
            ],
            'HTTP',
            EnvNaming::class,
        );

        $this->assertSame(
            [
                'XMLHttpRequest' => 'a',
                'base64Encode' => 'b',
                'oauth2Token' => 'c',
                'urlValue' => 'd',
                'apiId' => 'f',
                'XMLId' => 'g',
                'api_key' => 'e',
            ],
            $mapped,
        );
    }

    public function testAbsentVariablesAreOmittedSoConstructorDefaultsApply(): void
    {
        $mapped = $this->map([
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'url',
        ]);

        $this->assertSame(['apiKey' => 'key', 'apiURL' => 'url'], $mapped);
    }

    public function testEmptyStringIsALiteralValueForStrings(): void
    {
        $mapped = $this->map([
            'STRIPE_API_KEY' => '',
            'STRIPE_API_URL' => 'url',
            'STRIPE_OPTIONAL' => '',
        ]);

        $this->assertSame('', $mapped['apiKey']);
        $this->assertSame('', $mapped['optional']);
    }

    public function testEmptyStringIsRejectedForNonStringTypes(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('must be an integer');

        $this->map([
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'url',
            'STRIPE_MAX_NETWORK_RETRIES' => '',
        ]);
    }

    public function testExplicitNullIsOnlyAcceptedForNullableParameters(): void
    {
        $mapped = $this->map([
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'url',
            'STRIPE_OPTIONAL' => null,
            'STRIPE_RETRIES' => null,
        ]);

        $this->assertNull($mapped['optional']);
        $this->assertNull($mapped['retries']);
    }

    public function testExplicitNullIsRejectedForNonNullableParameters(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('must not be null');

        $this->map(['STRIPE_API_KEY' => null, 'STRIPE_API_URL' => 'url']);
    }

    public function testNonStringSourceValuesAreRejected(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('must be a string or null');

        $this->map(['STRIPE_API_KEY' => 12, 'STRIPE_API_URL' => 'url']);
    }

    /**
     * @param int|float|bool|null $expected
     */
    #[DataProvider('conversions')]
    public function testConversionsAreStrictAndCanonical(string $name, string $raw, mixed $expected, bool $valid): void
    {
        if (!$valid) {
            try {
                $this->map(['STRIPE_' . $name => $raw]);
                $this->fail("Expected `{$name}` to reject the value");
            } catch (DefinitionException $e) {
                $this->assertStringContainsString('STRIPE_' . $name, $e->getMessage());
            }
            return;
        }

        $mapped = $this->map(['STRIPE_' . $name => $raw]);
        $this->assertCount(1, $mapped);
        $this->assertSame($expected, array_values($mapped)[0]);
    }

    /** @return array<string, array{string, string, int|float|bool|null, bool}> */
    public static function conversions(): array
    {
        return [
            'int' => ['MAX_NETWORK_RETRIES', '123', 123, true],
            'positive int' => ['MAX_NETWORK_RETRIES', '+5', 5, true],
            'negative int' => ['MAX_NETWORK_RETRIES', '-5', -5, true],
            'zero int' => ['MAX_NETWORK_RETRIES', '0', 0, true],
            'leading zero int' => ['MAX_NETWORK_RETRIES', '05', null, false],
            'decimal int' => ['MAX_NETWORK_RETRIES', '12.5', null, false],
            'exponent int' => ['MAX_NETWORK_RETRIES', '1e3', null, false],
            'spaced int' => ['MAX_NETWORK_RETRIES', ' 12', null, false],
            'overflow int' => ['MAX_NETWORK_RETRIES', '9223372036854775808', null, false],
            'float' => ['TIMEOUT', '2.5', 2.5, true],
            'exponent float' => ['TIMEOUT', '1e3', 1000.0, true],
            'leading dot float' => ['TIMEOUT', '.5', 0.5, true],
            'trailing dot float' => ['TIMEOUT', '5.', 5.0, true],
            'negative float' => ['TIMEOUT', '-1.5', -1.5, true],
            'comma float' => ['TIMEOUT', '1,5', null, false],
            'infinite float' => ['TIMEOUT', 'INF', null, false],
            'nan float' => ['TIMEOUT', 'NAN', null, false],
            'overflow float' => ['TIMEOUT', '1e309', null, false],
            'true bool' => ['VERIFY_SSL', 'true', true, true],
            'upper true bool' => ['VERIFY_SSL', 'TRUE', true, true],
            'one bool' => ['VERIFY_SSL', '1', true, true],
            'false bool' => ['VERIFY_SSL', 'false', false, true],
            'upper false bool' => ['VERIFY_SSL', 'FALSE', false, true],
            'zero bool' => ['VERIFY_SSL', '0', false, true],
            'yes bool' => ['VERIFY_SSL', 'yes', null, false],
            'no bool' => ['VERIFY_SSL', 'no', null, false],
            'on bool' => ['VERIFY_SSL', 'on', null, false],
            'empty bool' => ['VERIFY_SSL', '', null, false],
        ];
    }

    public function testPrefixIsNormalised(): void
    {
        $env = [
            'STRIPE_API_KEY' => 'key',
            'STRIPE_API_URL' => 'url',
        ];

        $this->assertSame(['apiKey' => 'key', 'apiURL' => 'url'], $this->map($env, '  stripe  '));
        $this->assertSame(['apiKey' => 'key', 'apiURL' => 'url'], $this->map($env, 'stripe_'));
    }

    public function testInvalidPrefixesAreRejected(): void
    {
        foreach (['', '   ', '_STRIPE', '123', 'STRIPE-PROD', 'STRIPE PROD'] as $prefix) {
            try {
                $this->map([], $prefix);
                $this->fail("Expected prefix `{$prefix}` to be rejected");
            } catch (DefinitionException $e) {
                $this->assertStringContainsString('Prefix', $e->getMessage());
            }
        }
    }

    public function testCollisionIsAnError(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('both map to `STRIPE_API_URL`');

        EnvParameters::map(EnvCollision::class, 'STRIPE', []);
    }

    public function testNonConvertibleScalarNameIsAnError(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('$café');

        EnvParameters::map(EnvNonConvertible::class, 'APP', []);
    }

    public function testUnsupportedParameterTypesAreIgnored(): void
    {
        $mapped = EnvParameters::map(EnvUnsupported::class, 'APP', [
            'APP_ITEMS' => 'x',
            'APP_ANYTHING' => 'y',
            'APP_COMBINED' => 'z',
            'APP_UNTYPED' => 'w',
        ]);

        $this->assertSame([], $mapped);
    }

    public function testUnionNullableScalarsAreSupported(): void
    {
        $mapped = EnvParameters::map(EnvUnionNullable::class, 'APP', [
            'APP_VALUE' => 'x',
            'APP_COUNT' => '2',
            'APP_ENABLED' => 'false',
        ]);
        $this->assertSame(['value' => 'x', 'count' => 2, 'enabled' => false], $mapped);

        $nulls = EnvParameters::map(EnvUnionNullable::class, 'APP', [
            'APP_VALUE' => null,
            'APP_COUNT' => null,
            'APP_ENABLED' => null,
        ]);
        $this->assertSame(['value' => null, 'count' => null, 'enabled' => null], $nulls);
    }

    public function testIgnoredParametersDoNotStopTheScan(): void
    {
        $mapped = EnvParameters::map(EnvMixedOrder::class, 'APP', [
            'APP_MAPPED' => 'value',
            'APP_NAME' => 'name',
        ]);

        $this->assertSame(['mapped' => 'value', 'name' => 'name'], $mapped);
    }

    public function testByReferenceParametersAreIgnored(): void
    {
        $this->assertSame([], EnvParameters::map(EnvByRef::class, 'APP', ['APP_REFERENCE' => 'x']));
        $this->assertSame(['mapped' => 'value'], EnvParameters::map(EnvMixedSkip::class, 'APP', [
            'APP_MAPPED' => 'value',
        ]));
    }

    public function testVariadicParametersAreIgnored(): void
    {
        $mapped = EnvParameters::map(EnvVariadic::class, 'APP', [
            'APP_NAME' => 'x',
            'APP_TAGS' => 'y',
        ]);

        $this->assertSame(['name' => 'x'], $mapped);
    }

    public function testClassWithoutConstructorReturnsAnEmptyMapping(): void
    {
        $this->assertSame([], EnvParameters::map(EnvNoConstructor::class, 'APP', ['APP_NAME' => 'x']));
    }

    public function testMissingOrNonInstantiableClassesAreRejected(): void
    {
        foreach ([EnvInterface::class, EnvAbstract::class, 'Kaly\Tests\Mocks\Env\Missing'] as $class) {
            try {
                EnvParameters::map($class, 'APP');
                $this->fail("Expected `{$class}` to be rejected");
            } catch (DefinitionException $e) {
                $this->assertStringContainsString($class, $e->getMessage());
            }
        }
    }

    public function testTheProcessEnvironmentIsReadWithEnvWinning(): void
    {
        $_ENV['KALY_DI_TEST_API_KEY'] = 'from-env';
        $this->putenvKeys[] = 'KALY_DI_TEST_API_KEY';
        putenv('KALY_DI_TEST_API_KEY=from-getenv');

        $mapped = EnvParameters::map(EnvConfig::class, 'KALY_DI_TEST');

        $this->assertSame(['apiKey' => 'from-env'], $mapped);
    }

    public function testGetenvIsUsedWhenEnvIsMissing(): void
    {
        unset($_ENV['KALY_DI_TEST_API_KEY']);
        $this->putenvKeys[] = 'KALY_DI_TEST_API_KEY';
        putenv('KALY_DI_TEST_API_KEY=from-getenv');

        $mapped = EnvParameters::map(EnvConfig::class, 'KALY_DI_TEST');

        $this->assertSame(['apiKey' => 'from-getenv'], $mapped);
    }

    public function testAnExplicitSourceIsExclusive(): void
    {
        $_ENV['STRIPE_API_KEY'] = 'from-env';

        $mapped = $this->map(['STRIPE_API_URL' => 'url']);

        $this->assertArrayNotHasKey('apiKey', $mapped);
    }

    public function testAnEmptyExplicitSourceMapsNothing(): void
    {
        $_ENV['STRIPE_API_KEY'] = 'from-env';

        $this->assertSame([], $this->map([]));
    }

    public function testDiagnosticsNeverExposeTheValue(): void
    {
        try {
            $this->map([
                'STRIPE_API_KEY' => 'key',
                'STRIPE_API_URL' => 'url',
                'STRIPE_MAX_NETWORK_RETRIES' => 's3cr3t-value',
            ]);
            $this->fail('Expected the conversion to fail');
        } catch (DefinitionException $e) {
            $this->assertStringNotContainsString('s3cr3t-value', $e->getMessage());
            $this->assertStringContainsString('STRIPE_MAX_NETWORK_RETRIES', $e->getMessage());
        }
    }

    public function testSensitiveParameterIsDeclared(): void
    {
        $map = new \ReflectionMethod(EnvParameters::class, 'map');
        $this->assertNotEmpty($map->getParameters()[2]->getAttributes(SensitiveParameter::class));

        foreach (['convert', 'integer', 'float', 'boolean'] as $method) {
            $raw = null;
            foreach ((new \ReflectionMethod(EnvParameters::class, $method))->getParameters() as $parameter) {
                if ($parameter->getName() === 'raw') {
                    $raw = $parameter;
                }
            }
            $this->assertNotNull($raw, $method);
            $this->assertNotEmpty($raw->getAttributes(SensitiveParameter::class), $method);
        }
    }
}
