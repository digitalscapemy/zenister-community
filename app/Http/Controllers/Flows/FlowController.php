<?php

namespace App\Http\Controllers\Flows;

use App\Actions\Flows\DeleteFlow;
use App\Actions\Flows\DisableFlow;
use App\Actions\Flows\DuplicateFlow;
use App\Actions\Flows\EnableFlow;
use App\Actions\Flows\RetryRun;
use App\Actions\Flows\SaveFlow;
use App\Actions\Flows\TestFlow;
use App\Billing\UpgradeUrl;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Exceptions\EntitlementException;
use App\Flows\FlowActor;
use App\Flows\FlowCatalog;
use App\Flows\FlowPresenter;
use App\Flows\RunStatus;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Source;
use App\Models\Team;
use App\Posts\ScheduleTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Flows screen: the list, the builder, the run history of a flow, and
 * the feeds. Everything it changes goes through App\Actions\Flows.
 */
class FlowController extends Controller
{
    /** Runs shown in the history of one flow. */
    public const RUNS = 30;

    /** Latest items shown under each feed. */
    public const PREVIEW_ITEMS = 5;

    public function index(Request $request, Entitlements $entitlements, FlowCatalog $catalog): Response
    {
        Gate::authorize('workspace', TeamPermission::ViewFlows);

        $team = $this->team($request);
        $manage = $request->user()->hasTeamPermission($team, TeamPermission::ManageFlows);
        $plan = $entitlements->for($team);

        $flows = Flow::query()->where('team_id', $team->id)->orderBy('name')->orderBy('id')->get();

        $members = FlowActor::eligible($team);

        $recent = FlowRun::query()
            ->where('team_id', $team->id)
            ->where('is_test', false)
            ->where('created_at', '>=', now()->subDays(7))
            ->where('status', '!=', RunStatus::Skipped->value)
            ->selectRaw('flow_id, count(*) as runs')
            ->groupBy('flow_id')
            ->pluck('runs', 'flow_id');

        $sources = Source::query()
            ->where('team_id', $team->id)
            ->with(['items' => fn ($items) => $items->orderByRaw('coalesce(published_at, created_at) desc')->limit(self::PREVIEW_ITEMS)])
            ->orderBy('title')
            ->orderBy('id')
            ->get();

        return Inertia::render('flows', [
            'flows' => $flows->map(fn (Flow $flow) => FlowPresenter::flow($flow, (int) ($recent[$flow->id] ?? 0), $manage, FlowActor::present($flow, $members)))->all(),
            // Who a flow can act as: the members who may manage flows.
            'members' => $manage ? array_map(fn (array $member) => ['id' => $member['id'], 'name' => $member['name']], $members) : [],
            'sources' => $sources->map(fn (Source $source) => FlowPresenter::source(
                $source,
                array_values($flows->filter(fn (Flow $flow) => ($flow->trigger_config['source_id'] ?? null) === $source->id)->map(fn (Flow $flow) => $flow->name)->all()),
            ))->all(),
            'channels' => Channel::query()
                ->where('team_id', $team->id)
                ->connected()
                ->orderBy('position')
                ->orderBy('created_at')
                ->get()
                ->map(fn (Channel $channel) => [
                    'id' => $channel->id,
                    'name' => $channel->name,
                    'handle' => $channel->handle,
                    'platform' => $channel->platform,
                    'avatar_url' => $channel->avatar_url,
                ])
                ->all(),
            'catalog' => $catalog->toArray($team),
            // Where the plan is changed: behind every "not in your plan" on this page.
            'upgrade_url' => UpgradeUrl::for($team),
            'limit' => [
                'used' => $plan->used(Limit::ActiveFlows),
                'allowed' => $plan->limit(Limit::ActiveFlows),
            ],
            'intervals' => array_values((array) config('flows.sources.intervals')),
            'timezone' => ScheduleTime::zone($team),
            'can' => ['manage' => $manage],
        ]);
    }

    public function store(Request $request, SaveFlow $save, EnableFlow $enable): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $flow = $save->handle($request->user(), $this->team($request), $this->input($request));

        return $this->saved($request, $flow, $enable, 'Flow saved.');
    }

    public function update(Request $request, SaveFlow $save, EnableFlow $enable): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $flow = $save->handle($request->user(), $this->team($request), $this->input($request), $this->flow($request));

        return $this->saved($request, $flow, $enable, 'Changes saved.');
    }

    public function destroy(Request $request, DeleteFlow $delete): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $delete->handle($request->user(), $this->flow($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Flow deleted.']);

        return $this->back($request);
    }

    public function enable(Request $request, EnableFlow $enable): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        try {
            $enable->handle($request->user(), $this->flow($request));
        } catch (ValidationException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => (string) collect($e->errors())->flatten()->first()]);

            throw $e;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Flow switched on.']);

        return $this->back($request);
    }

    public function disable(Request $request, DisableFlow $disable): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $disable->handle($request->user(), $this->flow($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Flow switched off. Runs that already started still finish.']);

        return $this->back($request);
    }

    public function duplicate(Request $request, DuplicateFlow $duplicate): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $duplicate->handle($request->user(), $this->flow($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Copy made. It is switched off until you turn it on.']);

        return $this->back($request);
    }

    /**
     * The run history of one flow, newest first (JSON).
     */
    public function runs(Request $request): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewFlows);

        $flow = $this->flow($request);

        $runs = FlowRun::query()
            ->where('team_id', $flow->team_id)
            ->where('flow_id', $flow->id)
            ->latest()
            ->latest('id')
            ->limit(self::RUNS)
            ->get();

        return response()->json([
            'data' => $runs->map(fn (FlowRun $run) => FlowPresenter::run($run))->all(),
            'shown' => $runs->count(),
            'total' => $flow->run_count,
        ]);
    }

    /**
     * "Test run" (JSON): run the flow once with what set it off last, or a
     * sample. Nothing is sent to a platform unless `real` comes with
     * `confirm`, which the page only sends after the member said yes.
     */
    public function test(Request $request, TestFlow $test): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $input = $request->validate([
            'real' => ['sometimes', 'boolean'],
            'confirm' => ['required_if_accepted:real', 'accepted_if:real,true,1'],
        ], [
            'confirm.required_if_accepted' => 'Confirm that this run may really post, reply and send.',
            'confirm.accepted_if' => 'Confirm that this run may really post, reply and send.',
        ]);

        $run = $test->handle($request->user(), $this->flow($request), (bool) ($input['real'] ?? false));

        return response()->json(['run' => FlowPresenter::run($run->refresh())], 201);
    }

    /**
     * "Retry" on a failed run (JSON): the failed action and the ones after it run again.
     */
    public function retry(Request $request, RetryRun $retry): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $flow = $this->flow($request);
        $id = $request->route('run');

        abort_unless(is_string($id) && Str::isUuid($id), 404);

        $run = FlowRun::query()
            ->where('team_id', $flow->team_id)
            ->where('flow_id', $flow->id)
            ->findOrFail($id)
            ->setRelation('flow', $flow);

        $run = $retry->handle($request->user(), $run);

        return response()->json(['run' => FlowPresenter::run($run->refresh())]);
    }

    /**
     * After a save: switch the flow on or off when the builder asked for
     * it. A flow that cannot be switched on is still saved, and says why.
     */
    private function saved(Request $request, Flow $flow, EnableFlow $enable, string $message): RedirectResponse
    {
        $toast = ['type' => 'success', 'message' => $message];

        if ($request->boolean('enabled') && ! $flow->isActive()) {
            try {
                $enable->handle($request->user(), $flow);
                $toast['message'] = 'Flow saved and switched on.';
            } catch (ValidationException|EntitlementException $e) {
                $reason = $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage();
                $toast = ['type' => 'warning', 'message' => "Saved, but not switched on. {$reason}"];
            }
        } elseif ($request->has('enabled') && ! $request->boolean('enabled') && $flow->isActive()) {
            // The builder's switch was turned off: an absent `enabled` leaves the flow as it is.
            app(DisableFlow::class)->handle($request->user(), $flow);
            $toast['message'] = 'Flow saved and switched off.';
        }

        Inertia::flash('toast', $toast);

        return $this->back($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        return $request->only(['name', 'trigger', 'conditions', 'actions', 'recipe_key', 'acts_as']);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The flow in the URL, looked up inside the current workspace. Never
     * by route model binding, so no lookup can skip the workspace.
     */
    private function flow(Request $request): Flow
    {
        $id = $request->route('flow');

        abort_unless(is_string($id) && Str::isUuid($id), 404);

        $team = $this->team($request);

        return Flow::query()->where('team_id', $team->id)->findOrFail($id)->setRelation('team', $team);
    }

    private function back(Request $request): RedirectResponse
    {
        return to_route('flows');
    }
}
