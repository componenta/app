<?php

declare(strict_types=1);

namespace Componenta\App\Build;

use Componenta\App\Config\ConfigDefinitionInterface;
use Componenta\App\Config\ConfigFactory;
use Componenta\App\ConfigKey;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Stdlib\PathResolverInterface;
use RuntimeException;

/** Fresh source composition for build operations; never runs application bootloaders. */
final class ApplicationBuildRunner
{
    /**
     * @param ConfigDefinitionInterface|callable(): ConfigDefinitionInterface $definition
     * @param list<string> $requiredArtifacts
     */
    public static function build(
        PathResolverInterface $paths,
        ConfigDefinitionInterface|callable $definition,
        ?Environment $environment = null,
        array $requiredArtifacts = [],
    ): PreparedBuild {
        $previousDirectory = getcwd();
        if ($previousDirectory === false || !chdir($paths->baseDir)) {
            throw new RuntimeException('Unable to select the application build directory.');
        }
        try {
            $result = ConfigFactory::create($paths, $definition, $environment, source: true, requiredArtifacts: $requiredArtifacts);
            $container = (new ContainerFactory())->create($result->config, $result->dependencies);

            return $container->service(ApplicationBuildOrchestrator::class)->build();
        } finally {
            chdir($previousDirectory);
        }
    }

    public static function clean(PathResolverInterface $paths): void
    {
        // Unpublishing needs only the store location, even when dotenv is invalid.
        (new BuildStore($paths->resolve(ConfigKey::DEFAULT_CACHE_BUILD_DIR)))->clean();
    }

    private function __construct() {}
}
