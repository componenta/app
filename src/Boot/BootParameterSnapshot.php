<?php

declare(strict_types=1);

namespace Componenta\App\Boot;

use ReflectionReference;

/** @internal */
final class BootParameterSnapshot
{
    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    public static function copy(array $params): array
    {
        $active = [];
        $snapshot = [];
        foreach (self::detach($params, $active) as $key => $value) {
            $snapshot[$key] = $value;
        }
        return $snapshot;
    }

    /**
     * @param array<array-key, mixed> $source
     * @param array<string, array<array-key, mixed>> $active
     * @return array<array-key, mixed>
     */
    private static function detach(array $source, array &$active): array
    {
        $replacements = [];
        foreach ($source as $key => $value) {
            $reference = ReflectionReference::fromArrayElement($source, $key);
            if (!is_array($value)) {
                if ($reference !== null) {
                    $replacements[$key] = $value;
                }
                continue;
            }
            if ($reference === null) {
                $replacements[$key] = self::detach($value, $active);
                continue;
            }

            $id = $reference->getId();
            if (isset($active[$id])) {
                // Point cycles into the snapshot instead of the caller's array.
                $replacements[$key] = &$active[$id];
                continue;
            }
            $active[$id] = [];
            $active[$id] = self::detach($value, $active);
            $replacements[$key] = $active[$id];
            unset($active[$id]);
        }
        return $replacements === [] ? $source : array_replace($source, $replacements);
    }
}
