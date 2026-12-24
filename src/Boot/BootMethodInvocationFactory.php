<?php

declare(strict_types=1);

namespace Componenta\App\Boot;

use Componenta\App\Build\PreparedBuild;
use Componenta\App\ConfigKey;
use Componenta\Config\ContainerValue;

final class BootMethodInvocationFactory
{
    public function __invoke(ContainerValue $container): BootMethodInvocation
    {
        $build = $container->has(ConfigKey::PREPARED_BUILD)
            ? $container->service(ConfigKey::PREPARED_BUILD, PreparedBuild::class)
            : null;

        return new BootMethodInvocation(
            $container->service(BootInvocationRunnerInterface::class),
            $build?->read(ConfigKey::BOOT_ARTIFACT),
            required: $build?->isRequired(ConfigKey::BOOT_ARTIFACT) ?? false,
        );
    }
}
