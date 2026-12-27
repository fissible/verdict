<?php

declare(strict_types=1);

namespace Fissible\Verdict\LaravelAi;

use Laravel\Ai\Events\ToolFailed;
use Throwable;
use WeakMap;

/**
 * Ends the run when a Verdict tool fails, rather than letting Laravel AI recover the failure.
 *
 * Since laravel/ai v1.4.0 a tool's exception is turned into a failed tool result the model reads
 * ("The tool call failed: <message>") and the run continues. A Verdict tool's handler is the whole
 * boundary (gates, evidence, the binding guard, approval consumption, and the executor), so
 * recovering it would put an unredacted boundary exception into model context and invite a retry of
 * a call that may already have executed. Upstream recovers only the handler's own exception; one
 * thrown from a ToolFailed listener still fails the run, and is thrown before the failure message
 * is built. On earlier versions the handler's exception already propagated, so rethrowing it here
 * changes nothing.
 *
 * A Verdict tool inside a sub-agent fails the sub-agent's own tool call with the same exception
 * object, so every exception rethrown here is remembered and rethrown again at each enclosing
 * level. Without that, the outer run would recover it.
 */
final class HaltRunOnVerdictToolFailure
{
    /** @var WeakMap<Throwable, true> */
    private WeakMap $halting;

    public function __construct()
    {
        $this->halting = new WeakMap;
    }

    /**
     * @throws Throwable
     */
    public function handle(ToolFailed $event): void
    {
        if (! $event->tool instanceof AbstractVerdictTool && ! isset($this->halting[$event->exception])) {
            return;
        }

        $this->halting[$event->exception] = true;

        throw $event->exception;
    }
}
