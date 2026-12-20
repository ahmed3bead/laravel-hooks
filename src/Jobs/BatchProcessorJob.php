<?php

namespace Ahmed3bead\LaravelHooks\Jobs;

use Ahmed3bead\LaravelHooks\Contracts\HookJobInterface;
use Ahmed3bead\LaravelHooks\HookInvoker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Batch Processor Job
 *
 * Processes multiple hooks in a single batch for better performance
 */
class BatchProcessorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(private array $batch)
    {
        $this->onQueue(config('laravel-hooks.batch_queue', 'batch'));
    }

    /**
     * Execute the batch
     */
    public function handle(): void
    {
        self::debugLog('Processing hook batch', [
            'batch_size' => count($this->batch),
            'timestamp' => now(),
        ]);

        $successful = 0;
        $failed = 0;

        foreach ($this->batch as $item) {
            try {
                $hook = $this->resolveHook($item);
                $context = $item['context'];

                if ($hook->shouldExecute($context)) {
                    HookInvoker::run($hook, $context);
                    $successful++;
                } else {
                    Log::debug('Batched hook skipped due to conditions', [
                        'hook' => get_class($hook),
                        'context' => $context->toLogArray(),
                    ]);
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Batched hook execution failed', [
                    'hook' => $item['hook_class'] ?? get_class($item['hook'] ?? new \stdClass),
                    'context' => $item['context']->toLogArray(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        self::debugLog('Hook batch processing completed', [
            'total' => count($this->batch),
            'successful' => $successful,
            'failed' => $failed,
        ]);
    }

    /**
     * Resolve a hook instance from a batch item.
     *
     * Supports both cache-backed format (hook_class string) and
     * legacy in-memory format (hook object).
     */
    private function resolveHook(array $item): HookJobInterface
    {
        // Cache-backed format: class name stored as string
        if (isset($item['hook_class'])) {
            $hookClass = $item['hook_class'];

            if (! is_string($hookClass) || ! class_exists($hookClass)) {
                throw new \RuntimeException('Batch item contains invalid hook class: '.(is_string($hookClass) ? $hookClass : gettype($hookClass)));
            }

            if (! is_a($hookClass, HookJobInterface::class, true)) {
                throw new \RuntimeException("Batch hook class does not implement HookJobInterface: {$hookClass}");
            }

            return app($hookClass);
        }

        // Legacy format: pre-instantiated hook object
        return $item['hook'];
    }

    /**
     * Handle job failure
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('Batch processor job failed', [
            'batch_size' => count($this->batch),
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * Get the tags for the job
     */
    public function tags(): array
    {
        return [
            'batch-processor',
            'size:'.count($this->batch),
        ];
    }

    /**
     * Progress logs are written only when laravel-hooks.debug is on:
     * one line per hook run is too much for a production log.
     */
    private static function debugLog(string $message, array $context = []): void
    {
        if (config('laravel-hooks.debug', false)) {
            Log::debug($message, $context);
        }
    }
}
