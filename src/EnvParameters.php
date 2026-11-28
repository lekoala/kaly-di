<?php

declare(strict_types=1);

namespace Kaly\Di;

use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * Maps constructor parameters to environment variables by naming convention.
 *
 * This is a pure composition helper: it never touches the container, never
 * loads a `.env` file and never runs during resolution. Reading the process
 * environment is opt-in (`$env = null`), and an explicit array is the only
 * source consulted.
 *
 * The convention is explicit: a required prefix plus the parameter name
 * converted to UPPER_SNAKE_CASE (`apiURL` becomes `API_URL`). Only variables
 * that are present are mapped, so constructor defaults and autowiring keep
 * working for everything else.
 *
 * Supported types are `string`, `int`, `float`, `bool` and their nullable
 * forms. Anything else (objects, arrays, enums, complex unions, `mixed`,
 * untyped or variadic parameters, by-reference parameters) is ignored: the
 * mapper only owns what it can honour, and fails explicitly on the rest.
 */
final class EnvParameters
{
    private const PREFIX_PATTERN = '/^[A-Z][A-Z0-9_]*$/';

    private const INT_PATTERN = '/^[+-]?(?:0|[1-9][0-9]*)$/D';

    private const FLOAT_PATTERN = '/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D';

    /**
     * Map the supported constructor parameters of a class to named arguments.
     *
     * `$env = null` reads the process environment: `$_ENV` wins over
     * `getenv()`, and an explicit null in `$_ENV` counts as present. An
     * explicit array is the only source consulted, even when empty. Values
     * must be strings or null.
     *
     * @param class-string $class
     * @param array<string, string|null>|null $env
     * @return array<string, string|int|float|bool|null>
     * @throws DefinitionException When the class, the prefix, the names or a
     * present value cannot be honoured
     */
    public static function map(string $class, string $prefix, #[\SensitiveParameter] ?array $env = null): array
    {
        $prefix = self::normalisePrefix($prefix);
        $reflection = self::reflect($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return [];
        }

        /** @var array<string, string> $owners */
        $owners = [];
        $parameters = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isVariadic() || $parameter->isPassedByReference()) {
                continue;
            }
            $type = self::scalarType($parameter);
            if ($type === null) {
                continue;
            }
            $variable = self::variable($parameter, $prefix, $class);
            if (array_key_exists($variable, $owners)) {
                throw new DefinitionException(sprintf(
                    'Parameters `$%s` and `$%s` of `%s` both map to `%s`.',
                    $owners[$variable],
                    $parameter->getName(),
                    $class,
                    $variable,
                ));
            }
            $owners[$variable] = $parameter->getName();

            $found = self::lookup($variable, $env);
            if (!$found[0]) {
                continue;
            }
            $parameters[$parameter->getName()] = self::convert($variable, $type, $found[1]);
        }
        return $parameters;
    }

    private static function normalisePrefix(string $prefix): string
    {
        $prefix = strtoupper(trim($prefix));
        $prefix = rtrim($prefix, '_');
        if ($prefix === '' || preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new DefinitionException(sprintf(
                'Prefix `%s` must start with a letter and contain only letters, digits and underscores.',
                $prefix,
            ));
        }
        return $prefix;
    }

    /**
     * @return ReflectionClass<object>
     */
    private static function reflect(string $class): ReflectionClass
    {
        if (!class_exists($class)) {
            throw new DefinitionException("`{$class}` is not a class.");
        }
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new DefinitionException("`{$class}` is not instantiable.");
        }
        return $reflection;
    }

    /**
     * The supported scalar type of a parameter, plus whether it accepts null.
     *
     * A nullable scalar is either a named type with `allowsNull()` or a union
     * of exactly one supported scalar and `null`. Every other type is not
     * owned by the mapper.
     *
     * @return array{type: ReflectionNamedType, nullable: bool}|null
     */
    private static function scalarType(ReflectionParameter $parameter): ?array
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType) {
            return self::isScalar($type) ? ['type' => $type, 'nullable' => $type->allowsNull()] : null;
        }
        if (!$type instanceof ReflectionUnionType) {
            return null;
        }
        $scalar = null;
        $nullable = false;
        foreach ($type->getTypes() as $member) {
            if (!$member instanceof ReflectionNamedType) {
                return null;
            }
            if ($member->isBuiltin() && $member->getName() === 'null') {
                $nullable = true;
                continue;
            }
            if ($scalar !== null || !self::isScalar($member)) {
                return null;
            }
            $scalar = $member;
        }
        return $scalar !== null && $nullable ? ['type' => $scalar, 'nullable' => true] : null;
    }

    private static function isScalar(ReflectionNamedType $type): bool
    {
        return $type->isBuiltin() && in_array($type->getName(), ['string', 'int', 'float', 'bool'], true);
    }

    private static function variable(ReflectionParameter $parameter, string $prefix, string $class): string
    {
        $suffix = self::suffix($parameter->getName());
        if ($suffix === null) {
            throw new DefinitionException(sprintf(
                'Parameter `$%s` of `%s` cannot be mapped to an environment variable.',
                $parameter->getName(),
                $class,
            ));
        }
        return $prefix . '_' . $suffix;
    }

    /**
     * Convert a parameter name to UPPER_SNAKE_CASE, or null when it cannot be
     * expressed as an environment variable name.
     *
     * Words split at `_`, at a lowercase-or-digit to uppercase transition, and
     * inside an uppercase run when the next character starts a new lowercase
     * word. Digits stay attached to the preceding word.
     */
    private static function suffix(string $name): ?string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1) {
            return null;
        }
        $words = [];
        $current = '';
        $length = strlen($name);
        for ($index = 0; $index < $length; $index++) {
            $character = $name[$index];
            if ($character === '_') {
                if ($current !== '') {
                    $words[] = $current;
                    $current = '';
                }
                continue;
            }
            if ($current !== '' && ctype_upper($character)) {
                $previous = $current[strlen($current) - 1];
                $nextIsLower = ($index + 1) < $length && ctype_lower($name[$index + 1]);
                if (!ctype_upper($previous) || $nextIsLower) {
                    $words[] = $current;
                    $current = '';
                }
            }
            $current .= $character;
        }
        if ($current !== '') {
            $words[] = $current;
        }
        return $words === [] ? null : strtoupper(implode('_', $words));
    }

    /**
     * @param array<string, string|null>|null $env
     * @return array{0: bool, 1: string|null}
     */
    private static function lookup(string $variable, #[\SensitiveParameter] ?array $env): array
    {
        if ($env !== null) {
            if (!array_key_exists($variable, $env)) {
                return [false, null];
            }
            return [true, self::sourceValue($variable, $env[$variable])];
        }
        if (array_key_exists($variable, $_ENV)) {
            return [true, self::sourceValue($variable, $_ENV[$variable])];
        }
        $value = getenv($variable);
        return $value === false ? [false, null] : [true, $value];
    }

    private static function sourceValue(string $variable, #[\SensitiveParameter] mixed $value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new DefinitionException("Environment variable `{$variable}` must be a string or null.");
        }
        return $value;
    }

    /**
     * @param array{type: ReflectionNamedType, nullable: bool} $type
     * @throws DefinitionException
     */
    private static function convert(string $variable, array $type, ?string $raw): string|int|float|bool|null
    {
        if ($raw === null) {
            if ($type['nullable']) {
                return null;
            }
            throw new DefinitionException("Environment variable `{$variable}` must not be null.");
        }
        return match ($type['type']->getName()) {
            'string' => $raw,
            'int' => self::integer($variable, $raw),
            'float' => self::float($variable, $raw),
            'bool' => self::boolean($variable, $raw),
            default => throw new DefinitionException("Environment variable `{$variable}` cannot be converted."),
        };
    }

    private static function integer(string $variable, string $raw): int
    {
        if (preg_match(self::INT_PATTERN, $raw) !== 1) {
            throw new DefinitionException("Environment variable `{$variable}` must be an integer.");
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if (!is_int($value)) {
            throw new DefinitionException("Environment variable `{$variable}` must be an integer.");
        }
        return $value;
    }

    private static function float(string $variable, string $raw): float
    {
        if (preg_match(self::FLOAT_PATTERN, $raw) !== 1) {
            throw new DefinitionException("Environment variable `{$variable}` must be a finite float.");
        }
        $value = (float) $raw;
        if (!is_finite($value)) {
            throw new DefinitionException("Environment variable `{$variable}` must be a finite float.");
        }
        return $value;
    }

    private static function boolean(string $variable, string $raw): bool
    {
        return match (strtolower($raw)) {
            'true', '1' => true,
            'false', '0' => false,
            default => throw new DefinitionException("Environment variable `{$variable}` must be a boolean."),
        };
    }
}
