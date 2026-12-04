<?php

use App\Actions\Account\RequestDataExport;
use App\Connectors\Runtime\TokenSet;
use App\Enums\TeamRole;
use App\Jobs\BuildDataExport;
use App\Mail\DataExportReadyMail;
use App\Models\DataExport;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\Post;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Privacy\DataExportBuilder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
});

/**
 * The files of an export archive: name => decoded JSON (or text).
 *
 * @return array<string, mixed>
 */
function pdpaArchive(DataExport $export): array
{
    $path = tempnam(sys_get_temp_dir(), 'pdpa-test-');
    file_put_contents($path, Storage::disk($export->disk)->get($export->path));

    $zip = new ZipArchive;
    $zip->open($path);
    $files = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $content = $zip->getFromIndex($i);
        $files[$name] = str_ends_with($name, '.json') ? json_decode($content, true, flags: JSON_THROW_ON_ERROR) : $content;
    }

    $zip->close();
    unlink($path);

    return $files;
}

it('queues an export once and refuses a second one inside the interval', function () {
    Queue::fake();

    $user = User::factory()->create();

    $this->actingAs($user)->post(route('data-export.store'))->assertRedirect(route('profile.edit'));
    $this->actingAs($user)->post(route('data-export.store'))->assertRedirect(route('profile.edit'));

    expect(DataExport::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(auditEntry('account.data_export.requested'))->not->toBeNull();

    Queue::assertPushed(BuildDataExport::class, 1);

    $this->travel(25)->hours();

    $this->actingAs($user)->post(route('data-export.store'));

    expect(DataExport::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('builds an archive of the account and the workspaces the person owns, without secrets or other people\'s messages', function () {
    [$user, $team] = $this->workspace();
    $this->enableConnector('bluesky');

    $channel = $this->channelWithTokens($team, 'bluesky', new TokenSet('channel-access-token-secret', 'channel-refresh-token-secret'));
    Post::factory()->create(['team_id' => $team->id, 'author_id' => $user->id, 'body' => 'Our opening hours']);
    WebhookEndpoint::factory()->create(['team_id' => $team->id]);

    $thread = InboxThread::factory()->create(['channel_id' => $channel->id]);
    InboxMessage::factory()->in($thread)->create(['body' => 'A stranger wrote this']);
    InboxMessage::factory()->in($thread)->outbound()->create(['body' => 'Our reply', 'sent_by' => $user->id, 'sent_via' => 'web']);

    // A workspace the person only belongs to is not theirs to export.
    $foreign = Team::factory()->create(['name' => 'Someone Elses']);
    $foreign->members()->attach($user, ['role' => TeamRole::Editor->value]);
    Post::factory()->create(['team_id' => $foreign->id, 'body' => 'Not yours']);

    $this->actingAs($user)->post(route('data-export.store'));

    $export = DataExport::query()->where('user_id', $user->id)->sole();

    expect($export->status)->toBe(DataExport::READY)
        ->and($export->expires_at->isFuture())->toBeTrue();

    Mail::assertSent(DataExportReadyMail::class, fn (DataExportReadyMail $mail) => $mail->hasTo($user->email));

    $files = pdpaArchive($export);
    $dir = 'workspaces/'.$team->slug.'/';

    expect($files['account/profile.json'][0]['email'])->toBe($user->email)
        ->and(array_keys($files['account/profile.json'][0]))->not->toContain('password')
        ->and(array_column($files[$dir.'posts.json'], 'body'))->toBe(['Our opening hours'])
        ->and(array_column($files[$dir.'channels.json'], 'id'))->toBe([$channel->id])
        ->and(array_column($files[$dir.'inbox_replies.json'], 'body'))->toBe(['Our reply'])
        ->and(array_keys($files[$dir.'webhooks.json'][0]))->not->toContain('secret')
        ->and(array_filter(array_keys($files), fn (string $name) => str_contains($name, $foreign->slug)))->toBeEmpty();

    $everything = Storage::disk('local')->get($export->path).json_encode($files);

    expect($everything)->not->toContain('channel-access-token-secret')
        ->and($everything)->not->toContain('channel-refresh-token-secret')
        ->and($everything)->not->toContain('A stranger wrote this')
        ->and($everything)->not->toContain('Not yours')
        ->and($everything)->not->toContain($user->getAuthPassword())
        ->and($everything)->not->toContain(WebhookEndpoint::query()->sole()->secret);
});

it('lets only the person who asked download the archive, through a signed address', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($user)->post(route('data-export.store'));

    $export = DataExport::query()->where('user_id', $user->id)->sole();
    $signed = URL::temporarySignedRoute('data-export.download', now()->addMinutes(5), ['export' => $export->id]);

    $this->actingAs($user)->get($signed)->assertOk()->assertHeader('content-type', 'application/zip');

    expect($export->fresh()->downloaded_at)->not->toBeNull();

    // Without the signature, as someone else, and signed out.
    $this->actingAs($user)->get(route('data-export.download', ['export' => $export->id]))->assertForbidden();
    $this->actingAs($other)->get($signed)->assertNotFound();

    auth()->logout();
    $this->get($signed)->assertRedirect(route('login'));
});

it('no longer serves an archive after it expired', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('data-export.store'));

    $export = DataExport::query()->where('user_id', $user->id)->sole();
    $signed = URL::temporarySignedRoute('data-export.download', now()->addDays(30), ['export' => $export->id]);

    $this->travel(8)->days();

    $this->actingAs($user)->get($signed)->assertStatus(410);
});

it('shows the state of the export on the profile page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('dataExport.status', null)->where('dataExport.can_request', true));

    $this->actingAs($user)->post(route('data-export.store'));

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('dataExport.status', 'ready')
            ->where('dataExport.can_request', false)
            ->where('dataExport.download_url', fn (?string $url) => is_string($url) && str_contains($url, 'signature=')));
});

it('marks the export failed without keeping the error text when building fails', function () {
    Queue::fake();

    $user = User::factory()->create();
    $this->actingAs($user)->post(route('data-export.store'));
    $export = DataExport::query()->where('user_id', $user->id)->sole();

    $this->mock(DataExportBuilder::class)
        ->shouldReceive('build')->andThrow(new RuntimeException('secret detail about '.$user->email));

    expect(fn () => (new BuildDataExport($export->id))->handle(app(DataExportBuilder::class)))->toThrow(RuntimeException::class);

    expect($export->fresh()->status)->toBe(DataExport::FAILED)
        ->and($export->fresh()->error)->toBe('RuntimeException');

    // A failed export does not use up the daily request.
    expect(app(RequestDataExport::class)->nextAllowedAt($user))->toBeNull();
});
