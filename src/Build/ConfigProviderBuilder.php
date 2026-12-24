<?php

declare(strict_types=1);

namespace Componenta\App\Build;

use Componenta\App\ConfigKey;
use Componenta\App\Internal\ConfigProviderDiscovery;
use Componenta\ClassFinder\ClassIteratorInterface;

/** Stores declarations only. Providers are still constructed and invoked at runtime. */
final readonly class ConfigProviderBuilder implements ApplicationBuilderInterface
{
    public function __construct(private ClassIteratorInterface $classes) {}

    public function build(BuildContext $build): void
    {
        $providers = [];
        foreach (ConfigProviderDiscovery::find($this->classes) as $name => $_) {
            $providers[] = $name;
        }
        $build->write(ConfigKey::CONFIG_PROVIDERS_ARTIFACT, $providers);
    }
}
