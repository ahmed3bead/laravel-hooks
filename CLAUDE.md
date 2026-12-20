# CLAUDE.md — ahmedebead/laravel-hooks

This file is for AI assistants working in this repository.

## Package Identity

- **Package**: `ahmedebead/laravel-hooks`
- **Namespace**: `Ahmed3bead\LaravelHooks`
- **Type**: Standalone Laravel package (zero dependencies on `lara-crud`)
- **Purpose**: Lifecycle hook system for Laravel service classes

## Directory Structure

```
laravel-hooks/
├── config/
│   └── laravel-hooks.php          # Published config
├── src/
│   ├── Contracts/
│   │   ├── HookExecutionStrategy.php   # Strategy interface
│   │   ├── HookJobInterface.php        # Hook class interface
│   │   └── WrappedResponseInterface.php # For unwrapping custom responses
│   ├── Console/
│   │   ├── MakeHookCommand.php         # php artisan make:hook
│   │   └── HooksManagementCommand.php  # php artisan hooks:manage
│   ├── Jobs/
│   │   ├── QueuedHookJob.php
│   │   ├── HookChainJob.php
│   │   ├── BatchProcessorJob.php
│   │   └── BatchSchedulerJob.php
│   ├── Strategies/
│   │   ├── SyncHookStrategy.php
│   │   ├── QueuedHookStrategy.php
│   │   ├── DelayedHookStrategy.php
│   │   ├── BatchedHookStrategy.php
│   │   └── ConditionalHookStrategy.php
│   ├── BaseHookJob.php             # Abstract base; implements Template Method
│   ├── HookContext.php             # Value object passed to every hook
│   ├── HookInvoker.php             # Runs execute() if present, else handle()
│   ├── HookManager.php             # Public facade; use this to register/execute hooks
│   ├── HookRegistry.php            # Internal hook storage + strategy dispatch
│   ├── HookableTrait.php        # Adds hook support to any service class
│   └── LaravelHooksServiceProvider.php
├── tests/
│   ├── Pest.php
│   ├── TestCase.php                # Extends Orchestra Testbench
│   ├── Unit/
│   │   ├── HookContextTest.php
│   │   ├── HookRegistryTest.php
│   │   ├── HookManagerTest.php
│   │   ├── BaseHookJobTest.php
│   │   ├── StrategiesTest.php
│   │   ├── HookableTraitTest.php
│   │   └── LongRunningSafetyTest.php   # Octane/queue regressions
│   └── Feature/
│       ├── ServiceProviderTest.php
│       └── ArtisanCommandsTest.php
├── composer.json
├── phpunit.xml
└── README.md
```

## Common Commands

```bash
# Install dependencies
composer install

# Run tests
vendor/bin/pest
vendor/bin/pest --coverage
vendor/bin/pest tests/Unit
vendor/bin/pest tests/Feature

# Static analysis
composer analyse   # phpstan.neon.dist (level 5, src)

# Code formatting
vendor/bin/pint

# Validate composer.json
composer validate
```

## Key Design Decisions

### HookContext is a value object
All hook phases receive a `HookContext`. `getRequestData()` reads `request()`, which Laravel also provides in CLI and queue contexts.

### BaseHookJob.conditions structure
`$this->conditions` stores `['callable' => fn, 'description' => '...']` arrays. `shouldExecute()` calls `$condition['callable']($context)` — NOT `$condition($context)` directly.

### Strategy registration
`HookRegistry` initializes `sync`, `queue`, `delay`, `batch` strategies. `ConditionalHookStrategy` is a wrapper, not a first-class registered name — it must be registered manually with a custom name.

### BatchedHookStrategy is cache-backed
Batches live in the Laravel cache (`laravel-hooks:batch:<sha256>`), so they survive across processes. `Cache::add()` guards the scheduler job against duplicates.

### Long-running workers (Octane, Horizon)
`HookRegistry` and `HookManager` are singletons that live for the whole process. Never keep request state in them or in statics.
- `registerHooks()` runs once per class: `HookRegistry::markTargetInitialized()`; `clearAll()` resets it.
- `HookManager::__serialize()` returns nothing and `__unserialize()` reconnects to `app(HookManager::class)`, so a queued context whose target uses the trait never carries the registry or closures.
- Registration/dispatch/job-progress logs go through a `debugLog()` helper gated by `laravel-hooks.debug`.
- Catch `\Throwable`, not `\Exception`, wherever a hook failure must not escape.

### WrappedResponseInterface
`HookContext::getModelFromResult()`, `getDataFromResult()`, `getStatusCode()`, `getMessage()` all detect `WrappedResponseInterface`. If the consuming app's service returns a custom response object, it should implement this interface.

## Laravel Version Compatibility

| Laravel | PHP   | Orchestra Testbench |
|---------|-------|---------------------|
| 10.x    | 8.2+  | ^8.0                |
| 11.x    | 8.3+  | ^9.0                |
| 12.x    | 8.3+  | ^10.0               |
| 13.x    | 8.3+  | ^11.0               |

## Known Limitations / TODOs

- No Facade alias registered (users call `app(HookManager::class)` or inject it)
- No event dispatching around hook execution (could be added as a feature)

## Adding a New Strategy

1. Create `src/Strategies/MyStrategy.php` implementing `HookExecutionStrategy`
2. Register it in `HookRegistry::initializeStrategies()` OR let users register via `$hookManager->registerStrategy('name', $strategy)`
3. Nothing else: `HookManager::validateStrategy()` accepts every strategy the registry holds
4. Write tests in `tests/Unit/StrategiesTest.php`
