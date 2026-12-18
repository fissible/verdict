<?php

declare(strict_types=1);

use Fissible\Verdict\Actions\ActionContext;
use Fissible\Verdict\Actions\ActionEnvelope;
use Fissible\Verdict\Actions\AuthorizedAction;
use Fissible\Verdict\Actions\InvocationContext;
use Fissible\Verdict\Capabilities\Capability;
use Fissible\Verdict\Contracts\CapabilityAuthorizer;
use Fissible\Verdict\Decisions\Decision;
use Fissible\Verdict\LaravelAi\HaltRunOnVerdictToolFailure;
use Fissible\Verdict\VerdictManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Gateway\FakeTextGateway;
use Laravel\Ai\Gateway\TextGenerationLoop;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\AgentTool;
use Laravel\Ai\Tools\Request;

/*
 * laravel/ai #1191 (v1.4.0) recovers a tool's exception into a failed tool result the model reads
 * ("The tool call failed: <message>") and lets the run continue. For a Verdict tool that would put
 * an unredacted boundary exception in model context and invite a retry of a call that may already
 * have executed, so Verdict ends the run instead (#570). Tools that are not Verdict's keep upstream's
 * behavior.
 */

final readonly class HaltRunTarget
{
    public function __construct(public int $id) {}
}

final class HaltRunDefinition implements Tool
{
    public function description(): Stringable|string
    {
        return 'Perform the protected operation.';
    }

    public function handle(Request $request): Stringable|string
    {
        return 'The bound executor should handle this operation.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

/** A tool that is not Verdict's, failing the same way: the positive control for recovery. */
final class HaltRunPlainFailingTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Fails without Verdict involvement.';
    }

    public function handle(Request $request): Stringable|string
    {
        throw new RuntimeException('Plain tool infrastructure is unavailable.');
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

final class HaltRunAgent implements Agent, HasTools
{
    use Promptable;

    public function __construct(private readonly Tool $tool) {}

    public function instructions(): Stringable|string
    {
        return 'Call the operation.';
    }

    /** @return array<int, Tool> */
    public function tools(): array
    {
        return [$this->tool];
    }
}

final class HaltRunInnerAgent implements Agent, HasTools
{
    use Promptable;

    public function __construct(private readonly Tool $tool) {}

    public function instructions(): Stringable|string
    {
        return 'Call the protected operation.';
    }

    /** @return array<int, Tool> */
    public function tools(): array
    {
        return [$this->tool];
    }
}

final class HaltRunOuterAgent implements Agent, HasTools
{
    use Promptable;

    public function __construct(private readonly HaltRunInnerAgent $inner) {}

    public function instructions(): Stringable|string
    {
        return 'Delegate to the inner agent.';
    }

    /** @return array<int, Agent> */
    public function tools(): array
    {
        return [$this->inner];
    }
}

function haltRunFailingVerdictTool(): Tool
{
    app()->instance(CapabilityAuthorizer::class, new class implements CapabilityAuthorizer
    {
        public function decide(Capability $capability, ActionEnvelope $envelope, mixed $target): Decision
        {
            return Decision::permit();
        }
    });

    $verdict = app(VerdictManager::class);
    $verdict->capability(Capability::usingPolicy(
        name: 'operations.halt-run',
        ability: 'operate',
        resolveTarget: fn (ActionEnvelope $envelope): HaltRunTarget => new HaltRunTarget(
            (int) $envelope->proposal->arguments['operation_id'],
        ),
    )->executionTarget(acceptTestSnapshot('halt-run-target'))->executeUsing(
        function (AuthorizedAction $action): string {
            throw new RuntimeException('Executor infrastructure is unavailable.');
        },
    ));

    return $verdict->bound(new HaltRunDefinition, 'operations.halt-run', new ActionContext('customer-570'));
}

/** Whether the installed laravel/ai recovers a tool's exception into a failed tool result (#1191). */
function haltRunUpstreamRecoversToolFailures(): bool
{
    return method_exists(TextGenerationLoop::class, 'executedToolResult');
}

/**
 * Records each ToolFailed ahead of Verdict's listener. Verdict's rethrow stops dispatch, so a
 * recorder registered after it would never run; re-registering Verdict's listener last keeps it in
 * play, and the halts asserted below can only come from it.
 *
 * @param  list<class-string>  $failed
 */
function haltRunRecordToolFailures(array &$failed): void
{
    Event::forget(ToolFailed::class);
    Event::listen(ToolFailed::class, function (ToolFailed $event) use (&$failed): void {
        $failed[] = $event->tool::class;
    });
    Event::listen(ToolFailed::class, HaltRunOnVerdictToolFailure::class);
}

it('recovers a failing tool that is not Verdict\'s, exactly as upstream does', function (): void {
    Ai::textProvider('openai')->useTextGateway(new FakeTextGateway([
        new ToolCall(id: 'call_plain', name: 'HaltRunPlainFailingTool', arguments: []),
        'done after the failure',
    ]));

    $run = fn () => (new HaltRunAgent(new HaltRunPlainFailingTool))->prompt('go');

    if (! haltRunUpstreamRecoversToolFailures()) {
        expect($run)->toThrow(RuntimeException::class, 'Plain tool infrastructure is unavailable.');

        return;
    }

    // The control proves this harness can observe recovery: the model was handed the failure and
    // the run reached its next step.
    expect((string) $run()->text)->toBe('done after the failure');
});

it('ends a prompted run with the executor exception when a Verdict tool fails', function (): void {
    $tool = haltRunFailingVerdictTool();
    Ai::textProvider('openai')->useTextGateway(new FakeTextGateway([
        new ToolCall(id: 'call_verdict', name: 'HaltRunDefinition', arguments: ['operation_id' => 570]),
        'the model must never be asked for this step',
    ]));
    $failed = [];
    haltRunRecordToolFailures($failed);

    expect(fn () => (new HaltRunAgent($tool))->prompt('go'))
        ->toThrow(RuntimeException::class, 'Executor infrastructure is unavailable.');

    expect($failed)->toBe([$tool::class])
        ->and(app(InvocationContext::class)->current())->toBeNull();
});

it('ends a streamed run with the executor exception when a Verdict tool fails', function (): void {
    $tool = haltRunFailingVerdictTool();
    Ai::textProvider('openai')->useTextGateway(new FakeTextGateway([
        new ToolCall(id: 'call_verdict', name: 'HaltRunDefinition', arguments: ['operation_id' => 570]),
        'the model must never be asked for this step',
    ]));
    $failed = [];
    haltRunRecordToolFailures($failed);

    $response = (new HaltRunAgent($tool))->stream('go');

    expect(fn (): array => iterator_to_array($response))
        ->toThrow(RuntimeException::class, 'Executor infrastructure is unavailable.');

    expect($failed)->toBe([$tool::class])
        ->and(app(InvocationContext::class)->current())->toBeNull();
});

it('ends the outer run when a Verdict tool fails inside a sub-agent', function (): void {
    $tool = haltRunFailingVerdictTool();
    Ai::textProvider('openai')->useTextGateway(new FakeTextGateway([
        new ToolCall(id: 'call_outer', name: 'HaltRunInnerAgent', arguments: ['task' => 'go']),
        new ToolCall(id: 'call_inner', name: 'HaltRunDefinition', arguments: ['operation_id' => 570]),
        'a step only a recovered run reaches',
        'a second step only a recovered run reaches',
    ]));
    $failed = [];
    haltRunRecordToolFailures($failed);

    $run = fn () => (new HaltRunOuterAgent(new HaltRunInnerAgent($tool)))->prompt('go');

    if (! haltRunUpstreamRecoversToolFailures()) {
        // Known limitation below laravel/ai v1.4.0: AgentTool::handle() itself catches the sub-agent's
        // exception and returns "Agent failed: <message>" to the parent model, with no ToolFailed for
        // the outer call, so no listener can intervene. Pinned so a change here is noticed (#570).
        $run();

        expect($failed)->toBe([$tool::class]);

        return;
    }

    expect($run)->toThrow(RuntimeException::class, 'Executor infrastructure is unavailable.');

    // The inner Verdict tool fails first; the sub-agent's own tool call then fails carrying the same
    // exception, which is where the outer run would otherwise recover it into a model-visible result.
    expect($failed)->toBe([$tool::class, AgentTool::class])
        ->and(app(InvocationContext::class)->current())->toBeNull();
});
