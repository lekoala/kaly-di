<?php

declare(strict_types=1);

namespace Kaly\Di;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Resolves an alias while preserving PSR-11 exception boundaries for the originally requested id.
 *
 * @internal
 */
final class ServiceDelegator
{
    public static function resolve(Container $container, string $id, string $target): object
    {
        try {
            $instance = $container->get($target);
            DefinitionGuard::assertMatchesClassId($instance, $id);
            return $instance;
        } catch (NotFoundExceptionInterface $e) {
            // PSR-11 reserves NotFound for the requested id itself. The miss
            // comes from the nested resolution: report it as a container error.
            throw new ContainerException("Unable to create object `{$id}`: {$e->getMessage()}", 0, $e);
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ContainerException(
                "Unable to create object `{$id}`, " . DefinitionGuard::exceptionDescription($e),
                0,
                $e,
            );
        }
    }
}
