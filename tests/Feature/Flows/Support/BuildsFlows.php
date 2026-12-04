<?php

namespace Tests\Feature\Flows\Support;

use App\Actions\Flows\CreateSource;
use App\Actions\Flows\EnableFlow;
use App\Actions\Flows\SaveFlow;
use App\Connectors\X\XConnector;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Flows\Contracts\InboxGateway;
use App\Models\Channel;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\QueueSlot;
use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;

/**
 * Shared setup for the Flows tests: a scripted platform that can also
 * comment and delete, a scripted Inbox, feeds as text, and short ways to
 * build and switch on a flow through the real actions.
 */
trait BuildsFlows
{
    use BuildsPosts;

    /** @var array<string, PromiseInterface|ResponseSequence> */
    public array $feedAnswers = [];

    public CommentingConnector $platform;

    public FakeInbox $inbox;

    /**
     * Register the scripted platform as "x", able to comment and delete.
     */
    public function commentingPlatform(): CommentingConnector
    {
        $this->enableConnector('x', ['client_id' => 'x-id', 'client_secret' => 'x-secret-0123456789']);

        $this->platform = new CommentingConnector('x');
        $this->fake = $this->platform;
        app()->instance(XConnector::class, $this->platform);
        app()->forgetScopedInstances();

        return $this->platform;
    }

    /**
     * Put a scripted Inbox in place of the missing one, and give the
     * workspace of the test the Inbox on top of its plan.
     */
    public function fakeInbox(?Team $team = null): FakeInbox
    {
        $this->inbox = new FakeInbox;
        app()->instance(InboxGateway::class, $this->inbox);

        $team ??= $this->team ?? null;

        if ($team instanceof Team) {
            $this->allowInbox($team);
        }

        return $this->inbox;
    }

    /**
     * Whether the workspace has the Inbox, whatever its plan says.
     */
    public function allowInbox(Team $team, bool $allowed = true): void
    {
        $team->forceFill(['limit_overrides' => [...($team->limit_overrides ?? []), Feature::Inbox->value => ['value' => $allowed]]])->save();
        app(Entitlements::class)->flush();
        app()->forgetScopedInstances();

        // The signed-in member may hold the workspace as it was before.
        if (($this->user ?? null) instanceof User) {
            $this->user->unsetRelation('currentTeam');
        }
    }

    /**
     * Save a flow through the real action and, unless told otherwise, switch it on.
     *
     * @param  array<string, mixed>  $trigger  `{type, config}`
     * @param  list<array<string, mixed>>  $actions
     * @param  list<array<string, mixed>>  $conditions
     */
    public function flow(User $user, Team $team, array $trigger, array $actions, array $conditions = [], bool $enable = true, string $name = 'Test flow'): Flow
    {
        $flow = app(SaveFlow::class)->handle($user, $team, [
            'name' => $name,
            'trigger' => $trigger,
            'conditions' => $conditions,
            'actions' => $actions,
        ]);

        return $enable ? app(EnableFlow::class)->handle($user, $flow->setRelation('team', $team)) : $flow;
    }

    /**
     * Follow a feed that holds the given items right now.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function source(User $user, Team $team, array $items = [], string $url = Feed::URL): Source
    {
        $this->serveFeed($items, $url);

        return app(CreateSource::class)->handle($user, $team, ['url' => $url]);
    }

    /**
     * Make the feed answer with these items from now on.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function serveFeed(array $items, string $url = Feed::URL): void
    {
        $this->serveRaw(Http::response(Feed::rss($items), 200, ['Content-Type' => 'application/rss+xml']), $url);
    }

    /**
     * Make the feed's address answer with this from now on: a response, or
     * a sequence of them. `Http::fake` keeps the first stub it was given
     * for an address, so the answers live here and one stub reads them.
     */
    public function serveRaw(PromiseInterface|ResponseSequence $answer, string $url = Feed::URL): void
    {
        if ($this->feedAnswers === []) {
            Http::fake(function (Request $request) {
                $answer = $this->feedAnswers[$request->url()] ?? null;

                return $answer instanceof ResponseSequence ? $answer($request) : $answer;
            });
        }

        $this->feedAnswers[$url] = $answer;
    }

    /**
     * Give a channel one queue slot a day, so "add to queue" has somewhere to go.
     */
    public function dailySlots(Channel $channel, string $time = '09:00'): void
    {
        foreach (range(1, 7) as $weekday) {
            QueueSlot::query()->create(['team_id' => $channel->team_id, 'channel_id' => $channel->id, 'weekday' => $weekday, 'local_time' => $time]);
        }
    }

    /**
     * The runs of a flow, oldest first.
     *
     * @return list<FlowRun>
     */
    public function runs(Flow $flow): array
    {
        return FlowRun::query()->where('flow_id', $flow->id)->orderBy('created_at')->orderBy('id')->get()->all();
    }

    public function onlyRun(Flow $flow): FlowRun
    {
        $runs = $this->runs($flow);

        expect($runs)->toHaveCount(1);

        return $runs[0];
    }
}
