<?php

namespace Tests\Feature\Posts\Support;

use App\Actions\Engine\ClaimDueTargets;
use App\Actions\Engine\PublishTarget;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\X\XConnector;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use App\Models\User;
use App\Posts\MediaLibrary;
use Carbon\CarbonImmutable;
use Tests\Feature\Channels\ConnectsChannels;

/**
 * Shared setup for the posts and publishing engine tests: a scripted
 * platform (FakeConnector, standing in for X), a media library the test
 * fills itself, and short ways to write, schedule and run posts.
 */
trait BuildsPosts
{
    use ConnectsChannels;

    public FakeConnector $fake;

    public FakeMediaLibrary $media;

    /**
     * Register the scripted platform as "x" and switch it on.
     */
    public function fakePlatform(): FakeConnector
    {
        $this->enableConnector('x', ['client_id' => 'x-id', 'client_secret' => 'x-secret-0123456789']);

        $this->fake = new FakeConnector('x');
        app()->instance(XConnector::class, $this->fake);
        app()->forgetScopedInstances();

        return $this->fake;
    }

    public function fakeMedia(): FakeMediaLibrary
    {
        $this->media = new FakeMediaLibrary;
        app()->instance(MediaLibrary::class, $this->media);

        return $this->media;
    }

    /**
     * A connected channel on the scripted platform, with a token that works.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function fakeChannel(Team $team, array $attributes = [], ?TokenSet $tokens = null): Channel
    {
        return $this->channelWithTokens($team, 'x', $tokens ?? new TokenSet(
            accessToken: 'x-access',
            refreshToken: 'x-refresh',
            expiresAt: CarbonImmutable::now()->addYear(),
            refreshable: true,
        ), ['external_id' => fake()->unique()->numerify('##########'), ...$attributes]);
    }

    /**
     * Another member of a workspace.
     */
    public function member(Team $team, TeamRole $role): User
    {
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => $role->value]);
        $user->switchTeam($team);

        return $user->fresh();
    }

    /**
     * Save a draft through the real action.
     *
     * @param  list<Channel>  $channels
     * @param  array<string, mixed>  $extra
     */
    public function draft(User $author, Team $team, array $channels, string $text = 'Hello world', array $extra = []): Post
    {
        return app(SavePost::class)->handle($author, $team, [
            'text' => $text,
            'targets' => array_map(fn (Channel $channel) => ['channel_id' => $channel->id], $channels),
            ...$extra,
        ]);
    }

    /**
     * A post scheduled through the real action. Null = due now ("Publish
     * now"), but without running the engine: the tests do that themselves.
     *
     * @param  list<Channel>  $channels
     * @param  array<string, mixed>  $extra
     */
    public function scheduled(User $author, Team $team, array $channels, ?string $at = '+1 hour', string $text = 'Hello world', array $extra = []): Post
    {
        $post = $this->draft($author, $team, $channels, $text, $extra);

        return app(SchedulePost::class)->handle($author, $post, CarbonImmutable::now()->modify($at ?? '+1 hour')->toIso8601String());
    }

    /**
     * Make everything scheduled due, as if its time had come.
     */
    public function makeDue(Post $post): void
    {
        PostTarget::query()->where('post_id', $post->id)->whereNotNull('due_at')->update(['scheduled_at' => now()->subSecond(), 'due_at' => now()->subSecond()]);
    }

    /**
     * One tick of the engine: claim what is due and run each job in this process.
     *
     * @return int How many targets were claimed.
     */
    public function tick(): int
    {
        $claimed = app(ClaimDueTargets::class)->handle();

        foreach ($claimed as $claim) {
            app(PublishTarget::class)->handle($claim['id'], $claim['lease_token']);
        }

        return count($claimed);
    }

    public function target(Post $post, ?Channel $channel = null): PostTarget
    {
        return PostTarget::query()
            ->where('post_id', $post->id)
            ->when($channel !== null, fn ($query) => $query->where('channel_id', $channel->id))
            ->firstOrFail();
    }

    public function postsUsed(Team $team, ?CarbonImmutable $month = null): int
    {
        app()->forgetScopedInstances();

        return app(Entitlements::class)->for($team)->used(Limit::PostsMonthly, $month);
    }

    public function registry(): ConnectorRegistry
    {
        return app(ConnectorRegistry::class);
    }
}
