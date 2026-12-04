<?php

namespace App\Http\Controllers\Flows;

use App\Actions\Flows\CreateSource;
use App\Actions\Flows\DeleteSource;
use App\Actions\Flows\PollSource;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * The feeds of a workspace, on the Flows screen: add, check now, remove.
 */
class SourceController extends Controller
{
    public function store(Request $request, CreateSource $create): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $source = $create->handle($request->user(), $this->team($request), $request->only(['url', 'title', 'interval_minutes']));

        Inertia::flash('toast', ['type' => 'success', 'message' => "Following {$source->title}. Items published from now on can set a flow off."]);

        return $this->back($request);
    }

    /**
     * "Check now": read the feed in this request, so the answer is known
     * when the page comes back. New items set flows off as usual.
     */
    public function check(Request $request, PollSource $poll): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $result = $poll->handle($this->source($request));

        Inertia::flash('toast', match (true) {
            ! $result['ok'] => ['type' => 'error', 'message' => (string) $result['error']],
            $result['new'] === 0 => ['type' => 'success', 'message' => 'Checked. Nothing new since the last check.'],
            default => ['type' => 'success', 'message' => "Checked. {$result['new']} new ".Str::plural('item', $result['new']).'.'],
        });

        return $this->back($request);
    }

    public function destroy(Request $request, DeleteSource $delete): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ManageFlows);

        $delete->handle($request->user(), $this->source($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Feed removed.']);

        return $this->back($request);
    }

    private function team(Request $request): Team
    {
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The feed in the URL, looked up inside the current workspace.
     */
    private function source(Request $request): Source
    {
        $id = $request->route('source');

        abort_unless(is_string($id) && Str::isUuid($id), 404);

        $team = $this->team($request);

        return Source::query()->where('team_id', $team->id)->findOrFail($id)->setRelation('team', $team);
    }

    private function back(Request $request): RedirectResponse
    {
        return to_route('flows');
    }
}
