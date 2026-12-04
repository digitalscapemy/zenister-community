<?php

namespace Tests\Feature\Channels;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\StepResult;
use App\Models\Channel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Drives a Publisher the way the engine does, without the engine: one step
 * at a time, keeping the checkpoint, running a step again when it says
 * "wait". For tests of a connector on its own.
 */
trait RunsPublishers
{
    /** How often the last `runPlan()` was told to wait. */
    public int $waits = 0;

    /** The checkpoint as the last `runPlan()` left it. */
    public Checkpoint $checkpoint;

    /**
     * Run every step that is not in the checkpoint yet, until the post is
     * published. `$maxWaits` = 0 stops at the first "wait" and returns it.
     */
    public function runPlan(Publisher $publisher, PublishRequest $request, ChannelContext $ctx, ?Checkpoint $done = null, int $maxWaits = 50): StepResult
    {
        $this->checkpoint = $done ?? new Checkpoint;
        $this->waits = 0;

        foreach ($publisher->plan($request)->steps as $step) {
            if ($this->checkpoint->has($step->key)) {
                continue;
            }

            while (true) {
                $result = $publisher->run($step, $request, $ctx, $this->checkpoint);

                if ($result->status !== StepResult::WAIT) {
                    break;
                }

                if (++$this->waits > $maxWaits) {
                    return $result;
                }
            }

            $this->checkpoint = $this->checkpoint->with($step->key, $result->data);

            if ($result->status === StepResult::PUBLISHED) {
                return $result;
            }
        }

        throw new RuntimeException('The plan ended without publishing.');
    }

    public function contextFor(Channel $channel): ChannelContext
    {
        return app(ChannelContexts::class)->for($channel);
    }

    /**
     * A media file whose bytes are the given string.
     *
     * @param  array<string, mixed>  $probe
     */
    public function file(string $mime, string $bytes = 'BYTES', ?int $width = null, ?int $height = null, ?int $durationMs = null, array $probe = [], ?int $size = null, string $id = 'med_1'): PublishMedia
    {
        return new PublishMedia(
            id: $id,
            url: "https://media.zenister.test/{$id}",
            mimeType: $mime,
            sizeBytes: $size ?? strlen($bytes),
            width: $width,
            height: $height,
            durationMs: $durationMs,
            reader: function () use ($bytes) {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, $bytes);
                rewind($stream);

                return $stream;
            },
            probe: $probe,
        );
    }

    /**
     * A connect attempt as the framework hands it to `AuthFlow::finish()`.
     *
     * @param  array<string, mixed>  $credentials
     * @param  list<string>  $scopes
     */
    public function attempt(string $platform, array $credentials, array $scopes = []): ConnectAttempt
    {
        return new ConnectAttempt($platform, new AppCredentials($platform, $credentials), "https://zenister.test/connect/{$platform}/callback", 'state-123', $scopes);
    }

    /**
     * The requests sent to addresses containing `$part`, in order.
     *
     * @return Collection<int, Request>
     */
    public function requestsTo(string $part, ?string $method = null): Collection
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), $part) && ($method === null || $request->method() === $method))
            ->map(fn (array $pair) => $pair[0])
            ->values();
    }
}
