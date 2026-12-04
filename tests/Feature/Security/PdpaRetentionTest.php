<?php

use App\Audit\Audit;
use App\Enums\BatchStatus;
use App\Models\Channel;
use App\Models\DataExport;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\PostTarget;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('deletes inbox conversations nobody wrote in for the retention period, with their messages and notes', function () {
    $channel = Channel::factory()->create();
    $old = InboxThread::factory()->create(['channel_id' => $channel->id, 'last_message_at' => now()->subDays(366)]);
    $recent = InboxThread::factory()->create(['channel_id' => $channel->id, 'last_message_at' => now()->subDays(364)]);
    InboxMessage::factory()->in($old)->create();
    InboxMessage::factory()->in($recent)->create();
    DB::table('inbox_notes')->insert(['id' => (string) Str::uuid(), 'team_id' => $old->team_id, 'thread_id' => $old->id, 'body' => 'note', 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('retention:prune', ['--only' => ['inbox']])->assertSuccessful();

    expect(InboxThread::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(InboxMessage::query()->pluck('thread_id')->all())->toBe([$recent->id])
        ->and(DB::table('inbox_notes')->count())->toBe(0);
});

it('deletes audit entries after the retention period', function () {
    $old = Audit::system('test.old');
    $recent = Audit::system('test.recent');
    DB::table('audit_logs')->where('id', $old->id)->update(['created_at' => now()->subDays(731)]);
    DB::table('audit_logs')->where('id', $recent->id)->update(['created_at' => now()->subDays(729)]);

    $this->artisan('retention:prune', ['--only' => ['audit']])->assertSuccessful();

    expect(DB::table('audit_logs')->pluck('action')->all())->toBe(['test.recent']);
});

it('deletes old publish attempts and keeps the post', function () {
    $target = PostTarget::factory()->create();

    $attempt = fn (int $no, int $daysAgo) => [
        'id' => (string) Str::uuid(), 'team_id' => $target->team_id, 'post_target_id' => $target->id,
        'attempt_no' => $no, 'trigger' => 'schedule', 'started_at' => now()->subDays($daysAgo),
    ];
    DB::table('publish_attempts')->insert([$attempt(1, 181), $attempt(2, 179)]);

    $this->artisan('retention:prune', ['--only' => ['publish-attempts']])->assertSuccessful();

    expect(DB::table('publish_attempts')->pluck('attempt_no')->all())->toBe([2])
        ->and($target->fresh())->not->toBeNull();
});

it('deletes batches that were completed long ago, with their rows, and keeps unfinished ones', function () {
    $team = Team::factory()->create();

    $batch = fn (BatchStatus $status, ?int $completedDaysAgo) => tap((string) Str::uuid(), fn (string $id) => DB::table('batch_imports')->insert([
        'id' => $id, 'team_id' => $team->id, 'timezone' => 'UTC', 'status' => $status->value,
        'completed_at' => $completedDaysAgo === null ? null : now()->subDays($completedDaysAgo),
        'created_at' => now()->subDays(200), 'updated_at' => now()->subDays(200),
    ]));

    $old = $batch(BatchStatus::Completed, 91);
    $recent = $batch(BatchStatus::Completed, 89);
    $draft = $batch(BatchStatus::Ready, null);

    $columns = collect(Schema::getColumns('batch_rows'));
    $row = function (string $batchId) use ($team, $columns) {
        $values = ['id' => (string) Str::uuid(), 'team_id' => $team->id, 'batch_import_id' => $batchId, 'created_at' => now(), 'updated_at' => now()];

        // Whatever else the table insists on, filled with something harmless.
        foreach ($columns as $column) {
            if (! array_key_exists($column['name'], $values) && ! $column['nullable'] && $column['default'] === null) {
                $values[$column['name']] = str_contains($column['type_name'], 'int') ? 0 : '{}';
            }
        }

        return $values;
    };
    DB::table('batch_rows')->insert([$row($old), $row($recent), $row($draft)]);

    $this->artisan('retention:prune', ['--only' => ['batches']])->assertSuccessful();

    expect(DB::table('batch_imports')->pluck('id')->sort()->values()->all())->toBe(collect([$recent, $draft])->sort()->values()->all())
        ->and(DB::table('batch_rows')->where('batch_import_id', $old)->count())->toBe(0)
        ->and(DB::table('batch_rows')->count())->toBe(2);
});

it('deletes read notifications after 90 days and any notification after a year', function () {
    $user = User::factory()->create();

    $notification = fn (string $type, int $createdDaysAgo, ?int $readDaysAgo) => [
        'id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => '{}',
        'read_at' => $readDaysAgo === null ? null : now()->subDays($readDaysAgo),
        'created_at' => now()->subDays($createdDaysAgo), 'updated_at' => now()->subDays($createdDaysAgo),
    ];

    DB::table('notifications')->insert([
        $notification('read-old', 100, 91),
        $notification('read-recent', 100, 10),
        $notification('unread', 200, null),
        $notification('unread-ancient', 366, null),
    ]);

    $this->artisan('retention:prune', ['--only' => ['notifications']])->assertSuccessful();

    expect(DB::table('notifications')->orderBy('type')->pluck('type')->all())->toBe(['read-recent', 'unread']);
});

it('deletes upload links a week after they expired or were used up', function () {
    $team = Team::factory()->create();

    $link = fn (string $name, int $expiresDaysAgo, ?int $completedDaysAgo) => [
        'id' => (string) Str::uuid(), 'team_id' => $team->id, 'created_via' => 'api', 'client_name' => $name,
        'token_hash' => hash('sha256', $name), 'max_files' => 5, 'max_total_bytes' => 1000,
        'expires_at' => now()->subDays($expiresDaysAgo),
        'completed_at' => $completedDaysAgo === null ? null : now()->subDays($completedDaysAgo),
        'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30),
    ];

    DB::table('media_upload_links')->insert([
        $link('expired-old', 8, null),
        $link('expired-recent', 6, null),
        $link('used-old', -1, 8),
        $link('open', -1, null),
    ]);

    $this->artisan('retention:prune', ['--only' => ['upload-links']])->assertSuccessful();

    expect(DB::table('media_upload_links')->orderBy('client_name')->pluck('client_name')->all())->toBe(['expired-recent', 'open']);
});

it('removes the archive of an export when its download period ends, and the request later', function () {
    Storage::fake('local');

    $user = User::factory()->create();

    $export = function (int $createdDaysAgo, ?string $path) use ($user) {
        $export = DataExport::query()->create(['user_id' => $user->id, 'status' => DataExport::READY, 'disk' => 'local']);
        $export->forceFill([
            'path' => $path,
            'status' => $path === null ? DataExport::EXPIRED : DataExport::READY,
            'expires_at' => now()->subDays($createdDaysAgo)->addDays(7),
            'created_at' => now()->subDays($createdDaysAgo),
        ])->save();

        if ($path !== null) {
            Storage::disk('local')->put($path, 'zip');
        }

        return $export;
    };

    $live = $export(1, 'exports/1/live.zip');
    $expired = $export(8, 'exports/1/expired.zip');
    $forgotten = $export(40, null);

    $this->artisan('retention:prune', ['--only' => ['exports']])->assertSuccessful();

    Storage::disk('local')->assertExists('exports/1/live.zip');
    Storage::disk('local')->assertMissing('exports/1/expired.zip');

    expect($live->fresh()->status)->toBe(DataExport::READY)
        ->and($expired->fresh()->status)->toBe(DataExport::EXPIRED)
        ->and($expired->fresh()->path)->toBeNull()
        ->and($forgotten->fresh())->toBeNull();
});

it('keeps everything of a kind whose retention is switched off', function () {
    config(['retention.audit_days' => null]);

    $old = Audit::system('test.old');
    DB::table('audit_logs')->where('id', $old->id)->update(['created_at' => now()->subYears(10)]);

    $this->artisan('retention:prune', ['--only' => ['audit']])->assertSuccessful();

    expect(DB::table('audit_logs')->where('id', $old->id)->exists())->toBeTrue();
});

it('refuses a section it does not know', function () {
    $this->artisan('retention:prune', ['--only' => ['everything']])->assertFailed();
});

it('is scheduled daily, next to the purge of deleted workspaces', function () {
    $commands = collect(Schedule::events())->map(fn ($event) => (string) $event->command);

    expect($commands->contains(fn (string $command) => str_contains($command, 'retention:prune')))->toBeTrue()
        ->and($commands->contains(fn (string $command) => str_contains($command, 'workspaces:purge-deleted')))->toBeTrue();
});
