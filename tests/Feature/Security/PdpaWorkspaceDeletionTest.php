<?php

use App\Actions\Teams\DeleteTeam;
use App\Api\ApiScope;
use App\Connectors\Runtime\TokenSet;
use App\Jobs\PurgeWorkspace;
use App\Models\ApiKey;
use App\Models\Channel;
use App\Models\ChannelCredential;
use App\Models\ConnectorApp;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\Post;
use App\Models\Team;
use App\Models\WebhookEndpoint;
use App\Support\SafeHttp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

beforeEach(function () {
    Storage::fake('media');
    [$this->user, $this->team] = $this->workspace();
    $this->fakeDns();
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function pdpaMastodonChannel($test, Team $team): Channel
{
    $test->enableConnector('mastodon', ['app_name' => 'Zenister Test']);

    $app = ConnectorApp::query()->create([
        'platform' => 'mastodon',
        'label' => 'mastodon.example.org',
        'instance_host' => 'mastodon.example.org',
        'credentials' => ['client_id' => 'masto-client-id', 'client_secret' => 'masto-client-secret-0123'],
    ]);

    return $test->channelWithTokens($team, 'mastodon', new TokenSet('masto-access-token'), [
        'connector_app_id' => $app->id,
        'external_id' => '109@mastodon.example.org',
        'handle' => '@ada@mastodon.example.org',
        'metadata' => ['instance' => 'mastodon.example.org', 'max_characters' => 1000],
    ]);
}

function pdpaApiKey(Team $team, int $userId): ApiKey
{
    return ApiKey::query()->create([
        'team_id' => $team->id,
        'created_by' => $userId,
        'name' => 'CI',
        'livemode' => true,
        'token_prefix' => 'zen_live_abcd',
        'token_last_four' => 'wxyz',
        'token_hash' => ApiKey::hash('zen_live_'.Str::random(40)),
        'scopes' => [ApiScope::PostsRead->value],
    ]);
}

it('puts a deleted workspace out of reach at once and leaves the removal to a job', function () {
    Queue::fake();

    $key = pdpaApiKey($this->team, $this->user->id);
    $channel = Channel::factory()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->user)
        ->delete(route('teams.destroy', $this->team), ['name' => $this->team->name])
        ->assertRedirect();

    $this->assertSoftDeleted('teams', ['id' => $this->team->id]);

    expect($key->fresh()->revoked_at)->not->toBeNull()
        // The publishing engine and the syncs skip a disconnected channel.
        ->and($channel->fresh()->disconnected_at)->not->toBeNull()
        ->and(DB::table('team_members')->where('team_id', $this->team->id)->count())->toBe(0);

    Queue::assertPushed(PurgeWorkspace::class, fn (PurgeWorkspace $job) => $job->teamId === $this->team->id);

    expect($this->actingAs($this->user)->get("/app/plan?workspace={$this->team->slug}")->status())->toBeIn([403, 404]);
});

it('removes everything a deleted workspace held, revokes platform tokens and deletes the files', function () {
    Http::fake(['https://mastodon.example.org/oauth/revoke' => Http::response([])]);

    $channel = pdpaMastodonChannel($this, $this->team);
    $post = Post::factory()->create(['team_id' => $this->team->id, 'author_id' => $this->user->id]);
    $thread = InboxThread::factory()->create(['channel_id' => $channel->id]);
    InboxMessage::factory()->create(['thread_id' => $thread->id, 'channel_id' => $channel->id, 'team_id' => $this->team->id]);
    $endpoint = WebhookEndpoint::factory()->create(['team_id' => $this->team->id]);
    $key = pdpaApiKey($this->team, $this->user->id);

    $media = Media::factory()->create(['team_id' => $this->team->id]);
    Storage::disk('media')->put($media->storage_key, 'bytes');

    // Another workspace's data must not be touched.
    $otherTeam = Team::factory()->create();
    $otherPost = Post::factory()->create(['team_id' => $otherTeam->id]);
    $otherMedia = Media::factory()->create(['team_id' => $otherTeam->id]);
    Storage::disk('media')->put($otherMedia->storage_key, 'bytes');

    app(DeleteTeam::class)->handle($this->team, $this->user);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://mastodon.example.org/oauth/revoke');

    expect(Team::withTrashed()->find($this->team->id))->toBeNull()
        ->and(Channel::query()->whereKey($channel->id)->exists())->toBeFalse()
        ->and(ChannelCredential::query()->where('channel_id', $channel->id)->exists())->toBeFalse()
        ->and(Post::withTrashed()->whereKey($post->id)->exists())->toBeFalse()
        ->and(InboxThread::query()->whereKey($thread->id)->exists())->toBeFalse()
        ->and(InboxMessage::query()->where('team_id', $this->team->id)->exists())->toBeFalse()
        ->and(WebhookEndpoint::query()->whereKey($endpoint->id)->exists())->toBeFalse()
        ->and(ApiKey::query()->whereKey($key->id)->exists())->toBeFalse()
        ->and(Media::query()->whereKey($media->id)->exists())->toBeFalse()
        ->and(DB::table('usage_counters')->where('team_id', $this->team->id)->exists())->toBeFalse()
        ->and(DB::table('subscriptions')->where('team_id', $this->team->id)->exists())->toBeFalse();

    Storage::disk('media')->assertMissing($media->storage_key);
    Storage::disk('media')->assertExists($otherMedia->storage_key);

    expect(Post::query()->whereKey($otherPost->id)->exists())->toBeTrue()
        ->and(auditEntry('workspace.purged')?->changes)->toBe(['channels_revoked' => 1]);
});

it('still deletes the workspace when the platform refuses to revoke', function () {
    Http::fake(['*' => Http::response(['error' => 'down'], 500)]);

    $channel = pdpaMastodonChannel($this, $this->team);

    app(DeleteTeam::class)->handle($this->team, $this->user);

    expect(Team::withTrashed()->find($this->team->id))->toBeNull()
        ->and(ChannelCredential::query()->where('channel_id', $channel->id)->exists())->toBeFalse();
});

it('keeps invoices of a deleted workspace, detached from it', function () {
    $invoice = Invoice::query()->create(['team_id' => $this->team->id, 'currency' => 'MYR', 'lines' => [], 'gateway' => 'manual']);

    app(DeleteTeam::class)->handle($this->team, $this->user);

    expect($invoice->fresh())->not->toBeNull()
        ->and($invoice->fresh()->team_id)->toBeNull();
});

it('never purges a workspace that was not deleted', function () {
    $post = Post::factory()->create(['team_id' => $this->team->id]);

    PurgeWorkspace::dispatchSync($this->team->id);

    expect($this->team->fresh())->not->toBeNull()
        ->and($post->fresh())->not->toBeNull();
});

it('queues the purge again for deleted workspaces whose job was lost', function () {
    Queue::fake();

    $this->team->delete();
    DB::table('teams')->where('id', $this->team->id)->update(['deleted_at' => now()->subHours(2)]);

    $recent = Team::factory()->create();
    $recent->delete();

    $this->artisan('workspaces:purge-deleted')->assertSuccessful();

    Queue::assertPushed(PurgeWorkspace::class, 1);
    Queue::assertPushed(PurgeWorkspace::class, fn (PurgeWorkspace $job) => $job->teamId === $this->team->id);
});
