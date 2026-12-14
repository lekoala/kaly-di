<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Kaly\Di\DefinitionException;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\TestObject;
use Kaly\Tests\Mocks\TestObject2;
use PHPUnit\Framework\TestCase;

class DefinitionsValidationTest extends TestCase
{
    public function testBindRejectsPositionalParametersBeforeMutatingDefinitions(): void
    {
        $definitions = Definitions::create()->parameter('service', 'v', 'existing');

        try {
            $definitions->bind('service', TestObject2::class, ['v' => 'configured', 'positional']);
            $this->fail('Expected bind() to reject positional parameters');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('Configured parameters must use named arguments', $e->getMessage());
        }

        $this->assertFalse($definitions->has('service'));
        $this->assertSame(['v' => 'existing'], $definitions->parametersFor('service'));

        $fresh = Definitions::create();
        try {
            $fresh->bind('fresh', TestObject2::class, ['positional']);
            $this->fail('Expected bind() to reject positional parameters');
        } catch (DefinitionException $e) {
            $this->assertStringContainsString('Configured parameters must use named arguments', $e->getMessage());
        }
        $this->assertFalse($fresh->has('fresh'));
        $this->assertSame([], $fresh->parametersFor('fresh'));

        // The failed registrations did not alter the builder; a valid bind still works.
        $definitions->bind('service', TestObject2::class, ['v' => 'configured']);
        $this->assertSame('configured', $definitions->createContainer()->get('service')->v);
    }

    public function testDefaultsWithoutParametersIsANoOp(): void
    {
        $definitions = Definitions::create();
        $this->assertSame($definitions, $definitions->defaults('logger'));

        $this->assertFalse($definitions->has('logger'));
        $this->assertSame([], $definitions->parametersFor('logger'));

        // No empty configuration entry may reserve the id against alias().
        $definitions->alias('logger', TestObject::class);
        $this->assertSame(TestObject::class, $definitions->aliasFor('logger'));

        // Like parameters($id), an empty call on an alias is also a no-op.
        $aliased = Definitions::create()->bind('service', TestObject::class)->alias('alias', 'service');
        $this->assertSame($aliased, $aliased->defaults('alias'));
        $this->assertSame([], $aliased->parametersFor('alias'));
    }

    public function testDefaultsWithoutParametersDoesNotRegisterAConfigurationEntry(): void
    {
        $definitions = Definitions::create()->defaults('logger');

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('no definition, alias or configuration was found');
        $definitions->remove('logger');
    }
}
