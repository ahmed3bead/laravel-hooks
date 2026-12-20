<?php

namespace Ahmed3bead\LaravelHooks\Jobs;

use Ahmed3bead\LaravelHooks\Contracts\HookJobInterface;
use Ahmed3bead\LaravelHooks\HookContext;
use Ahmed3bead\LaravelHooks\HookInvoker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Queued Hook Job
 *
 * This job handles the asynchronous execution of hook jobs
 * in Laravel's queue system with proper error handling and retries.
 */
class QueuedHookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;

    public int $timeout;

    public int $backoff;

    public function __construct(
        private HookJobInterface $hook,
        private HookContext $context
    ) {
        $this->tries = $hook->getRetryAttempts();
        $this->timeout = $hook->getTimeout();
        $this->backoff = $hook->getRetryDelay();
        $this->onQueue($hook->getQueueName());
    }

    /**
     * Execute the job
     */
    public function handle(): void
    {
        try {
            self::debugLog('Executing queued hook', [
                'hook' => get_class($this->hook),
                'context' => $this->context->toLogArray(),
                'attempt' => $this->attempts() + 1,
            ]);

            if ($this->hook->shouldExecute($this->context)) {
                HookInvoker::run($this->hook, $this->context);

                self::debugLog('Queued hook executed successfully', [
                    'hook' => get_class($this->hook),
                    'context_method' => $this->context->method,
                    'context_phase' => $this->context->phase,
                ]);
            } else {
                self::debugLog('Queued hook skipped due to conditions', [
                    'hook' => get_class($this->hook),
                    'context' => $this->context->toLogArray(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Queued hook execution failed', [
                'hook' => get_class($this->hook),
                'context' => $this->context->toLogArray(),
                'error' => $e->getMessage(),
                'attempt' => $this->attempts() + 1,
                'max_attempts' => $this->tries,
            ]);

            throw $e;
        }
    }

    /**
     * Handle job failure
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('Queued hook job failed permanently', [
            'hook' => get_class($this->hook),
            'context' => $this->context->toLogArray(),
            'error' => $exception->getMessage(),
            'attempts' => $this->attempts(),
        ]);

        // You can add additional failure handling here
        // such as sending notifications, storing failed jobs, etc.
    }

    /**
     * Get the tags for the job
     */
    public function tags(): array
    {
        return [
            'hook:'.get_class($this->hook),
            'method:'.$this->context->method,
            'phase:'.$this->context->phase,
            'target:'.get_class($this->context->target),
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
