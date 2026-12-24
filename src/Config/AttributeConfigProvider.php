<?php

declare(strict_types=1);

namespace Componenta\App\Config;

use Componenta\App\Internal\ConfigProviderDiscovery;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Config\Exception\ConfigException;
use ReflectionClass;
use Throwable;

final readonly class AttributeConfigProvider implements DiscoveryAwareConfigProviderInterface
{
    /** @var list<class-string>|null */
    private ?array $providerClasses;

    /** @param list<class-string>|null $providerClasses */
    public function __construct(
        private ?ClassIteratorInterface $discovered = null,
        ?array $providerClasses = null,
    ) {
        // Retain structural membership/order without caller-owned reference slots.
        $this->providerClasses = $providerClasses === null
            ? null
            : array_map(static fn ($class) => $class, $providerClasses);
    }

    public function withDiscovered(?ClassIteratorInterface $discovered): static
    {
        return new self($discovered);
    }

    /** @param list<class-string> $classes Trusted structural metadata from the selected build. */
    public function withPreparedProviders(array $classes): self
    {
        return new self($this->discovered, $classes);
    }

    /** @return iterable<array<array-key, mixed>> */
    public function __invoke(): iterable
    {
        foreach ($this->providers() as $reflection) {
            try {
                $provider = $reflection->newInstance();
                if (!is_callable($provider)) {
                    throw new ConfigException('Config provider must be callable.');
                }

                $provided = $provider();
                if (is_array($provided)) {
                    yield $provided;
                    continue;
                }

                if (!is_iterable($provided)) {
                    throw new ConfigException(sprintf(
                        'Config provider must return array or iterable, %s given.',
                        get_debug_type($provided),
                    ));
                }

                // Iterating a lazy provider is part of invoking it. Keep
                // the same diagnostic boundary for eager and deferred errors.
                foreach ($provided as $contribution) {
                    if (!is_array($contribution)) {
                        throw new ConfigException(sprintf(
                            'Config contribution must be an array, %s given.',
                            get_debug_type($contribution),
                        ));
                    }

                    yield $contribution;
                }
            } catch (Throwable $e) {
                throw new ConfigException(
                    sprintf('Failed to load config from %s: %s', $reflection->getName(), $e->getMessage()),
                    previous: $e,
                );
            }
        }
    }

    /** @return iterable<ReflectionClass<covariant object>> */
    private function providers(): iterable
    {
        if ($this->providerClasses !== null) {
            foreach ($this->providerClasses as $class) {
                yield new ReflectionClass($class);
            }
            return;
        }
        if ($this->discovered !== null) {
            yield from ConfigProviderDiscovery::find($this->discovered);
        }
    }
}
