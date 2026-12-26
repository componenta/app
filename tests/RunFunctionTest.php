<?php

declare(strict_types=1);

use Componenta\App\Scope;
use Componenta\Stdlib\PathResolver;

use function Componenta\App\run;

if (!function_exists('Componenta\\App\\run')) {
    require_once dirname(__DIR__) . '/src/functions.php';
}

function createRunFunctionProjectRoot(string $suffix): string
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'componenta-app-run-' . $suffix . '-' . bin2hex(random_bytes(4));

    if (!mkdir($root . DIRECTORY_SEPARATOR . 'config', 0777, true) && !is_dir($root . DIRECTORY_SEPARATOR . 'config')) {
        throw new RuntimeException("Unable to create test project root {$root}.");
    }

    return $root;
}

function removeRunFunctionProjectRoot(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    (new \Symfony\Component\Filesystem\Filesystem())->remove($path);
}

describe('run function', function () {
    it('runs the scoped application and propagates an explicit process exit code', function (?int $code): void {
        $root = createRunFunctionProjectRoot('success');

        file_put_contents($root . '/config/container.php', <<<'PHP'
<?php

declare(strict_types=1);

use Componenta\App\AppFactoryInterface;
use Componenta\App\AppInterface;
use Componenta\App\Boot\BootContext;
use Componenta\App\Boot\BootloaderProviderInterface;
use Componenta\App\Boot\BootTargetFactoryInterface;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Scope\ScopeInterface;
use Psr\Container\ContainerInterface;

return new class implements ContainerInterface {
    public function get(string $id): mixed
    {
        return match ($id) {
            Config::class => new Config([], new Environment([])),
            AppFactoryInterface::class => new class implements AppFactoryInterface {
                public function createApp(ScopeInterface $scope, ContainerValue $container): AppInterface
                {
                    return new class implements AppInterface {
                        public function run(): ?int
                        {
                            file_put_contents(getcwd() . '/run.marker', '1');

                            return TEST_APP_EXIT_CODE;
                        }
                    };
                }
            },
            BootTargetFactoryInterface::class => new class implements BootTargetFactoryInterface {
                public function create(AppInterface $app, ScopeInterface $scope): object
                {
                    return new stdClass();
                }
            },
            BootloaderProviderInterface::class => new class implements BootloaderProviderInterface {
                public function provideFor(BootContext $context): iterable
                {
                    return [];
                }
            },
            default => throw new RuntimeException("Missing test entry {$id}."),
        };
    }

    public function has(string $id): bool
    {
        return in_array($id, [
            Config::class,
            AppFactoryInterface::class,
            BootTargetFactoryInterface::class,
            BootloaderProviderInterface::class,
        ], true);
    }
};
PHP);
        file_put_contents($root . '/entry.php', <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1];

define('TEST_APP_EXIT_CODE', $argv[2] === 'null' ? null : (int) $argv[2]);

Componenta\App\run(Componenta\App\Scope::CLI, new Componenta\Stdlib\PathResolver(__DIR__));
file_put_contents(__DIR__ . '/continued.marker', '1');
PHP);

        try {
            $process = proc_open(
                [PHP_BINARY, $root . '/entry.php', dirname(__DIR__) . '/vendor/autoload.php', $code === null ? 'null' : (string) $code],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                $root,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Unable to run the application entrypoint.');
            }
            try {
                $output = stream_get_contents($pipes[1]);
            } finally {
                fclose($pipes[1]);
                $exitCode = proc_close($process);
            }

            expect($output)->toBe('')
                ->and($exitCode)->toBe($code ?? 0)
                ->and($root . '/run.marker')->toBeFile()
                ->and(is_file($root . '/continued.marker'))->toBe($code === null);
        } finally {
            removeRunFunctionProjectRoot($root);
        }
    })->with(['null' => [null], 'zero' => [0], 'nonzero' => [17]]);

    it('requires the project container file to return a PSR-11 container', function (): void {
        $root = createRunFunctionProjectRoot('invalid-container');
        $previousDirectory = getcwd();

        file_put_contents($root . '/config/container.php', <<<'PHP'
<?php

declare(strict_types=1);

return [];
PHP);

        try {
            expect(static fn () => run(Scope::CLI, new PathResolver($root)))
                ->toThrow(RuntimeException::class, 'config/container.php must return a PSR-11 container.');
        } finally {
            if ($previousDirectory !== false) {
                chdir($previousDirectory);
            }

            removeRunFunctionProjectRoot($root);
        }
    });
});
