<?php

declare(strict_types=1);

namespace Kaly\Di;

/**
 * Computes strict merge conflicts before any definitions are mutated.
 *
 * @internal
 */
final class DefinitionMerger
{
    /**
     * @param array{
     *     values: array<string, class-string|object>,
     *     aliases: array<string, string>,
     *     callbacks: array<string, array<int|string, \Closure>>,
     *     parameters: array<string, array<string, mixed>>,
     *     conventions: list<ConventionRule>
     * } $current
     * @param array{
     *     values: array<string, class-string|object>,
     *     aliases: array<string, string>,
     *     callbacks: array<string, array<int|string, \Closure>>,
     *     parameters: array<string, array<string, mixed>>,
     *     conventions: list<ConventionRule>
     * } $incoming
     */
    public static function assertCompatible(array $current, array $incoming): void
    {
        $currentIds = array_fill_keys([...array_keys($current['values']), ...array_keys($current['aliases'])], true);
        $incomingIds = [...array_keys($incoming['values']), ...array_keys($incoming['aliases'])];
        $collisions = array_values(array_filter($incomingIds, static fn(string $id): bool => array_key_exists(
            $id,
            $currentIds,
        )));

        $parameterCollisions = [];
        foreach ($incoming['parameters'] as $id => $entries) {
            foreach (array_keys($entries) as $name) {
                if (array_key_exists((string) $name, $current['parameters'][$id] ?? [])) {
                    $parameterCollisions[] = "{$id}::\${$name}";
                }
            }
        }

        $callbackCollisions = [];
        foreach ($incoming['callbacks'] as $id => $entries) {
            foreach (array_keys($entries) as $name) {
                if (array_key_exists($name, $current['callbacks'][$id] ?? [])) {
                    $callbackCollisions[] = "{$id}::{$name}";
                }
            }
        }

        $currentFroms = array_map(static fn(ConventionRule $rule): string => $rule->from, $current['conventions']);
        $duplicateFroms = [];
        foreach ($incoming['conventions'] as $rule) {
            if (in_array($rule->from, $currentFroms, true)) {
                $duplicateFroms[] = $rule->describe();
            }
        }

        if ($collisions === [] && $parameterCollisions === [] && $callbackCollisions === [] && $duplicateFroms === []) {
            return;
        }

        $sections = [];
        if ($collisions !== []) {
            sort($collisions);
            $sections[] = "Service ids already defined:\n- " . implode("\n- ", $collisions);
        }
        if ($parameterCollisions !== []) {
            sort($parameterCollisions);
            $sections[] = "Parameters already defined:\n- " . implode("\n- ", $parameterCollisions);
        }
        if ($callbackCollisions !== []) {
            sort($callbackCollisions);
            $sections[] = "Callbacks already defined:\n- " . implode("\n- ", $callbackCollisions);
        }
        if ($duplicateFroms !== []) {
            sort($duplicateFroms);
            $sections[] = "Conventions already defined:\n- " . implode("\n- ", $duplicateFroms);
        }
        throw new DefinitionException(
            "Cannot merge definitions because conflicts were found (use rebind() or remove() for intentional replacements):\n"
                . implode("\n", $sections),
        );
    }
}
