<?php

declare(strict_types=1);

use Componenta\App\Boot\Boot;
use Componenta\App\Boot\BootMethodInvocation;
use Componenta\App\Build\ApplicationBuildOrchestrator;
use Componenta\App\Config\ConfigDefinition;
use Componenta\App\Config\ConfigFactory;
use Componenta\App\Config\DiscoveryDefinition;
use Componenta\App\ConfigKey;
use Componenta\App\ConfigProvider;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\Env;
use Componenta\DI\ContainerFactory;
use Componenta\Stdlib\PathResolver;
use Componenta\Tokenizer\ClassInfo;

final class BootBuildValue
{
    public static int $constructions = 0;
    public static ?Throwable $failure = null;
    public int $uses = 0;
    public function __construct()
    {
        ++self::$constructions;
        if (self::$failure !== null) { throw self::$failure; }
    }
}

class BootBuildParent
{
    public static array $calls = [];
    #[Boot(priority: -1)]
    public static function inherited(): void { self::$calls[] = 'inherited'; }
}

final class BootBuildChild extends BootBuildParent
{
    private function hidden(): void {}
    public function unrelated(): void {}

    #[Boot(priority: 5, params: ['name' => new Env('BOOT_NAME'), 'value' => new BootBuildValue()])]
    #[Boot(priority: 5, params: ['name' => 'second', 'value' => new BootBuildValue()])]
    public static function start(string $name, BootBuildValue $value): void
    {
        self::$calls[] = $name . ':' . ++$value->uses;
    }
}

function removeBootBuildRoot(string $root): void
{
    (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
}

it('rejects invalid required boot metadata before invoking methods and recovers when optional', function (array $map): void {
    $root = sys_get_temp_dir() . '/componenta_boot_policy_' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $paths = new PathResolver($root);
    $env = new Environment(['BOOT_NAME' => 'fallback']);
    $store = ConfigFactory::buildStore($paths, $env);
    $boot = static function (array $required) use ($paths, $env): void {
        $result = ConfigFactory::create($paths, new ConfigDefinition([new ConfigProvider()]), $env, requiredArtifacts: $required);
        $container = (new ContainerFactory())->create($result->config, $result->dependencies);
        $listener = $container->get(BootMethodInvocation::class);
        $listener->handle(new ClassInfo(BootBuildChild::class));
        $listener->finalize();
    };

    try {
        $build = $store->begin();
        $build->write(ConfigKey::BOOT_ARTIFACT, $map);
        $store->publish($build);
        BootBuildParent::$calls = [];
        BootBuildValue::$constructions = 0;

        expect(fn () => $boot([ConfigKey::BOOT_ARTIFACT]))->toThrow(RuntimeException::class, ConfigKey::BOOT_ARTIFACT);
        expect(BootBuildParent::$calls)->toBe([])
            ->and(BootBuildValue::$constructions)->toBe(0);

        $boot([]);
        expect(BootBuildParent::$calls)->toBe(['fallback:1', 'second:1', 'inherited'])
            ->and(BootBuildValue::$constructions)->toBe(2);
    } finally {
        removeBootBuildRoot($root);
    }
})->with([
    'numeric class key' => [[0 => ['start']]],
    'ambiguous class keys' => [[BootBuildChild::class => [], 'bootbuildchild' => ['start']]],
    'empty class name' => [['\\' => ['start']]],
    'non-list' => [[BootBuildChild::class => [2 => 'start']]],
    'wrong type' => [[BootBuildChild::class => [false]]],
    'empty name' => [[BootBuildChild::class => ['']]],
    'duplicate' => [[BootBuildChild::class => ['start', 'START']]],
    'missing class entry' => [[]],
    'missing method' => [[BootBuildChild::class => ['start', 'absent']]],
    'private method' => [[BootBuildChild::class => ['hidden']]],
    'method without Boot' => [[BootBuildChild::class => ['start', 'unrelated']]],
]);

it('builds boot metadata without instantiating attributes and preserves native invocation semantics', function (): void {
    $root = sys_get_temp_dir() . '/componenta_boot_build_' . bin2hex(random_bytes(8));
    mkdir($root . '/src', 0700, true);
    file_put_contents($root . '/src/Boot.php', '<?php final class BootBuildChild {}');
    $load = static function (string $name) use ($root) {
        $result = ConfigFactory::create(new PathResolver($root), new ConfigDefinition(
            providers: [new ConfigProvider()],
            discovery: new DiscoveryDefinition(['src']),
        ), new Environment(['BOOT_NAME' => $name]));
        return (new ContainerFactory())->create($result->config, $result->dependencies);
    };
    $boot = static function ($container): array {
        BootBuildParent::$calls = [];
        $listener = $container->get(BootMethodInvocation::class);
        foreach ($container->get(ClassIteratorInterface::class) as $class) { $listener->handle($class); }
        $listener->finalize();
        return BootBuildParent::$calls;
    };
    try {
        expect($boot($load('source')))->toBe(['source:1', 'second:1', 'inherited']);
        BootBuildValue::$constructions = 0;
        $builder = $load('build')->get(ApplicationBuildOrchestrator::class);
        expect(BootBuildValue::$constructions)->toBe(0);
        $prepared = $builder->build();
        $bootMap = $root . '/var/cache/build/generations/' . $prepared->generation . '/app.boot.php';
        $classMap = $root . '/var/cache/build/generations/' . $prepared->generation . '/app.discovery.php';
        expect(BootBuildValue::$constructions)->toBe(0)
            ->and(is_file($bootMap))->toBeTrue();
        expect($boot($load('built')))->toBe(['built:1', 'second:1', 'inherited'])
            ->and($boot($load('again')))->toBe(['again:1', 'second:1', 'inherited']);
        $failure = BootBuildValue::$failure = new DomainException('Attribute parameter failed.');
        try {
            $boot($load('failing'));
            test()->fail('Native attribute construction must still fail.');
        } catch (DomainException $caught) {
            expect($caught)->toBe($failure);
        } finally { BootBuildValue::$failure = null; }

        // A structurally valid map from another build must not suppress boot methods.
        $currentMap = require $bootMap;
        $oldMap = ['version' => $currentMap['version'], 'generation' => str_repeat('f', 32), 'payload' => ['BootBuildChild' => []]];
        file_put_contents($bootMap, '<?php return ' . var_export($oldMap, true) . ';');
        expect($boot($load('mixed-generation')))->toBe(['mixed-generation:1', 'second:1', 'inherited']);

        foreach ([
            '<?php return false;',
            '<?php return ' . var_export(array_replace($currentMap, ['payload' => ['BootBuildChild' => [false]]]), true) . ';',
            '<?php return ' . var_export(array_replace($currentMap, ['payload' => ['BootBuildChild' => ['start', 'start']]]), true) . ';',
            '<?php return ' . var_export(array_replace($currentMap, ['payload' => ['BootBuildChild' => ['missingMethod']]]), true) . ';',
            '<?php return [;',
            '<?php throw new LogicException("Invalid map");',
        ] as $invalidMap) {
            file_put_contents($bootMap, $invalidMap);
            expect($boot($load('fallback')))->toBe(['fallback:1', 'second:1', 'inherited']);
        }
        file_put_contents($bootMap, '<?php return ["BootBuildChild" => []];');
        unlink($classMap);
        expect($boot($load('source-again')))->toBe(['source-again:1', 'second:1', 'inherited']);
        $load('rebuild')->get(ApplicationBuildOrchestrator::class)->build();
        expect($boot($load('rebuilt')))->toBe(['rebuilt:1', 'second:1', 'inherited']);
    } finally {
        removeBootBuildRoot($root);
    }
});
