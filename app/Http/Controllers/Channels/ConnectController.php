<?php

namespace App\Http\Controllers\Channels;

use App\Actions\Channels\AccountSelection;
use App\Actions\Channels\ConnectResult;
use App\Actions\Channels\FinishConnect;
use App\Actions\Channels\StartConnect;
use App\Connectors\Exceptions\ConnectPending;
use App\Connectors\Runtime\ConnectChallenge;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PendingConnect;
use App\Enums\TeamPermission;
use App\Exceptions\EntitlementException;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Connecting channels, for every platform and every method.
 *
 *   POST /{workspace}/channels/connect/{platform}          start (forms, and OAuth from the app)
 *   POST /{workspace}/channels/connect/{platform}/verify   check a one-time code
 *   GET  /connect/{platform}                               start an OAuth redirect by plain link
 *   GET  /connect/{platform}/callback                      where every platform sends people back
 *
 * A sign-in that returns several accounts (Pages, blogs, locations) goes on
 * to AccountSelectionController, where the person chooses.
 *
 * A started connect lives in the session (PendingConnect): its `state` is
 * bound to that session, the workspace and the user, and all three are
 * checked on the way back.
 */
class ConnectController extends Controller
{
    public function __construct(
        private ConnectorRegistry $registry,
        private StartConnect $start,
        private FinishConnect $finish,
    ) {}

    /**
     * Start from the Channels screen. Forms finish here; OAuth answers with
     * the platform's sign-in address; a code flow shows its code.
     */
    public function store(Request $request): Response
    {
        $platform = $this->platform($request);

        $team = $request->user()->currentTeam ?? abort(403);

        // Validated by hand so a rejected form never flashes a typed password into the session.
        $validator = Validator::make($request->all(), $this->registry->get($platform)->auth()->inputRules());

        if ($validator->fails()) {
            return back()->withErrors($validator);
        }

        try {
            [$challenge, $pending, $attempt] = $this->start->handle(
                $team,
                $request->user(),
                $platform,
                $validator->validated(),
                $this->reconnecting($request, $team),
            );

            if ($challenge->kind === ConnectChallenge::REDIRECT) {
                $request->session()->put(PendingConnect::sessionKey($platform), $pending->toArray());

                return Inertia::location((string) $challenge->url);
            }

            if ($challenge->kind === ConnectChallenge::CODE) {
                $request->session()->put(PendingConnect::sessionKey($platform), $pending->toArray());

                return back();
            }

            $result = $this->finish->handle($team, $request->user(), $pending, [], $attempt);
        } catch (ConnectorException $e) {
            return $this->formError($e);
        }

        return $this->connected($team, $result, $pending);
    }

    /**
     * "Check now" of a code flow: has the code been posted yet?
     */
    public function verify(Request $request): RedirectResponse
    {
        $platform = $this->platform($request);

        $team = $request->user()->currentTeam ?? abort(403);
        $pending = $this->pending($request, $platform);

        if ($pending === null || $pending->code === null || $pending->teamId !== $team->id) {
            $request->session()->forget(PendingConnect::sessionKey($platform));

            return back()->withErrors(['code' => 'This code has expired. Start again to get a new one.']);
        }

        try {
            $result = $this->finish->handle($team, $request->user(), $pending);
        } catch (ConnectPending $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        } catch (ConnectorException $e) {
            return $this->formError($e);
        }

        $request->session()->forget(PendingConnect::sessionKey($platform));

        return $this->connected($team, $result, $pending);
    }

    /**
     * Drop a started connect (closing the code dialog).
     */
    public function cancel(Request $request): RedirectResponse
    {
        $platform = $this->platform($request);

        $request->session()->forget(PendingConnect::sessionKey($platform));

        return back();
    }

    /**
     * Start an OAuth redirect by plain link, for the workspace named in
     * `?workspace=` (default: the current one). Platforms that need a form
     * first are sent to the Channels screen with their dialog open.
     */
    public function redirect(Request $request): Response
    {
        $platform = $this->platform($request);

        $user = $request->user();
        $slug = $request->query('workspace');

        $team = is_string($slug) && $slug !== ''
            ? Team::query()->where('slug', $slug)->first()
            : $user->currentTeam;

        abort_if($team === null || ! $user->belongsToTeam($team), 403);

        Gate::authorize('workspace', [TeamPermission::ConnectChannels, $team]);

        if ($this->registry->get($platform)->auth()->inputRules() !== []) {
            return to_route('channels', $this->in($team, ['connect' => $platform]));
        }

        try {
            [$challenge, $pending] = $this->start->handle($team, $user, $platform, [], $this->reconnecting($request, $team));
        } catch (ConnectorException|EntitlementException $e) {
            return $this->backToChannels($team, 'error', $e->getMessage(), $platform);
        }

        if ($challenge->kind !== ConnectChallenge::REDIRECT) {
            return to_route('channels', $this->in($team, ['connect' => $platform]));
        }

        $request->session()->put(PendingConnect::sessionKey($platform), $pending->toArray());

        return redirect()->away((string) $challenge->url);
    }

    /**
     * Every platform sends people back here. Nothing is trusted but the
     * session: the `state` must match what this session started, for this
     * user, and not be too old.
     */
    public function callback(Request $request): RedirectResponse
    {
        $platform = $this->platform($request);

        $user = $request->user();
        $pending = $this->pending($request, $platform);

        // One use: a second visit with the same state finds nothing.
        $request->session()->forget(PendingConnect::sessionKey($platform));

        $state = $request->query('state');

        if ($pending === null || $pending->code !== null || ! is_string($state) || ! hash_equals($pending->state, $state)) {
            return $this->backToChannels($user->currentTeam, 'error', 'That sign-in could not be matched to a request from this browser. Start connecting again.', $platform);
        }

        $team = Team::query()->find($pending->teamId);

        abort_if($team === null || ! $user->belongsToTeam($team), 403);

        try {
            $result = $this->finish->handle($team, $user, $pending, $request->query());
        } catch (ConnectorException|EntitlementException $e) {
            $this->reportIfOurs($e);

            return $this->backToChannels($team, 'error', $e->getMessage(), $platform);
        }

        // Several accounts came back: the person chooses which become channels.
        if ($result->selection !== null) {
            return $this->toSelection($team, $result->selection);
        }

        $channel = $result->channel ?? abort(500);

        return $this->backToChannels(
            $team,
            'success',
            $pending->channelId !== null ? "{$channel->name} is reconnected." : "{$channel->name} is connected.",
        );
    }

    /**
     * The platform in the URL, or a 404. Read by name: route parameters
     * reach controller methods by position, and some of these routes have
     * the workspace in front.
     */
    private function platform(Request $request): string
    {
        $platform = $request->route('platform');

        abort_unless(is_string($platform) && $this->registry->has($platform), 404);

        return $platform;
    }

    /**
     * The session's pending connect for a platform, if it is this user's
     * and still fresh.
     */
    private function pending(Request $request, string $platform): ?PendingConnect
    {
        $pending = PendingConnect::fromArray($request->session()->get(PendingConnect::sessionKey($platform)));

        if ($pending === null || $pending->platform !== $platform || $pending->isExpired() || $pending->userId !== $request->user()->id) {
            return null;
        }

        return $pending;
    }

    /**
     * The channel named in `channel`, when this is a reconnect.
     */
    private function reconnecting(Request $request, Team $team): ?Channel
    {
        $id = $request->input('channel');

        if (! is_string($id) || $id === '') {
            return null;
        }

        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return Channel::query()->where('team_id', $team->id)->connected()->findOrFail($id);
    }

    private function connected(Team $team, ConnectResult $result, PendingConnect $pending): RedirectResponse
    {
        if ($result->selection !== null) {
            return $this->toSelection($team, $result->selection);
        }

        $channel = $result->channel ?? abort(500);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $pending->channelId !== null ? "{$channel->name} is reconnected." : "{$channel->name} is connected.",
        ]);

        return to_route('channels', $this->in($team));
    }

    /**
     * The "Choose accounts to connect" screen of a sign-in that returned several accounts.
     */
    private function toSelection(Team $team, AccountSelection $selection): RedirectResponse
    {
        return to_route('channels.choose', $this->in($team, ['selection' => $selection->id]));
    }

    /**
     * Put a connector's message next to the field it is about, or above the form.
     */
    private function formError(ConnectorException $e): RedirectResponse
    {
        $this->reportIfOurs($e);

        return back()->withErrors([$e->field ?? 'connect' => $e->getMessage()]);
    }

    /**
     * A misconfigured developer app is ours to fix, so it goes to the log.
     */
    private function reportIfOurs(\Throwable $e): void
    {
        if ($e instanceof ConnectorException && $e->kind === ErrorKind::AppCredentials) {
            report($e);
        }
    }

    /**
     * The address of a page in the app for this workspace: it names the
     * workspace only when it is not the person's current one (the sign-in
     * at the platform may have taken a while).
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function in(Team $team, array $parameters = []): array
    {
        return auth()->user()?->current_team_id === $team->id ? $parameters : ['workspace' => $team->slug, ...$parameters];
    }

    private function backToChannels(?Team $team, string $type, string $message, ?string $platform = null): RedirectResponse
    {
        $notice = ['type' => $type, 'message' => $message, 'platform' => $platform];

        return ($team === null ? to_route('plan.current') : to_route('channels', $this->in($team)))
            ->with(ChannelController::NOTICE, $notice);
    }
}
