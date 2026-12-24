<?php

declare(strict_types=1);

namespace Componenta\App\Internal;

use Componenta\App\Config\AsConfig;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Reflection\Reflection;
use ReflectionClass;

/** @internal Shared declaration order for source configuration and the prepared index. */
final class ConfigProviderDiscovery
{
    /** @return iterable<string, ReflectionClass<covariant object>> */
    public static function find(ClassIteratorInterface $classes): iterable
    {
        $seen = [];
        foreach ($classes as $class) {
            $name = $class->fullyQualifiedName;
            $key = strtolower(ltrim($name, '\\'));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $reflection = $class->reflector;
            if (Reflection::hasMetadata($reflection, AsConfig::class)) {
                yield $name => $reflection;
            }
        }
    }

    private function __construct() {}
}
