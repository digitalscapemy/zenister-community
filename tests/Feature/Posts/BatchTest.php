<?php

use App\Actions\Batch\ProcessBatchRows;
use App\Actions\Posts\SchedulePost;
use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Enums\PostStatus;
use App\Enums\TeamRole;
use App\Jobs\Batch\ScheduleBatchRowsJob;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostTarget;
use App\Posts\EloquentMediaLibrary;
use App\Posts\MediaLibrary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Media\UploadsMedia;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class, UploadsMedia::class);

beforeEach(function () {
    // A Wednesday in the middle of a month, 02:00 UTC (10:00 in Kuala Lumpur).
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->planFor($this->team, ['posts.monthly' => 5000, 'connectors.allowed' => '*', 'channels.max' => 10, 'media.storage_gb' => 1]);

    $this->ada = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
    $this->shop = $this->fakeChannel($this->team, ['name' => 'Corner Shop', 'handle' => '@shop']);
    $this->base = '/app/batches';

    $this->actingAs($this->user);

    // Start a batch from CSV text and hand back its ID.
    $this->import = function (string $csv, array $extra = []): string {
        return $this->postJson($this->base, ['csv' => $csv, ...$extra])->assertCreated()->json('batch.id');
    };

    $this->rows = fn (string $batch): array => $this->getJson("{$this->base}/{$batch}/rows")->assertOk()->json('data');
});

/*
| Import
*/
it('turns a CSV into rows, each checked, and keeps the bad ones with their reasons', function () {
    $csv = implode("\n", [
        'Caption,Date,Time,Channels',
        'Good morning,2026-12-01,09:00,@ada',
        'To both,2026-12-01,9:30 am,@ada | Corner Shop',
        'Bad day,01/12/2026,09:00,@ada',
        'Who is this,2026-12-01,09:00,@nobody',
        'No time,2026-12-01,,@ada',
        'Too late,2026-11-01,09:00,@ada',
        str_repeat('x', 300).',2026-12-01,09:00,@ada',
        'No channel,2026-12-01,09:00,',
    ]);

    $response = $this->postJson($this->base, ['csv' => $csv, 'name' => 'December'])->assertCreated()
        ->assertJsonPath('batch.name', 'December')
        ->assertJsonPath('batch.status', 'ready')
        ->assertJsonPath('batch.timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('batch.counts', ['total' => 8, 'valid' => 2, 'invalid' => 6, 'queued' => 0, 'scheduled' => 0, 'failed' => 0])
        ->assertJsonPath('batch.can', ['edit' => true, 'schedule' => true])
        ->assertJsonPath('batch.quota', [['month' => '2026-12-01', 'needed' => 3, 'remaining' => 5000, 'allowed' => 5000, 'over' => 0]])
        ->assertJsonPath('import.added', 8)
        ->assertJsonPath('import.columns', ['Caption' => 'text', 'Date' => 'date', 'Time' => 'time', 'Channels' => 'channels']);

    $rows = ($this->rows)($response->json('batch.id'));
    $issue = fn (int $row) => [$rows[$row]['status'], $rows[$row]['issues'][0]['code'] ?? null, $rows[$row]['issues'][0]['field'] ?? null];

    expect($rows)->toHaveCount(8)
        ->and($rows[0])->toMatchArray(['row_no' => 1, 'status' => 'valid', 'text' => 'Good morning', 'date' => '2026-12-01', 'time' => '09:00', 'channel_ids' => [$this->ada->id], 'issues' => [], 'post_id' => null])
        ->and($rows[1])->toMatchArray(['status' => 'valid', 'time' => '09:30', 'channel_ids' => [$this->ada->id, $this->shop->id]])
        ->and($issue(2))->toBe(['invalid', 'date_invalid', 'date'])
        ->and($rows[2]['date'])->toBe('01/12/2026')
        ->and($rows[2]['issues'][0]['message'])->toContain('year first')
        ->and($issue(3))->toBe(['invalid', 'channel_unknown', 'channels'])
        ->and($rows[3]['unmatched_channels'])->toBe(['@nobody'])
        ->and($issue(4))->toBe(['invalid', 'time_required', 'time'])
        ->and($issue(5))->toBe(['invalid', 'time_passed', 'date'])
        // The composer's own preflight, on the row.
        ->and($issue(6))->toBe(['invalid', 'text_too_long', 'text'])
        ->and($issue(7))->toBe(['invalid', 'targets_required', 'channels']);

    expect(Post::query()->count())->toBe(0)
        ->and(auditEntry('batch.created')?->changes)->toMatchArray(['source' => 'csv', 'rows' => 8]);
});

it('refuses a broken file whole and creates nothing', function () {
    $this->postJson($this->base, ['csv' => "text,Caption\na,b"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['csv' => 'Two columns are both read as "text"']);

    expect(BatchImport::query()->count())->toBe(0);
});

it('starts empty, adds rows to type into, and stops at the row limit', function () {
    $batch = $this->postJson($this->base, ['blank' => 3])->assertCreated()
        ->assertJsonPath('batch.source', 'grid')
        ->assertJsonPath('batch.counts.total', 3)
        ->assertJsonPath('batch.counts.invalid', 3)
        ->json('batch.id');

    $this->postJson("{$this->base}/{$batch}/rows", ['csv' => "Pasted one\t2026-12-01\t09:00\nPasted two\t2026-12-02\t09:00"])
        ->assertCreated()
        ->assertJsonPath('import.added', 2)
        ->assertJsonPath('import.from_row_no', 4)
        ->assertJsonPath('batch.counts.total', 5);

    expect(array_column(($this->rows)($batch), 'row_no'))->toBe([1, 2, 3, 4, 5])
        ->and(($this->rows)($batch)[0]['issues'][0]['code'])->toBe('row_empty');

    $tooMany = "text\n".implode("\n", array_fill(0, BatchImport::MAX_ROWS - 4, 'Row'));

    $this->postJson("{$this->base}/{$batch}/rows", ['csv' => $tooMany])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['csv' => 'A batch can hold up to 5,000 rows']);

    expect(BatchRow::query()->count())->toBe(5);
});

it('reads the rows a page at a time', function () {
    $batch = ($this->import)("text\n".implode("\n", array_map(fn (int $n) => "Row {$n}", range(1, 7))));

    $first = $this->getJson("{$this->base}/{$batch}/rows?limit=3")->assertOk()->assertJsonPath('next_after', 3);
    $last = $this->getJson("{$this->base}/{$batch}/rows?limit=3&after=6")->assertOk()->assertJsonPath('next_after', null);

    expect(array_column($first->json('data'), 'text'))->toBe(['Row 1', 'Row 2', 'Row 3'])
        ->and(array_column($last->json('data'), 'text'))->toBe(['Row 7']);

    $this->getJson("{$this->base}/{$batch}/rows?status=valid")->assertOk()->assertJsonCount(0, 'data');
});

it('hands out the template', function () {
    $response = $this->get("{$this->base}/template.csv")->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('zenister-batch-template.csv')
        ->and($response->getContent())->toStartWith('text,date,time,channels,media,post_type,title,link');
});

/*
| Fixing rows in place
*/
it('checks a row again when it is fixed, and many rows when they are changed together', function () {
    $batch = ($this->import)("text,date,time\nOne,next week,09:00\nTwo,2026-12-02,\nThree,2026-12-03,10:00");

    $rows = ($this->rows)($batch);
    expect(array_column($rows, 'status'))->toBe(['invalid', 'invalid', 'invalid']);

    // One cell.
    $this->patchJson("{$this->base}/{$batch}/rows", ['ids' => [$rows[0]['id']], 'changes' => ['date' => '2026/12/1']])
        ->assertOk()
        ->assertJsonPath('rows.0.date', '2026-12-01')
        ->assertJsonPath('rows.0.status', 'invalid')
        ->assertJsonPath('rows.0.issues.0.code', 'targets_required');

    // The same channel and time on every row.
    $this->patchJson("{$this->base}/{$batch}/rows", ['all' => true, 'changes' => ['channel_ids' => [$this->ada->id], 'time' => '8pm']])
        ->assertOk()
        ->assertJsonPath('rows', null)
        ->assertJsonPath('batch.counts.valid', 3)
        ->assertJsonPath('batch.counts.invalid', 0);

    expect(array_column(($this->rows)($batch), 'time'))->toBe(['20:00', '20:00', '20:00']);

    $this->deleteJson("{$this->base}/{$batch}/rows", ['ids' => [$rows[1]['id']]])
        ->assertOk()
        ->assertJsonPath('deleted', 1)
        ->assertJsonPath('batch.counts.total', 2);
});

it('checks every row again when the default channels or the timezone change', function () {
    $batch = ($this->import)("text,date,time\nMorning,2026-11-18,10:30\nLater,2026-12-01,09:00");

    expect(array_column(($this->rows)($batch), 'status'))->toBe(['invalid', 'invalid']);

    $this->patchJson("{$this->base}/{$batch}", ['channel_ids' => [$this->ada->id], 'name' => 'Winter'])
        ->assertOk()
        ->assertJsonPath('batch.name', 'Winter')
        ->assertJsonPath('batch.default_channel_ids', [$this->ada->id])
        ->assertJsonPath('batch.counts.valid', 2);

    // 10:30 in Kuala Lumpur is still to come; 10:30 in Auckland was hours ago.
    $this->patchJson("{$this->base}/{$batch}", ['timezone' => 'Pacific/Auckland'])
        ->assertOk()
        ->assertJsonPath('batch.timezone', 'Pacific/Auckland')
        ->assertJsonPath('batch.counts.valid', 1);

    expect(($this->rows)($batch)[0]['issues'][0]['code'])->toBe('time_passed');
});

it('uses the kind of post and the title only where a channel has them', function () {
    $batch = ($this->import)("text,date,time,channels,post_type,title\nHi,2026-12-01,09:00,@ada,reel,My title");

    expect(($this->rows)($batch)[0])->toMatchArray(['status' => 'invalid', 'post_type' => 'reel', 'title' => 'My title'])
        ->and(($this->rows)($batch)[0]['issues'][0])->toMatchArray(['code' => 'post_type_not_supported', 'field' => 'post_type']);

    $this->patchJson("{$this->base}/{$batch}/rows", ['all' => true, 'changes' => ['post_type' => 'feed']])->assertOk()->assertJsonPath('batch.counts.valid', 1);
});

/*
| Scheduling
*/
it('schedules the ready rows as ordinary posts, once, and leaves the others behind', function () {
    $file = $this->media->add($this->team);

    $batch = ($this->import)(implode("\n", [
        'text,date,time,channels,media',
        "First,2026-12-01,09:00,@ada,{$file}",
        'Second,2026-12-02,21:15,@ada | @shop,',
        'Broken,soon,09:00,@ada,',
    ]));

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)
        // The queue runs in the request here, so the run is already over.
        ->assertJsonPath('batch.status', 'ready')
        ->assertJsonPath('batch.counts', ['total' => 3, 'valid' => 0, 'invalid' => 1, 'queued' => 0, 'scheduled' => 2, 'failed' => 0]);

    $posts = Post::query()->orderBy('scheduled_at')->get();
    $rows = ($this->rows)($batch);

    expect($posts)->toHaveCount(2)
        ->and($posts[0]->body)->toBe('First')
        ->and($posts[0]->status)->toBe(PostStatus::Scheduled)
        ->and($posts[0]->origin)->toBe('batch')
        ->and($posts[0]->batch_import_id)->toBe($batch)
        ->and($posts[0]->author_id)->toBe($this->user->id)
        ->and($posts[0]->timezone)->toBe('Asia/Kuala_Lumpur')
        // 09:00 in Kuala Lumpur.
        ->and($posts[0]->scheduled_at->toIso8601String())->toBe('2026-12-01T01:00:00+00:00')
        ->and($posts[0]->media->pluck('media_id')->all())->toBe([$file])
        ->and($posts[0]->targets->pluck('channel_id')->all())->toBe([$this->ada->id])
        ->and($posts[1]->scheduled_at->toIso8601String())->toBe('2026-12-02T13:15:00+00:00')
        ->and($posts[1]->targets->pluck('channel_id')->sort()->values()->all())->toBe(collect([$this->ada->id, $this->shop->id])->sort()->values()->all())
        ->and(PostTarget::query()->where('status', 'scheduled')->whereNotNull('due_at')->count())->toBe(3)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(3)
        ->and(array_column($rows, 'status'))->toBe(['scheduled', 'scheduled', 'invalid'])
        ->and($rows[0]['post_id'])->toBe($posts[0]->id)
        ->and($rows[2]['post_id'])->toBeNull()
        ->and(auditEntry('batch.scheduled')?->changes)->toMatchArray(['rows' => 2]);

    // Nothing is left that is ready: pressing again creates nothing.
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(409)->assertJsonPath('code', 'invalid_state');

    // Fix the last row, schedule again: only that row becomes a post.
    $this->patchJson("{$this->base}/{$batch}/rows", ['ids' => [$rows[2]['id']], 'changes' => ['date' => '2026-12-03']])->assertOk();

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)
        ->assertJsonPath('batch.status', 'completed')
        ->assertJsonPath('batch.counts.scheduled', 3);

    expect(Post::query()->count())->toBe(3)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(4);
});

it('answers at once and reports progress while a job does the work', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada\nTwo,2026-12-01,10:00,@ada\nThree,2026-12-01,11:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)
        ->assertJsonPath('batch.status', 'scheduling')
        ->assertJsonPath('batch.counts.queued', 3)
        ->assertJsonPath('batch.progress', ['total' => 3, 'done' => 0, 'stalled' => false])
        ->assertJsonPath('batch.can.edit', false);

    Queue::assertPushed(ScheduleBatchRowsJob::class, 1);
    expect(Post::query()->count())->toBe(0);

    // The batch is closed for changes while it runs.
    $row = ($this->rows)($batch)[0]['id'];
    $this->patchJson("{$this->base}/{$batch}/rows", ['ids' => [$row], 'changes' => ['text' => 'Changed']])->assertForbidden();
    $this->deleteJson("{$this->base}/{$batch}")->assertForbidden();

    // A chunk of two, then the rest.
    expect(app(ProcessBatchRows::class)->handle($batch, limit: 2))->toBeTrue();

    $this->getJson("{$this->base}/{$batch}")->assertOk()
        ->assertJsonPath('batch.status', 'scheduling')
        ->assertJsonPath('batch.progress', ['total' => 3, 'done' => 2, 'stalled' => false])
        ->assertJsonPath('batch.quota', null);

    expect(app(ProcessBatchRows::class)->handle($batch, limit: 2))->toBeFalse();

    $this->getJson("{$this->base}/{$batch}")->assertOk()
        ->assertJsonPath('batch.status', 'completed')
        ->assertJsonPath('batch.progress', null)
        ->assertJsonPath('batch.counts.scheduled', 3);

    expect(Post::query()->count())->toBe(3)
        ->and(BatchImport::query()->sole()->completed_at)->not->toBeNull();
});

it('never makes two posts from one row, however often the run is repeated', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada\nTwo,2026-12-01,10:00,@ada\nThree,2026-12-01,11:00,@ada\nFour,2026-12-01,12:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);

    // The first job dies after two rows.
    app(ProcessBatchRows::class)->handle($batch, limit: 2);
    expect(Post::query()->count())->toBe(2);

    // Pressing "Schedule" while it runs starts no second run: it only asks for a job again.
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.status', 'scheduling');
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    Queue::assertPushed(ScheduleBatchRowsJob::class, 3);

    // Every one of those jobs runs, and one more for good measure.
    foreach (range(1, 4) as $ignored) {
        (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));
    }

    expect(Post::query()->count())->toBe(4)
        ->and(Post::query()->pluck('body')->sort()->values()->all())->toBe(['Four', 'One', 'Three', 'Two'])
        ->and(BatchRow::query()->whereNotNull('post_id')->distinct()->count('post_id'))->toBe(4)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(4)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Completed);

    // A row that was put back in the queue by mistake still has its post: it is not made again.
    BatchRow::query()->where('row_no', 1)->update(['status' => BatchRowStatus::Queued->value]);
    BatchImport::query()->update(['status' => BatchStatus::Scheduling->value]);

    app(ProcessBatchRows::class)->handle($batch);

    expect(Post::query()->count())->toBe(4);
});

it('carries on after a run stopped, without scheduling anything twice', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada\nTwo,2026-12-01,10:00,@ada\nThree,2026-12-01,11:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    app(ProcessBatchRows::class)->handle($batch, limit: 1);

    // The job is lost: nothing moves for a while, and the screen can tell.
    $this->travel(5)->minutes();
    $this->getJson("{$this->base}/{$batch}")->assertJsonPath('batch.progress', ['total' => 3, 'done' => 1, 'stalled' => true]);

    // Or the job failed outright.
    (new ScheduleBatchRowsJob($batch))->failed(new RuntimeException('boom'));

    $this->getJson("{$this->base}/{$batch}")
        ->assertJsonPath('batch.status', 'failed')
        ->assertJsonPath('batch.progress.done', 1)
        ->assertJsonPath('batch.can.schedule', true);

    expect(BatchImport::query()->sole()->error)->toContain('nothing will be scheduled twice');

    // "Schedule" again takes the rows that were left.
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)
        ->assertJsonPath('batch.status', 'scheduling')
        ->assertJsonPath('batch.error', null)
        ->assertJsonPath('batch.counts.queued', 2);

    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    expect(Post::query()->count())->toBe(3)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Completed);
});

it('keeps a row that cannot be scheduled after all, with the reason, and goes on', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nSoon,2026-11-18,10:05,@ada\nLater,2026-12-01,09:00,@ada\nGone,2026-12-01,10:00,@shop");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.counts.queued', 3);

    // By the time the job runs, the first row's time has passed and a channel is gone.
    $this->travel(30)->minutes();
    $this->shop->forceFill(['disconnected_at' => now()])->save();

    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    $rows = ($this->rows)($batch);

    expect(array_column($rows, 'status'))->toBe(['failed', 'scheduled', 'failed'])
        ->and($rows[0]['issues'][0]['code'])->toBe('time_passed')
        ->and($rows[2]['issues'][0]['code'])->toBe('channel_disconnected')
        ->and(Post::query()->count())->toBe(1)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Ready);

    $this->getJson("{$this->base}/{$batch}")->assertJsonPath('batch.counts', ['total' => 3, 'valid' => 0, 'invalid' => 0, 'queued' => 0, 'scheduled' => 1, 'failed' => 2]);
});

/*
| The monthly allowance
*/
it('holds the whole batch against the monthly allowance before anything is created', function () {
    $this->planFor($this->team, ['posts.monthly' => 5, 'connectors.allowed' => '*', 'channels.max' => 10]);

    // Two posts of this month's five are already used.
    $this->scheduled($this->user, $this->team, [$this->ada, $this->shop], '+1 day');

    $batch = ($this->import)(implode("\n", [
        'text,date,time,channels',
        'One,2026-11-20,09:00,@ada | @shop',
        'Two,2026-11-21,09:00,@ada | @shop',
        'Next month,2026-12-01,09:00,@ada',
    ]));

    $this->getJson("{$this->base}/{$batch}")->assertJsonPath('batch.quota', [
        ['month' => '2026-11-01', 'needed' => 4, 'remaining' => 3, 'allowed' => 5, 'over' => 1],
        ['month' => '2026-12-01', 'needed' => 1, 'remaining' => 5, 'allowed' => 5, 'over' => 0],
    ]);

    $this->postJson("{$this->base}/{$batch}/schedule")
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('months', [['month' => '2026-11-01', 'needed' => 4, 'remaining' => 3, 'allowed' => 5]]);

    expect(Post::query()->count())->toBe(1)
        ->and(BatchRow::query()->where('status', 'valid')->count())->toBe(3)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Ready)
        ->and($this->postsUsed($this->team))->toBe(2);

    // One row moved to December: now it fits.
    $row = ($this->rows)($batch)[1]['id'];
    $this->patchJson("{$this->base}/{$batch}/rows", ['ids' => [$row], 'changes' => ['date' => '2026-12-02']])->assertOk();

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.status', 'completed');

    expect($this->postsUsed($this->team))->toBe(4)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(3);
});

it('enforces the allowance for every row when it runs out during the run', function () {
    Queue::fake();
    $this->planFor($this->team, ['posts.monthly' => 3, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada\nTwo,2026-12-01,10:00,@ada\nThree,2026-12-01,11:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);

    // Before the job gets to it, someone schedules two posts for December by hand.
    $other = $this->draft($this->user, $this->team, [$this->ada, $this->shop]);
    app(SchedulePost::class)->handle($this->user, $other, '2026-12-05T09:00');

    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    $rows = ($this->rows)($batch);

    expect(array_column($rows, 'status'))->toBe(['scheduled', 'failed', 'failed'])
        ->and($rows[1]['issues'][0]['code'])->toBe('plan_limit_reached')
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(3)
        // The rows that did not fit left nothing behind.
        ->and(Post::query()->count())->toBe(2)
        ->and(PostTarget::query()->count())->toBe(3);
});

/*
| A thousand rows
*/
it('schedules 1,000 rows without an error and without a duplicate', function () {
    $lines = ['text,date,time,channels'];

    foreach (range(0, 999) as $n) {
        $lines[] = sprintf('"Post number %d, with a comma",2026-12-%02d,%02d:%02d,@ada', $n + 1, 1 + intdiv($n, 40), 6 + intdiv($n % 40, 4), ($n % 4) * 15);
    }

    $started = microtime(true);

    $batch = ($this->import)(implode("\n", $lines));

    $this->getJson("{$this->base}/{$batch}")->assertJsonPath('batch.counts.valid', 1000);
    $imported = microtime(true) - $started;

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)
        ->assertJsonPath('batch.status', 'completed')
        ->assertJsonPath('batch.counts', ['total' => 1000, 'valid' => 0, 'invalid' => 0, 'queued' => 0, 'scheduled' => 1000, 'failed' => 0]);

    expect(Post::query()->where('status', 'scheduled')->where('batch_import_id', $batch)->count())->toBe(1000)
        ->and(Post::query()->distinct()->count('body'))->toBe(1000)
        ->and(PostTarget::query()->where('status', 'scheduled')->count())->toBe(1000)
        ->and(BatchRow::query()->whereNotNull('post_id')->distinct()->count('post_id'))->toBe(1000)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(1000)
        // Reading and checking 1,000 rows is quick; this guards against a per-row query creeping in.
        ->and($imported)->toBeLessThan(20.0);

    // All 1,000 come back for the grid in two pages.
    $page = $this->getJson("{$this->base}/{$batch}/rows?limit=500")->assertOk()->assertJsonCount(500, 'data')->assertJsonPath('next_after', 500);
    expect($page->json('data.499.status'))->toBe('scheduled');
});

/*
| Media
*/
it('imports media links into the library when the batch is scheduled, each link once', function () {
    Storage::fake('media');
    app()->bind(MediaLibrary::class, EloquentMediaLibrary::class);
    $this->fakeDns();

    Http::fake([
        'cdn.example.com/photos/menu.png' => Http::response($this->png(), 200, ['Content-Type' => 'image/png']),
        'cdn.example.com/moved.png' => Http::response('', 302, ['Location' => 'https://cdn.example.com/photos/menu.png']),
        'cdn.example.com/page.html' => Http::response('<html><body>Not a picture</body></html>', 200, ['Content-Type' => 'image/png']),
        'cdn.example.com/missing.png' => Http::response('', 404),
    ]);

    $batch = ($this->import)(implode("\n", [
        'text,date,time,channels,media',
        'With a picture,2026-12-01,09:00,@ada,https://cdn.example.com/photos/menu.png',
        'The same picture,2026-12-02,09:00,@ada,https://cdn.example.com/photos/menu.png',
        'A page,2026-12-03,09:00,@ada,https://cdn.example.com/page.html',
        'Gone,2026-12-04,09:00,@ada,https://cdn.example.com/missing.png',
        'Not https,2026-12-05,09:00,@ada,http://cdn.example.com/a.png',
        'Not a link,2026-12-06,09:00,@ada,menu.png',
    ]));

    $rows = ($this->rows)($batch);

    // Links are not fetched while editing: the rows count as ready, with the file still to come.
    expect(array_column($rows, 'status'))->toBe(['valid', 'valid', 'valid', 'valid', 'invalid', 'invalid'])
        ->and($rows[0]['media'])->toBe([['value' => 'https://cdn.example.com/photos/menu.png', 'kind' => 'link', 'file' => null]])
        ->and($rows[4]['issues'][0])->toMatchArray(['code' => 'media_invalid', 'field' => 'media', 'message' => 'Media links must start with https://.'])
        ->and($rows[5]['issues'][0]['code'])->toBe('media_invalid');

    Http::assertNothingSent();

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.counts.scheduled', 2)->assertJsonPath('batch.counts.failed', 2);

    $rows = ($this->rows)($batch);
    $media = Media::query()->where('team_id', $this->team->id)->get();

    expect($media)->toHaveCount(1)
        ->and($media[0]->origin)->toBe('url_import')
        ->and($media[0]->mime)->toBe('image/png')
        ->and($media[0]->original_name)->toBe('menu.png')
        ->and($media[0]->isReady())->toBeTrue()
        ->and($media[0]->uploaded_by)->toBe($this->user->id)
        ->and(Post::query()->count())->toBe(2)
        ->and(Post::query()->get()->flatMap(fn (Post $post) => $post->media->pluck('media_id'))->unique()->values()->all())->toBe([$media[0]->id])
        ->and($rows[0]['media'][0]['file']['id'])->toBe($media[0]->id)
        ->and(array_column($rows, 'status'))->toBe(['scheduled', 'scheduled', 'failed', 'failed', 'invalid', 'invalid'])
        ->and($rows[2]['issues'][0])->toMatchArray(['code' => 'media_import_failed', 'field' => 'media'])
        ->and($rows[2]['issues'][0]['message'])->toContain('not supported')
        ->and($rows[3]['issues'][0]['message'])->toContain('answered 404');

    Http::assertSentCount(3);
});

it('never fetches a media link that points inside the network', function () {
    Storage::fake('media');
    app()->bind(MediaLibrary::class, EloquentMediaLibrary::class);
    $this->fakeDns(['intranet.example.com' => ['10.0.0.8'], 'hop.example.com' => ['93.184.216.34']]);

    Http::fake([
        'hop.example.com/*' => Http::response('', 302, ['Location' => 'https://intranet.example.com/secret.png']),
        '*' => Http::response($this->png(), 200),
    ]);

    $batch = ($this->import)(implode("\n", [
        'text,date,time,channels,media',
        'Inside,2026-12-01,09:00,@ada,https://intranet.example.com/secret.png',
        'Redirected inside,2026-12-02,09:00,@ada,https://hop.example.com/a.png',
    ]));

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.counts.failed', 2);

    expect(Media::query()->count())->toBe(0)
        ->and(Post::query()->count())->toBe(0)
        ->and(($this->rows)($batch)[0]['issues'][0]['message'])->toContain('private network');

    Http::assertSentCount(1);
});

it('stops downloading a media link at the size limit and keeps the library clean', function () {
    Storage::fake('media');
    app()->bind(MediaLibrary::class, EloquentMediaLibrary::class);
    $this->fakeDns();
    config(['media.url_import.max_bytes' => 1024]);

    Http::fake(['*' => Http::response(str_repeat('x', 4096), 200, ['Content-Type' => 'image/png'])]);

    $batch = ($this->import)('text,date,time,channels,media
Huge,2026-12-01,09:00,@ada,https://cdn.example.com/huge.png');

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.counts.failed', 1);

    expect(($this->rows)($batch)[0]['issues'][0]['message'])->toContain('too large')
        ->and(Media::query()->count())->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([])
        ->and(Post::query()->count())->toBe(0);
});

/*
| Who may do what
*/
it('lets a contributor build a batch but not schedule it, and an editor schedule it', function () {
    $contributor = $this->member($this->team, TeamRole::Contributor);
    $editor = $this->member($this->team, TeamRole::Editor);
    $viewer = $this->member($this->team, TeamRole::Viewer);

    $this->actingAs($contributor);

    $batch = $this->postJson($this->base, ['csv' => "text,date,time,channels\nMine,2026-12-01,09:00,@ada"])->assertCreated()
        ->assertJsonPath('batch.can', ['edit' => true, 'schedule' => false])
        ->json('batch.id');

    $this->withoutVite()->get("{$this->base}/{$batch}/edit")->assertOk();
    $this->postJson("{$this->base}/{$batch}/schedule")->assertForbidden();
    expect(Post::query()->count())->toBe(0);

    // A viewer has no business here at all.
    $this->actingAs($viewer);
    $this->get("{$this->base}/new")->assertForbidden();
    $this->postJson($this->base, ['blank' => 1])->assertForbidden();
    $this->getJson("{$this->base}/{$batch}?workspace={$this->team->slug}")->assertForbidden();
    $this->getJson("{$this->base}/{$batch}/rows")->assertForbidden();

    // An editor may work on anyone's batch, and schedule it. The posts are theirs.
    $this->actingAs($editor);
    $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.id', $batch)->assertJsonPath('data.0.author.id', $contributor->id);
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202)->assertJsonPath('batch.status', 'completed');

    expect(Post::query()->sole()->author_id)->toBe($editor->id);
});

it('keeps a contributor out of a batch that is not theirs', function () {
    $batch = ($this->import)("text,date,time,channels\nOwner's,2026-12-01,09:00,@ada");
    $row = ($this->rows)($batch)[0]['id'];

    $this->actingAs($this->member($this->team, TeamRole::Contributor));

    $this->getJson($this->base)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("{$this->base}/{$batch}?workspace={$this->team->slug}")->assertForbidden();
    $this->get("{$this->base}/{$batch}/edit")->assertForbidden();
    $this->patchJson("{$this->base}/{$batch}/rows", ['ids' => [$row], 'changes' => ['text' => 'Taken']])->assertForbidden();
    $this->deleteJson("{$this->base}/{$batch}")->assertForbidden();

    expect(BatchRow::query()->sole()->data['text'])->toBe("Owner's");
});

it('opens the Batch screen for members who may write posts', function () {
    $this->withoutVite();

    $this->get("{$this->base}/new")->assertOk()->assertInertia(fn ($page) => $page
        ->component('posts/batch')
        ->where('batchId', null)
        ->where('timezone', 'Asia/Kuala_Lumpur')
        ->where('columns.0.name', 'text')
        ->has('columns', 8));

    $batch = ($this->import)('text');

    $this->get("{$this->base}/{$batch}/edit")->assertOk()->assertInertia(fn ($page) => $page->component('posts/batch')->where('batchId', $batch));
    $this->get("{$this->base}/not-a-batch/edit")->assertNotFound();
});

/*
| One workspace never reaches into another
*/
it('keeps batches, channels and media inside their workspace', function () {
    $file = $this->media->add($this->team);
    $batch = ($this->import)("text,date,time,channels,media\nOurs,2026-12-01,09:00,@ada,{$file}");
    $row = ($this->rows)($batch)[0]['id'];

    [$stranger, $elsewhere] = $this->workspace();
    $theirs = $this->fakeChannel($elsewhere, ['name' => 'Their channel', 'handle' => '@theirs']);
    $this->planFor($elsewhere, ['posts.monthly' => 100, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $this->actingAs($stranger);
    $base = '/app/batches';

    // Our batch does not exist in their workspace, and ours is closed to them.
    $this->getJson("{$base}/{$batch}")->assertNotFound();
    $this->getJson("{$base}/{$batch}/rows")->assertNotFound();
    $this->patchJson("{$base}/{$batch}/rows", ['ids' => [$row], 'changes' => ['text' => 'Hijacked']])->assertNotFound();
    $this->postJson("{$base}/{$batch}/schedule")->assertNotFound();
    $this->deleteJson("{$base}/{$batch}")->assertNotFound();
    $this->getJson("{$this->base}/{$batch}?workspace={$this->team->slug}")->assertForbidden();
    $this->getJson($base)->assertOk()->assertJsonCount(0, 'data');

    // Our channels and our files are nothing to their batches.
    $this->postJson($base, ['blank' => 1, 'channel_ids' => [$this->ada->id]])->assertUnprocessable()->assertJsonValidationErrors('channel_ids');

    $own = $this->postJson($base, ['csv' => "text,date,time,channels,media\nBy name,2026-12-01,09:00,@ada,\nBy file,2026-12-01,09:00,@theirs,{$file}"])->assertCreated()->json('batch.id');
    $rows = $this->getJson("{$base}/{$own}/rows")->json('data');

    expect($rows[0]['status'])->toBe('invalid')
        ->and($rows[0]['unmatched_channels'])->toBe(['@ada'])
        ->and($rows[1]['status'])->toBe('invalid')
        ->and($rows[1]['issues'][0]['code'])->toBe('media_not_found')
        ->and($rows[1]['media'][0]['file'])->toBeNull();

    // A channel ID of another workspace, put on a row by hand, goes nowhere.
    $this->patchJson("{$base}/{$own}/rows", ['ids' => [$rows[0]['id']], 'changes' => ['channel_ids' => [$this->ada->id]]])
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'invalid')
        ->assertJsonPath('rows.0.issues.0.code', 'channel_unknown');

    $this->postJson("{$base}/{$own}/schedule")->assertStatus(409);

    expect(Post::query()->count())->toBe(0)
        ->and($theirs->team_id)->toBe($elsewhere->id)
        ->and(BatchRow::query()->where('batch_import_id', $batch)->sole()->data['text'])->toBe('Ours');
});

it('deletes a batch and its rows but keeps the posts it made', function () {
    $batch = ($this->import)("text,date,time,channels\nKeep me,2026-12-01,09:00,@ada\nNot ready,,,");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    $this->deleteJson("{$this->base}/{$batch}")->assertNoContent();

    expect(BatchImport::query()->count())->toBe(0)
        ->and(BatchRow::query()->count())->toBe(0)
        ->and(Post::query()->sole()->body)->toBe('Keep me')
        ->and(auditEntry('batch.deleted')?->changes)->toMatchArray(['rows' => 2, 'scheduled' => 1]);
});
