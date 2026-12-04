<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Flows\Feeds\FeedProblem;
use App\Flows\Feeds\FeedReader;
use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Add an RSS or Atom feed to a workspace. The feed is read once, right
 * here, to make sure it is one; what is in it at that moment is remembered
 * as already seen, so adding a feed never floods a flow with old items.
 */
class CreateSource
{
    public function __construct(private FeedReader $reader, private PollSource $poll) {}

    /**
     * @param  array{url?: mixed, title?: mixed, interval_minutes?: mixed}  $input
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Team $team, array $input): Source
    {
        if (! $actor->hasTeamPermission($team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage feeds in this workspace.');
        }

        $url = is_string($input['url'] ?? null) ? trim($input['url']) : '';
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $intervals = (array) config('flows.sources.intervals');
        $wanted = is_numeric($input['interval_minutes'] ?? null) ? (int) $input['interval_minutes'] : 0;
        $interval = in_array($wanted, $intervals, true) ? $wanted : (int) $intervals[0];

        if ($url === '' || strlen($url) > 2000) {
            throw ValidationException::withMessages(['url' => 'Enter the address of the feed, like https://example.com/feed.xml.']);
        }

        if (Source::query()->where('team_id', $team->id)->where('url_hash', Source::hashUrl($url))->exists()) {
            throw ValidationException::withMessages(['url' => 'This feed is already in this workspace.']);
        }

        if (Source::query()->where('team_id', $team->id)->count() >= (int) config('flows.sources.max_per_team')) {
            throw ValidationException::withMessages(['url' => 'This workspace has reached the most feeds it can follow. Remove one first.']);
        }

        try {
            $result = $this->reader->read($url);
        } catch (FeedProblem $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        return DB::transaction(function () use ($actor, $team, $url, $title, $interval, $result) {
            $source = Source::query()->create([
                'team_id' => $team->id,
                'url' => $url,
                'url_hash' => Source::hashUrl($url),
                'title' => Str::limit($title !== '' ? $title : (string) ($result['feed']['title'] ?? parse_url($url, PHP_URL_HOST)), 200, ''),
                'poll_interval_seconds' => $interval * 60,
                'created_by' => $actor->id,
            ]);

            // The first reading: everything in the feed now is old news.
            $this->poll->record($source, $result);

            Audit::record('source.created', $source, ['url' => $url], $team, $source->title, $actor);

            return $source->refresh();
        });
    }
}
