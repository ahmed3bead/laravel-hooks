<?php

namespace Ahmed3bead\LaravelHooks;

use Ahmed3bead\LaravelHooks\Contracts\HookJobInterface;

/**
 * Runs a hook.
 *
 * BaseHookJob and ClosureHookJob wrap handle() in execute(), which adds their
 * before/after callbacks and error logging. A class that implements
 * HookJobInterface directly only has to provide handle(), so that is called
 * when there is no execute().
 */
final class HookInvoker
{
    public static function run(HookJobInterface $hook, HookContext $context): void
    {
        if (method_exists($hook, 'execute')) {
            $hook->execute($context);

            return;
        }

        $hook->handle($context);
    }
}
