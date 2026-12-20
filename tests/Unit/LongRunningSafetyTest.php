<?php

use Ahmed3bead\LaravelHooks\BaseHookJob;
use Ahmed3bead\LaravelHooks\Contracts\HookJobInterface;
use Ahmed3bead\LaravelHooks\HookableTrait;
use Ahmed3bead\LaravelHooks\HookContext;
use Ahmed3bead\LaravelHooks\HookManager;
use Ahmed3bead\LaravelHooks\HookRegistry;
use Ahmed3bead\LaravelHooks\Jobs\QueuedHookJob;
use Ahmed3bead\LaravelHooks\Strategies\SyncHookStrategy;
use Illuminate\Support\Facades\Log;

/*
 * Regression tests for behaviour that matters in long-running workers
 * (Octane, Horizon) and for queued hooks.
 */

class SafetyCountingHook extends BaseHookJob
{
    public static int $runs = 0;

    protected int $retryAttempts = 1;

    protected int $retryDelay = 0;

    public function handle(HookContext $context): void
    {
        self::$runs++;
    }
}

class SafetyErrorHook extends BaseHookJob
{
    public static array $errors = [];

    protected int $retryAttempts = 1;

    protected int $retryDelay = 0;

    public function handle(HookContext $context): void
    {
        self::$errors[] = $context->result;
    }
}

class SafetyThrowingErrorHook extends BaseHookJob
{
    protected int $retryAttempts = 1;

    protected int $retryDelay = 0;

    public function handle(HookContext $context): void
    {
        strlen(); // ArgumentCountError (an \Error, not an \Exception)
    }
}

/** Implements the contract directly, without BaseHookJob and without execute(). */
class SafetyBareHook implements HookJobInterface
{
    public static int $runs = 0;

    public function handle(HookContext $context): void
    {
        self::$runs++;
    }

    public function shouldExecute(HookContext $context): bool
    {
        return true;
    }

    public function getPriority(): int
    {
        return 100;
    }

    public function getRetryAttempts(): int
    {
        return 1;
    }

    public function getRetryDelay(): int
    {
        return 0;
    }

    public function getTimeout(): int
    {
        return 30;
    }

    public function isAsync(): bool
    {
        return false;
    }

    public function getQueueName(): string
    {
        return 'default';
    }

    public function getMetadata(): array
    {
        return [];
    }
}

class SafetyService
{
    use HookableTrait;

    protected function registerHooks(): void
    {
        $this->afterHook('create', SafetyCountingHook::class);
        $this->syncHookWithLogic('after', 'create', function (HookContext $context) {
            // closure hooks make the registry unserializable
        });
    }

    public function create(): string
    {
        return $this->executeWithHooks('create', fn () => 'created');
    }

    public function fail(): void
    {
        $this->executeWithHooks('fail', function () {
            throw new TypeError('boom');
        });
    }
}

beforeEach(function () {
    SafetyCountingHook::$runs = 0;
    SafetyErrorHook::$errors = [];
    SafetyBareHook::$runs = 0;
});

test('registerHooks() runs once per class, not once per instance', function () {
    // Each request in a long-running worker builds a new service instance.
    (new SafetyService)->create();
    (new SafetyService)->create();
    (new SafetyService)->create();

    expect(SafetyCountingHook::$runs)->toBe(3)
        ->and(app(HookManager::class)->getStats()['total_target_hooks'])->toBe(2);
});

test('registerHooks() runs again after the registry is cleared', function () {
    (new SafetyService)->create();
    app(HookManager::class)->clearAll();

    (new SafetyService)->create();

    expect(SafetyCountingHook::$runs)->toBe(2)
        ->and(app(HookManager::class)->getStats()['total_target_hooks'])->toBe(2);
});

test('a queued hook job whose target uses the trait can be serialized', function () {
    // Closures held by the manager (middleware, conditional hooks) cannot be serialized.
    app(HookManager::class)->addMiddleware(fn (HookContext $context) => $context);

    $service = new SafetyService;
    $service->create(); // the service now holds the HookManager

    $context = new HookContext(
        method: 'create',
        phase: 'after',
        data: ['name' => 'x'],
        parameters: [],
        result: 'created',
        target: $service,
    );

    $payload = serialize(new QueuedHookJob(new SafetyCountingHook, $context));
    $job = unserialize($payload);

    expect($job)->toBeInstanceOf(QueuedHookJob::class);
});

test('an unserialized HookManager reconnects to the application registry', function () {
    $manager = app(HookManager::class);
    $manager->addSyncHook('App\\X', 'create', 'after', SafetyCountingHook::class);

    $copy = unserialize(serialize($manager));

    expect($copy->getRegistry())->toBe(app(HookRegistry::class))
        ->and($copy->getStats()['total_target_hooks'])->toBe(1);
});

test('error hooks fire when the method throws an \Error', function () {
    app(HookManager::class)->addSyncHook(SafetyService::class, 'fail', 'error', SafetyErrorHook::class);

    expect(fn () => (new SafetyService)->fail())->toThrow(TypeError::class);
    expect(SafetyErrorHook::$errors)->toHaveCount(1)
        ->and(SafetyErrorHook::$errors[0])->toBeInstanceOf(TypeError::class);
});

test('a hook throwing an \Error does not stop the other hooks or the caller', function () {
    $manager = app(HookManager::class);
    $manager->addSyncHook(SafetyService::class, 'create', 'after', SafetyThrowingErrorHook::class, ['priority' => 1]);

    $result = (new SafetyService)->create();

    expect($result)->toBe('created')
        ->and(SafetyCountingHook::$runs)->toBe(1);
});

test('the sync strategy does not retry an \Error', function () {
    $hook = new class extends BaseHookJob
    {
        public int $runs = 0;

        protected int $retryAttempts = 3;

        protected int $retryDelay = 1;

        public function handle(HookContext $context): void
        {
            $this->runs++;
            strlen();
        }
    };

    $started = microtime(true);
    expect(fn () => (new SyncHookStrategy)
        ->execute($hook, new HookContext('create', 'after', null, [], null, new class {})))
        ->toThrow(ArgumentCountError::class);

    expect($hook->runs)->toBe(1)
        ->and(microtime(true) - $started)->toBeLessThan(0.5);
});

test('hooks implementing only HookJobInterface run under every strategy path', function () {
    $manager = app(HookManager::class);
    $manager->addSyncHook('App\\Bare', 'create', 'after', SafetyBareHook::class);

    $context = new HookContext('create', 'after', null, [], null, new class {});
    $manager->getRegistry()->executeHooks('App\\Bare', 'create', 'after', $context);

    (new QueuedHookJob(new SafetyBareHook, $context))->handle();

    expect(SafetyBareHook::$runs)->toBe(2);
});

test('debugTarget does not include classes that only share a name prefix', function () {
    $registry = new HookRegistry;
    $registry->registerHook('App\\Order', 'create', 'after', SafetyCountingHook::class);
    $registry->registerHook('App\\OrderItem', 'create', 'after', SafetyCountingHook::class);

    expect(array_keys($registry->debugTarget('App\\Order')))->toBe(['App\\Order::create::after']);
});

test('registration and execution are not logged unless debug is on', function () {
    Log::spy();

    $registry = new HookRegistry;
    $registry->registerHook('App\\Quiet', 'create', 'after', SafetyCountingHook::class);
    $registry->executeHooks('App\\Quiet', 'create', 'after', new HookContext('create', 'after', null, [], null, new class {}));

    Log::shouldNotHaveReceived('debug');
    Log::shouldNotHaveReceived('info');
    expect(SafetyCountingHook::$runs)->toBe(1);
});

test('registration is logged when debug is on', function () {
    config()->set('laravel-hooks.debug', true);
    Log::spy();

    (new HookRegistry)->registerHook('App\\Loud', 'create', 'after', SafetyCountingHook::class);

    Log::shouldHaveReceived('debug')->with('Hook registered', Mockery::any());
});
