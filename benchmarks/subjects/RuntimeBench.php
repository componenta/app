<?php

declare(strict_types=1);

namespace Componenta\App\Benchmarks;

use Componenta\App\AppFactoryInterface;
use Componenta\App\AppInterface;
use Componenta\App\Boot\BootContext;
use Componenta\App\Boot\BootInvocation;
use Componenta\App\Boot\BootInvocationRunnerInterface;
use Componenta\App\Boot\BootloaderInterface;
use Componenta\App\Boot\BootloaderProviderInterface;
use Componenta\App\Boot\BootTargetFactoryInterface;
use Componenta\App\Boot\ClassDiscoveryBootloader;
use Componenta\App\Boot\DateTimeBootloader;
use Componenta\App\Runner;
use Componenta\App\Scope;
use Componenta\Config\ContainerValue;
use Componenta\DI\Attribute\Config;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Env;
use LogicException;
use PhpBench\Attributes as Bench;

require_once dirname(__DIR__) . '/Support/Fixture.php';

#[Bench\BeforeMethods('setUp')]
#[Bench\Revs(1000)]
#[Bench\Iterations(7)]
#[Bench\Warmup(1)]
final class RuntimeBench
{
    private ContainerValue $container;
    private AppFactoryInterface $appFactory;
    private AppInterface $app;
    private BootTargetFactoryInterface $targetFactory;
    private BootloaderProviderInterface $provider;
    private BootContext $context;
    private BootInvocationRunnerInterface $runner;
    private BootInvocation $invocation;

    public function setUp(array $params = []): void
    {
        $this->container = Fixture::runtimeContainer();
        $this->appFactory = $this->container->get(AppFactoryInterface::class);
        $this->app = $this->appFactory->createApp(Scope::HTTP, $this->container);
        $this->targetFactory = $this->container->get(BootTargetFactoryInterface::class);
        $this->context = new BootContext(
            $this->container,
            Scope::HTTP,
            $this->targetFactory->create($this->app, Scope::HTTP),
        );
        $this->provider = $this->container->get(BootloaderProviderInterface::class);
        $this->runner = $this->container->get(BootInvocationRunnerInterface::class);
        if (isset($params['kind'])) {
            $value = match ($params['kind']) {
                'literal' => 42,
                'entry' => new EntryId('bench.entry'),
                'config' => new Config('bench.value'),
                'env' => new Env('BENCH_VALUE'),
            };
            $this->invocation = new BootInvocation(BenchmarkState::class, 'invoke', params: ['value' => $value]);
        }
        $this->verifyFixture($params);
    }

    private function verifyFixture(array $params): void
    {
        $target = $this->benchCreateBootTarget();
        $loaders = $this->benchSelectBootloaders();
        if (!$this->benchResolveApplication() instanceof BenchmarkApp
            || !$target instanceof BenchmarkTarget || $target->app !== $this->app
            || array_map(get_debug_type(...), $loaders) !== [
                DateTimeBootloader::class,
                ClassDiscoveryBootloader::class,
                BenchmarkBootloader::class,
            ]
        ) {
            throw new LogicException('Unexpected application, boot target or bootloader selection.');
        }
        $configurations = BenchmarkApp::$configurations;
        if ($this->benchRunnerWithoutDiscovery() !== 17 || BenchmarkApp::$configurations !== $configurations + 1) {
            throw new LogicException('The runner must configure the fixture and return its exit code.');
        }
        if (isset($params['kind'])) {
            $expected = match ($params['kind']) {
                'literal' => 42, 'entry' => 43, 'config' => 44, 'env' => 45,
            };
            $calls = BenchmarkState::$invocations;
            $this->benchBootInvocation($params);
            if (BenchmarkState::$invocations !== $calls + 1 || BenchmarkState::$lastArgument !== $expected) {
                throw new LogicException('The boot invocation must receive the selected argument.');
            }
        }
    }

    public function benchResolveApplication(): AppInterface
    {
        return $this->appFactory->createApp(Scope::HTTP, $this->container);
    }

    public function benchCreateBootTarget(): object
    {
        return $this->targetFactory->create($this->app, Scope::HTTP);
    }

    /** @return list<BootloaderInterface> */
    public function benchSelectBootloaders(): array
    {
        return iterator_to_array($this->provider->provideFor($this->context), preserve_keys: false);
    }

    public function parameterCases(): iterable
    {
        yield 'literal' => ['kind' => 'literal'];
        yield 'entry-id' => ['kind' => 'entry'];
        yield 'config' => ['kind' => 'config'];
        yield 'environment' => ['kind' => 'env'];
    }

    #[Bench\ParamProviders('parameterCases')]
    public function benchBootInvocation(array $params): void
    {
        $this->runner->run([$this->invocation]);
    }

    #[Bench\Revs(100)]
    public function benchRunnerWithoutDiscovery(): ?int
    {
        return Runner::run(Scope::HTTP, $this->container);
    }
}
