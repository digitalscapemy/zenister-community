<?php

namespace App\Http\Controllers\Posts;

use App\Batch\BatchAccess;
use App\Batch\BatchCsv;
use App\Http\Controllers\Controller;
use App\Models\BatchImport;
use App\Models\Team;
use App\Posts\ScheduleTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Batch screen, reached from Plan. It only opens the screen: the grid
 * reads and writes through the JSON of BatchController.
 */
class BatchPageController extends Controller
{
    /**
     * A new batch. Nothing is created until rows are imported or typed.
     */
    public function create(Request $request): Response
    {
        $team = $this->team($request);
        $access = BatchAccess::for($request->user(), $team);
        $access->authorize($access->canCreate());

        return $this->page($team, null);
    }

    /**
     * A batch that exists: to carry on, or to see how its run went.
     */
    public function edit(Request $request): Response
    {
        $team = $this->team($request);

        $id = $request->route('batch');
        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        $batch = BatchImport::query()->where('team_id', $team->id)->findOrFail($id);

        $access = BatchAccess::for($request->user(), $team);
        $access->authorize($access->canOpen($batch));

        return $this->page($team, $batch->id);
    }

    private function page(Team $team, ?string $batchId): Response
    {
        $columns = [];

        foreach (BatchCsv::COLUMNS as $name => $help) {
            $columns[] = ['name' => $name, 'help' => $help];
        }

        return Inertia::render('posts/batch', [
            'batchId' => $batchId,
            'timezone' => ScheduleTime::zone($team),
            'columns' => $columns,
        ]);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }
}
