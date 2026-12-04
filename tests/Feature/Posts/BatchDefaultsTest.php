<?php

use App\Actions\Batch\ProcessBatchRows;
use App\Actions\Batch\ResumeStalledBatches;
use App\Enums\BatchStatus;
use App\Jobs\Batch\ScheduleBatchRowsJob;
use App\Models\AuditLog;
use App\Models\BatchImport;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

beforeEach(function () {
    // A Wednesday in the middle of a month, 02:00 UTC (10:00 in Kuala Lumpur).
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    Http::preventStrayRequests();
    $this->planFor($this->team, ['posts.monthly' => 5000, 'connectors.allowed' => '*', 'channels.max' => 10, 'media.storage_gb' => 1]);

    $this->ada = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
    $this->base = '/app/batches';

    $this->actingAs($this->user);

    $this->import = fn (string $csv, array $extra = []): string => $this->postJson($this->base, ['csv' => $csv, ...$extra])->assertCreated()->json('batch.id');
    $this->rows = fn (string $batch): array => $this->getJson("{$this->base}/{$batch}/rows")->assertOk()->json('data');
});

/*
| Defaults for this import: platform options per channel
*/
it('gives every row of a Pinterest channel its board from the defaults of the import', function () {
    $pins = $this->pinterestChannel($this->team, ['name' => 'Pin Board', 'handle' => '@pins']);
    $image = $this->media->add($this->team);

    $batch = ($this->import)(implode("\n", [
        'text,date,time,channels,media_ids,title,link',
        "First pin,2026-12-01,09:00,@pins,{$image},,",
        "Second pin,2026-12-02,09:00,@pins,{$image},Its own title,https://acme.io/two",
        'A plain post,2026-12-01,10:00,@ada,,,',
    ]));

    // Without a board, a row for Pinterest cannot be scheduled.
    $before = ($this->rows)($batch);

    expect($before[0]['status'])->toBe('invalid')
        ->and(collect($before[0]['issues'])->firstWhere('code', 'option_required'))->toMatchArray(['field' => 'channels', 'channel_id' => $pins->id])
        ->and($before[2]['status'])->toBe('valid');

    $this->patchJson("{$this->base}/{$batch}", ['channel_options' => [
        $pins->id => ['options' => ['board_id' => '901', 'title' => 'The title of the import', 'made_up' => 'x']],
    ]])
        ->assertOk()
        ->assertJsonPath("batch.channel_options.{$pins->id}.options", ['board_id' => '901', 'title' => 'The title of the import'])
        ->assertJsonPath('batch.counts.valid', 3)
        ->assertJsonPath('batch.counts.invalid', 0);

    Queue::fake();
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    $options = PostTarget::query()->where('channel_id', $pins->id)->orderBy('scheduled_at')->get()->map(fn (PostTarget $target) => $target->options)->all();

    expect($options)->toBe([
        ['board_id' => '901', 'title' => 'The title of the import'],
        // What a row says itself wins over the defaults.
        ['board_id' => '901', 'title' => 'Its own title', 'link' => 'https://acme.io/two'],
    ])
        ->and(PostTarget::query()->where('channel_id', $this->ada->id)->sole()->options)->toBeNull()
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Completed);
});

it('checks every row again when the defaults change, and forgets them when they are cleared', function () {
    $pins = $this->pinterestChannel($this->team, ['name' => 'Pin Board', 'handle' => '@pins']);
    $image = $this->media->add($this->team);

    $batch = ($this->import)("text,date,time,channels,media_ids\nA pin,2026-12-01,09:00,@pins,{$image}");

    $this->patchJson("{$this->base}/{$batch}", ['channel_options' => [$pins->id => ['options' => ['board_id' => '901']]]])
        ->assertJsonPath('batch.counts.valid', 1);

    // A channel that is left out has no defaults any more.
    $this->patchJson("{$this->base}/{$batch}", ['channel_options' => []])
        ->assertOk()
        ->assertJsonPath('batch.channel_options', [])
        ->assertJsonPath('batch.counts.invalid', 1);

    // Other changes leave the defaults alone.
    $this->patchJson("{$this->base}/{$batch}", ['channel_options' => [$pins->id => ['options' => ['board_id' => '902']]]])->assertOk();
    $this->patchJson("{$this->base}/{$batch}", ['name' => 'December pins'])
        ->assertOk()
        ->assertJsonPath("batch.channel_options.{$pins->id}.options.board_id", '902')
        ->assertJsonPath('batch.counts.valid', 1);
});

it('keeps only what a channel of this workspace really has', function () {
    [, $elsewhere] = $this->workspace();
    $theirs = $this->fakeChannel($elsewhere, ['name' => 'Not ours']);
    $pins = $this->pinterestChannel($this->team, ['name' => 'Pin Board', 'handle' => '@pins']);

    $batch = ($this->import)("text,date,time,channels\nHello,2026-12-01,09:00,@ada");

    $this->patchJson("{$this->base}/{$batch}", ['channel_options' => [
        $theirs->id => ['options' => ['board_id' => '1']],
        'not-a-channel' => ['options' => ['board_id' => '1']],
        // X has no board, and no "reel" kind of post.
        $this->ada->id => ['post_type' => 'reel', 'options' => ['board_id' => '1']],
        $pins->id => ['post_type' => 'pin', 'options' => ['board_id' => ['an', 'array'], 'cover_image_key_frame_time' => '3', 'alt_text' => '  A cat  ']],
    ]])
        ->assertOk()
        ->assertJsonPath('batch.channel_options', [
            $pins->id => ['post_type' => 'pin', 'options' => ['alt_text' => 'A cat', 'cover_image_key_frame_time' => 3]],
        ]);
});

it('lets only who may edit the batch change its defaults', function () {
    $pins = $this->pinterestChannel($this->team, ['name' => 'Pin Board', 'handle' => '@pins']);
    $batch = ($this->import)("text,date,time,channels\nHello,2026-12-01,09:00,@ada");

    [$stranger, $elsewhere] = $this->workspace();

    $this->actingAs($stranger)
        ->patchJson("/app/batches/{$batch}", ['channel_options' => [$pins->id => ['options' => ['board_id' => '1']]]])
        ->assertNotFound();
});

/*
| A run whose job was lost carries on by itself
*/
it('carries on a run whose job was lost, without anyone pressing a button', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada\nTwo,2026-12-01,10:00,@ada\nThree,2026-12-01,11:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    app(ProcessBatchRows::class)->handle($batch, limit: 1);

    Queue::fake();

    // A run that is moving is left alone.
    $this->travel(1)->minutes();
    $this->artisan('batches:resume')->expectsOutputToContain('Carried on 0')->assertSuccessful();
    Queue::assertNothingPushed();

    // The job is lost: nothing moves for a while.
    $this->travel(5)->minutes();
    $this->getJson("{$this->base}/{$batch}")->assertJsonPath('batch.progress.stalled', true);

    $this->artisan('batches:resume')->expectsOutputToContain('Carried on 1')->assertSuccessful();

    Queue::assertPushed(ScheduleBatchRowsJob::class, fn (ScheduleBatchRowsJob $job) => $job->batchId === $batch);
    $this->getJson("{$this->base}/{$batch}")->assertJsonPath('batch.progress.stalled', false);

    // Asked again right away, it does not pile up jobs.
    $this->artisan('batches:resume')->expectsOutputToContain('Carried on 0')->assertSuccessful();
    Queue::assertPushed(ScheduleBatchRowsJob::class, 1);

    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    expect(Post::query()->count())->toBe(3)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Completed);
});

it('starts a run that died again a few times, then leaves it to the button', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada\nTwo,2026-12-01,10:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);

    foreach (range(1, ResumeStalledBatches::MAX_RESTARTS) as $time) {
        (new ScheduleBatchRowsJob($batch))->failed(new RuntimeException('boom'));

        expect(app(ResumeStalledBatches::class)->handle())->toBe(1)
            ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Scheduling)
            ->and(BatchImport::query()->sole()->error)->toBeNull();
    }

    expect(AuditLog::query()->where('action', 'batch.resumed')->count())->toBe(ResumeStalledBatches::MAX_RESTARTS);

    // It keeps dying: now a person has to look.
    (new ScheduleBatchRowsJob($batch))->failed(new RuntimeException('boom'));

    expect(app(ResumeStalledBatches::class)->handle())->toBe(0)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Failed);

    // The button still works, and nothing was scheduled twice along the way.
    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    expect(Post::query()->count())->toBe(2)
        ->and(BatchImport::query()->sole()->status)->toBe(BatchStatus::Completed);
});

it('leaves a finished or failed batch without queued rows alone', function () {
    Queue::fake();

    $batch = ($this->import)("text,date,time,channels\nOne,2026-12-01,09:00,@ada");

    $this->postJson("{$this->base}/{$batch}/schedule")->assertStatus(202);
    (new ScheduleBatchRowsJob($batch))->handle(app(ProcessBatchRows::class));

    $this->travel(10)->minutes();

    expect(app(ResumeStalledBatches::class)->handle())->toBe(0);

    BatchImport::query()->whereKey($batch)->update(['status' => BatchStatus::Failed->value]);

    expect(app(ResumeStalledBatches::class)->handle())->toBe(0);
});
