<?php

declare(strict_types=1);

namespace Kaly\Di;

use InvalidArgumentException;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;

/**
 * Argument-side guards and the final shape of a resolved argument list.
 *
 * Kept out of Parameters so that class stays within complexity thresholds.
 * This is an implementation detail.
 *
 * @internal
 */
final class ArgumentGuard
{
    /**
     * Sentinel for an optional parameter that PHP declares without an exposed
     * default value (many internal functions). Such an argument must be
     * omitted rather than filled with null.
     */
    private static ?\stdClass $omittedMarker = null;

    /**
     * Reflection invocation cannot preserve the caller's references: an array
     * of arguments is unpacked by value, so a by-reference parameter would
     * emit a warning and leave the caller's variable untouched. Reject those
     * signatures up front instead of returning a misleading result.
     *
     * @param \ReflectionParameter[] $parameters
     * @throws InvalidArgumentException
     */
    public static function assertNoReferenceParameters(array $parameters): void
    {
        $references = [];
        foreach ($parameters as $parameter) {
            if ($parameter->isPassedByReference()) {
                $references[] = '$' . $parameter->getName();
            }
        }
        if ($references === []) {
            return;
        }

        sort($references);
        throw new InvalidArgumentException(
            'Parameters passed by reference are not supported: '
            . implode(', ', $references)
            . '. The injector cannot preserve the caller\'s references.',
        );
    }

    public static function omit(): \stdClass
    {
        return self::$omittedMarker ??= new \stdClass();
    }

    public static function isOmitted(mixed $value): bool
    {
        return self::$omittedMarker !== null && $value === self::$omittedMarker;
    }

    /**
     * Preserve the omission of trailing optional arguments.
     *
     * PHP exposes some optional parameters without a default value (notably in
     * internal functions: `array_keys($array, $filter_value = ..., $strict =
     * false)`). Passing null there changes the call. A trailing run of such
     * arguments, including the optional arguments that follow them, is
     * therefore dropped. An omitted argument that is followed by a provided or
     * container-resolved value is materialized as null when the signature
     * allows it.
     *
     * @param list<mixed> $resolved
     * @param list<bool> $solid Whether each value is provided or resolved (not a reflection fallback)
     * @param array<int,\ReflectionParameter> $omitted
     * @return list<mixed>
     * @throws UnresolvableParameterException
     */
    public static function finalize(array $resolved, array $solid, array $omitted): array
    {
        if ($omitted === []) {
            return $resolved;
        }

        // An explicitly provided or container-resolved value cannot be omitted.
        $lastSolid = -1;
        foreach ($solid as $index => $isSolid) {
            if ($isSolid) {
                $lastSolid = $index;
            }
        }

        // Drop the optional tail that follows the last resolved value.
        $tailStart = null;
        foreach (array_keys($omitted) as $index) {
            if ($index > $lastSolid) {
                $tailStart = $index;
                break;
            }
        }
        if ($tailStart !== null) {
            $resolved = array_slice($resolved, 0, $tailStart);
            $omitted = array_filter($omitted, static fn(int $index): bool => $index < $tailStart, ARRAY_FILTER_USE_KEY);
        }

        foreach ($omitted as $index => $parameter) {
            if ($parameter->allowsNull()) {
                $resolved[$index] = null;
                continue;
            }
            throw self::unresolvable($parameter);
        }

        return array_values($resolved);
    }

    /**
     * Where a parameter was declared, e.g. `App\Controller\IndexController::__construct()`,
     * or an empty string when it cannot be named (a closure). Naming the
     * declaring class and method keeps a failure readable when several
     * constructors are resolved in a chain.
     */
    public static function location(ReflectionParameter $parameter): string
    {
        $function = $parameter->getDeclaringFunction();
        $class = $parameter->getDeclaringClass();
        if ($class !== null) {
            return ' of ' . $class->getName() . '::' . $function->getName() . '()';
        }
        // Closures are named "{closure}": it identifies nothing.
        return str_starts_with($function->getName(), '{') ? '' : ' of ' . $function->getName() . '()';
    }

    public static function unresolvable(ReflectionParameter $parameter): UnresolvableParameterException
    {
        $type = $parameter->getType();

        $diagnosis = '';
        $diagnosisFailure = null;
        try {
            $diagnosis = self::diagnosis($parameter, $type);
        } catch (\Throwable $failure) {
            // The diagnosis is best-effort guidance on an already-failed
            // resolution: a lookup failure (for example an autoloader that
            // throws for the missing type, reachable when a strict PSR-11
            // container reports has() === false without loading it) must
            // never replace this exception. Keep it as previous instead.
            $diagnosisFailure = $failure;
        }

        return new UnresolvableParameterException(
            sprintf(
                'Cannot resolve required parameter #%d ($%s)%s of type %s.%s',
                $parameter->getPosition(),
                $parameter->getName(),
                self::location($parameter),
                $type === null ? 'mixed' : (string) $type,
                $diagnosis,
            ),
            0,
            $diagnosisFailure,
            $parameter->getName(),
        );
    }

    /**
     * What to inspect next, on the failing path only.
     *
     * Only a single named type is diagnosed: builtin types get a generic
     * hint, and union or intersection types get none, because no single
     * candidate can be named. This runs once resolution has already failed,
     * so the autoloading existence checks below never run on the normal
     * resolution path. A nullable or defaulted parameter whose class does
     * not exist never reaches here: it already received null or its default.
     *
     * The wording names no Kaly-specific API (no bind()/factory()/parameters()):
     * the Injector resolves through any PSR-11 container, so the advice
     * must stay true there too.
     */
    private static function diagnosis(ReflectionParameter $parameter, ?ReflectionType $type): string
    {
        if ($type === null) {
            return '';
        }
        if (!$type instanceof ReflectionNamedType) {
            return '';
        }
        if ($type->isBuiltin()) {
            return ' No value was provided for this parameter: pass it explicitly or configure it with the container.';
        }

        $name = TypeMatcher::className($type, $parameter->getDeclaringClass());
        if (!class_exists($name) && !interface_exists($name)) {
            return " Type `{$name}` is not a loadable class or interface. Check its namespace and the Composer autoload configuration.";
        }

        $reflection = ReflectionCache::reflection($name)[0];
        if ($reflection->isInterface()) {
            return " Type `{$name}` is an interface with no implementation bound in the container. Bind one explicitly in the container, or provide the parameter explicitly.";
        }
        if ($reflection->isAbstract()) {
            return " Type `{$name}` is an abstract class with no concrete binding in the container. Bind a concrete implementation in the container, or provide the parameter explicitly.";
        }
        if ($reflection->isEnum()) {
            return " Type `{$name}` is an enum: it cannot be built by the container. Provide the parameter explicitly.";
        }
        if ($reflection->isInternal()) {
            return " Type `{$name}` is an internal class and is never auto-wired. Define it explicitly in the container, or provide the parameter explicitly.";
        }
        if (!$reflection->isInstantiable()) {
            return " Type `{$name}` is not instantiable and is never auto-wired. Define it explicitly in the container, or provide the parameter explicitly.";
        }

        return '';
    }
}
