<?php

namespace App\Mcp\Support;

use App\Http\Requests\Posts\SavePostRequest;
use App\Mcp\McpContext;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;

/**
 * The content of a post as an agent writes it (`create_post`,
 * `update_post`, `validate_post`), turned into what App\Actions\Posts\SavePost
 * takes. The only translation is the one docs/API.md section 6.3 names:
 * `channels` are selectors (ChannelSelector) instead of a list of targets,
 * and `options_by_channel` maps a selector to that channel's options.
 *
 * A key that is absent leaves that part of the post alone. A channel that
 * stays on the post keeps its own caption, media and time.
 */
class PostInput
{
    public function __construct(private ChannelSelector $selector) {}

    /**
     * The schema properties shared by the tools that take post content.
     *
     * @return array<string, Type>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()
                ->description('The caption. Nothing is ever cut to fit: text that is too long for a channel is reported as an issue.'),
            'media_ids' => $schema->array()->items($schema->string())
                ->description('IDs of files in the media library (list_media, import_media_from_url), in order. Never send file bytes or base64.'),
            'thread' => $schema->array()->items($schema->string())
                ->description('Follow-up posts of a thread, in order, for channels that support threads (X, Threads, Bluesky, Mastodon). The first post is `text`.'),
            'channels' => $schema->array()
                ->description('Where the post goes. Each item is a channel_id (best), a platform ("instagram"), a handle or name, or {"platform": "...", "name": "..."}. Anything matching more than one channel fails with ambiguous_channel and nothing is saved.'),
            'options_by_channel' => $schema->object()
                ->description('Platform options per channel: an object keyed by channel_id (or another selector) whose values are that channel\'s options object, as described by get_channel_options.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'text' => ['sometimes', 'nullable', 'string', 'max:'.SavePostRequest::MAX_TEXT],
            'media_ids' => ['sometimes', 'array', 'max:'.SavePostRequest::MAX_MEDIA],
            'media_ids.*' => ['required', 'uuid'],
            'thread' => ['sometimes', 'array', 'max:'.Post::MAX_CHAIN_PARTS],
            'thread.*' => ['required', 'string', 'max:'.SavePostRequest::MAX_TEXT],
            'channels' => ['sometimes', 'array', 'max:50'],
            'options_by_channel' => ['sometimes', 'array', 'max:50'],
            'options_by_channel.*' => ['array'],
        ];
    }

    /**
     * @return array{data: array<string, mixed>, channels: list<Channel>|null} What SavePost takes, and the channels the selectors resolved to (null = not given).
     *
     * @throws ToolError
     */
    public function resolve(McpContext $context, Request $request, ?Post $existing = null): array
    {
        $data = [];

        if ($request->has('text')) {
            $data['text'] = $request->get('text');
        }

        if ($request->has('media_ids')) {
            $data['media'] = array_map(fn ($id) => ['media_id' => strtolower((string) $id)], array_values((array) $request->get('media_ids')));
        }

        if ($request->has('thread')) {
            $data['chain'] = array_map(fn ($text) => ['text' => (string) $text], array_values((array) $request->get('thread')));
        }

        $channels = $request->has('channels')
            ? $this->selector->many($context->team, array_values((array) $request->get('channels')))
            : null;

        $options = [];

        foreach ((array) $request->get('options_by_channel', []) as $selector => $value) {
            $options[$this->selector->one($context->team, (string) $selector)->id] = (array) $value;
        }

        if ($channels === null && $options === []) {
            return ['data' => $data, 'channels' => null];
        }

        $current = $existing === null ? collect() : $existing->targets()->get()->keyBy('channel_id');
        $channelIds = $channels === null ? $current->keys()->all() : array_map(fn (Channel $channel) => $channel->id, $channels);

        foreach (array_keys($options) as $channelId) {
            if (! in_array($channelId, $channelIds, true)) {
                throw new ToolError(
                    'validation_failed',
                    'options_by_channel names a channel that is not one of the post\'s channels. Add it to `channels` too.',
                    422,
                    ['channel_id' => $channelId],
                );
            }
        }

        $data['targets'] = array_map(
            fn (string $channelId) => $this->row($channelId, $current->get($channelId), $options),
            $channelIds,
        );

        return ['data' => $data, 'channels' => $channels];
    }

    /**
     * One target row for SavePost. What a channel already has on the post
     * is carried over, because SavePost replaces a target's row as a whole.
     *
     * @param  array<string, array<string, mixed>>  $options
     * @return array<string, mixed>
     */
    private function row(string $channelId, ?PostTarget $target, array $options): array
    {
        $row = ['channel_id' => $channelId];

        if ($target !== null) {
            $row['text'] = $target->body_override;
            $row['options'] = $target->options;
            $row['post_type'] = $target->post_type;

            if ($target->has_time_override && $target->scheduled_at !== null) {
                $row['scheduled_at'] = $target->scheduled_at->toIso8601String();
            }

            if ($target->has_media_override) {
                $row['media'] = PostMedia::query()
                    ->where('post_id', $target->post_id)
                    ->where('post_target_id', $target->id)
                    ->where('part', 0)
                    ->orderBy('position')
                    ->get()
                    ->map(fn (PostMedia $media) => ['media_id' => $media->media_id, 'alt_text' => $media->alt_text])
                    ->all();
            }
        }

        if (array_key_exists($channelId, $options)) {
            $row['options'] = $options[$channelId];
        }

        return $row;
    }
}
