<?php

declare(strict_types=1);

namespace Componenta\App\Boot;

use Componenta\App\ConfigKey;
use Componenta\ClassFinder\Attribute\ListenTo;
use Componenta\ClassFinder\Exception\ListenerAlreadyFinalizedException;
use Componenta\ClassFinder\FinalizableListenerInterface;
use Componenta\ClassFinder\FinalizationStateInterface;
use Componenta\Tokenizer\ClassInfo;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

#[ListenTo(Boot::class, deepSearch: true)]
final class BootMethodInvocation implements
    FinalizableListenerInterface,
    FinalizationStateInterface
{
    /** @var list<BootInvocation> */
    private array $invocations = [];
    private bool $isFinalized = false;
    /** @var array<string, true> */
    private array $seen = [];
    /** @var array<string, list<non-empty-string>>|null */
    private ?array $methodMap;

    public bool $finalized {
        get => $this->isFinalized;
    }

    /** @param array<array-key, mixed>|null $methodMap */
    public function __construct(
        private readonly BootInvocationRunnerInterface $runner,
        ?array $methodMap = null,
        private readonly bool $required = false,
    ) {
        $this->methodMap = self::snapshotMap($methodMap);
        if ($required && $this->methodMap === null) {
            throw new RuntimeException(sprintf('Required build artifact "%s" has an invalid method map.', ConfigKey::BOOT_ARTIFACT));
        }
    }

    public function handle(ClassInfo $info): void
    {
        if ($this->isFinalized) {
            throw ListenerAlreadyFinalizedException::forListener(self::class);
        }

        if ($info->isTrait) {
            return;
        }

        $key = strtolower(ltrim($info->fullyQualifiedName, '\\'));
        if (isset($this->seen[$key])) {
            return;
        }

        // A prepared entry with no boot methods needs neither autoload nor reflection.
        $names = $this->methodMap[$key] ?? null;
        if ($names === []) {
            $this->seen[$key] = true;
            return;
        }

        if ($names === null && $this->required) {
            throw new RuntimeException(sprintf(
                'Required build artifact "%s" has no entry for %s.',
                ConfigKey::BOOT_ARTIFACT,
                $info->fullyQualifiedName,
            ));
        }
        $extracted = $this->extract($info->reflector, $names);

        foreach ($extracted as $invocation) {
            $this->invocations[] = $invocation;
        }
        $this->seen[$key] = true;
    }

    public function finalize(): void
    {
        if ($this->isFinalized) {
            throw ListenerAlreadyFinalizedException::forListener(self::class);
        }

        $this->isFinalized = true;
        $invocations = $this->invocations;
        $this->invocations = [];
        $this->seen = [];
        $this->methodMap = null;

        $this->runner->run($invocations);
    }

    /**
     * @param ReflectionClass<covariant object> $reflection
     * @param list<non-empty-string>|null $names
     * @return list<BootInvocation>
     */
    private function extract(ReflectionClass $reflection, ?array $names): array
    {
        $methods = [];

        foreach ($this->attributes($reflection, $names) as $method => $attributes) {
            foreach ($attributes as $attribute) {
                $boot = $attribute->newInstance();

                $methods[] = new BootInvocation(
                    class: $reflection->getName(),
                    method: $method,
                    priority: $boot->priority,
                    params: $boot->params,
                );
            }
        }

        return $methods;
    }

    /**
     * @param ReflectionClass<covariant object> $reflection
     * @param list<non-empty-string>|null $names
     * @return iterable<string, list<ReflectionAttribute<Boot>>>
     */
    private function attributes(ReflectionClass $reflection, ?array $names): iterable
    {
        if ($names === null) {
            return self::sourceAttributes($reflection);
        }

        // Validate every entry before instantiating any attribute arguments.
        $prepared = [];
        foreach ($names as $name) {
            $method = $reflection->hasMethod($name) ? $reflection->getMethod($name) : null;
            $attributes = $method?->isPublic() ? $method->getAttributes(Boot::class) : [];
            if ($attributes === []) {
                if (!$this->required) {
                    return self::sourceAttributes($reflection);
                }
                throw new RuntimeException(sprintf(
                    'Required build artifact "%s" references an invalid boot method %s::%s.',
                    ConfigKey::BOOT_ARTIFACT,
                    $reflection->getName(),
                    $name,
                ));
            }
            $prepared[$method->getName()] = $attributes;
        }

        return $prepared;
    }

    /**
     * @param ReflectionClass<covariant object> $reflection
     * @return iterable<string, list<ReflectionAttribute<Boot>>>
     */
    private static function sourceAttributes(ReflectionClass $reflection): iterable
    {
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $attributes = $method->getAttributes(Boot::class);
            if ($attributes !== []) {
                yield $method->getName() => $attributes;
            }
        }
    }

    /**
     * @param array<array-key, mixed>|null $map
     * @return array<string, list<non-empty-string>>|null
     */
    private static function snapshotMap(?array $map): ?array
    {
        if ($map === null) {
            return null;
        }

        $snapshot = [];
        foreach ($map as $class => $methods) {
            if (!is_string($class) || $class === '' || !is_array($methods) || !array_is_list($methods)) {
                return null;
            }

            $names = [];
            $seen = [];
            foreach ($methods as $method) {
                if (!is_string($method) || $method === '' || isset($seen[strtolower($method)])) {
                    return null;
                }
                $seen[strtolower($method)] = true;
                $names[] = $method;
            }

            // The map describes a fixed build snapshot, not mutable caller state.
            $key = strtolower(ltrim($class, '\\'));
            if ($key === '' || (isset($snapshot[$key]) && $snapshot[$key] !== $names)) {
                return null;
            }
            $snapshot[$key] = $names;
        }

        return $snapshot;
    }
}
