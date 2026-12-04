<?php

namespace App\Flows;

use App\Flows\Contracts\InboxGateway;
use App\Flows\Steps\StepFailed;
use App\Models\Channel;
use App\Models\Flow;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What an action of a flow would do, in words, without doing it: the
 * "Test run" that sends nothing. Templates are filled in with the trigger's
 * data and the cheap things that would stop the action are checked (an
 * empty text, no channel left, nobody to act as), so a test shows the same
 * first failure a real run would. Nothing is written and no platform, feed
 * or address is called.
 *
 * The output is what the run history shows for the step:
 * `{dry_run: true, would: "...", text?: "...", channels?: [...]}`.
 */
final class DryRun
{
    public function __construct(private InboxGateway $inbox) {}

    /**
     * @param  array<string, mixed>  $config  The action's settings, as FlowRules stored them.
     * @return array<string, mixed>
     *
     * @throws StepFailed when a real run would fail here before reaching a platform
     */
    public function describe(ActionType $type, array $config, int $delayMinutes, TriggerContext $context, Flow $flow, ?User $actor): array
    {
        $render = fn (string $key) => Template::render((string) ($config[$key] ?? ''), $context->variables);

        $output = match ($type) {
            ActionType::CreatePost => $this->createPost($config, $render('text_template'), $context, $flow, $actor),
            ActionType::AddFirstComment => $this->firstComment($context, $render('text')),
            ActionType::RepostAfter => [
                'would' => 'Would publish a copy of the post on '.self::channelName($context).' '.self::hours((int) ($config['hours'] ?? 0)).' after it went out.',
            ],
            ActionType::DeleteAfter => [
                'would' => isset($config['at'])
                    ? 'Would take the post down from '.self::channelName($context).' on '.CarbonImmutable::parse((string) $config['at'])->utc()->format('j M Y, H:i').' UTC.'
                    : 'Would take the post down from '.self::channelName($context).' '.self::hours((int) ($config['hours'] ?? 0)).' after it went out.',
            ],
            ActionType::SendWebhook => [
                'would' => 'Would send a signed request with what happened to '.(string) ($config['url'] ?? 'your address').'.',
            ],
            ActionType::Notify => $this->notify($config, $render('message')),
            ActionType::ReplyComment, ActionType::SendDm => $this->reply($type, $context, $render('text')),
        };

        if ($delayMinutes > 0) {
            $output['would'] = 'After waiting '.self::minutes($delayMinutes).': '.lcfirst($output['would']);
        }

        return ['dry_run' => true, ...$output];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{would: string, text: string, channels: list<string>}
     */
    private function createPost(array $config, string $text, TriggerContext $context, Flow $flow, ?User $actor): array
    {
        if ($actor === null) {
            throw new StepFailed('no_actor', 'Nobody in this workspace is allowed to run this flow any more. Save it again as an editor or admin.');
        }

        if ($text === '') {
            throw new StepFailed('empty_post', 'The template left nothing to post: every variable in it was empty.');
        }

        $channels = Channel::query()
            ->where('team_id', $flow->team_id)
            ->connected()
            ->whereIn('id', (array) ($config['channel_ids'] ?? []))
            ->orderBy('position')
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->values()
            ->all();

        if ($channels === []) {
            throw new StepFailed('no_channels', 'None of the channels of this action are connected any more.');
        }

        $how = match ((string) ($config['mode'] ?? 'draft')) {
            'queue' => 'add it to the queue of',
            'offset' => 'schedule it '.self::minutes(max(1, (int) ($config['offset_minutes'] ?? 1))).' later on',
            default => 'keep it as a draft for',
        };

        $image = ! empty($config['include_image']) && $context->ref('image_url') !== null;

        return [
            'would' => "Would write this post as {$actor->name} and {$how} ".implode(', ', $channels).($image ? ', with the image of the item.' : '.'),
            'text' => $text,
            'channels' => array_values($channels),
        ];
    }

    /**
     * @return array{would: string, text: string}
     */
    private function firstComment(TriggerContext $context, string $text): array
    {
        if ($text === '') {
            throw new StepFailed('empty_text', 'The comment was empty: every variable in it was empty.');
        }

        return ['would' => 'Would add this comment under the post on '.self::channelName($context).'.', 'text' => $text];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{would: string, text: string}
     */
    private function notify(array $config, string $message): array
    {
        $who = match ((string) ($config['audience'] ?? 'creator')) {
            'admins' => 'the owner and admins',
            'everyone' => 'everyone in this workspace',
            default => 'the member who made this flow',
        };

        $how = array_map(fn ($channel) => $channel === 'email' ? 'by email' : 'in the app', (array) ($config['channels'] ?? ['in_app']));

        return ['would' => "Would tell {$who} ".implode(' and ', array_unique($how)).'.', 'text' => $message];
    }

    /**
     * @return array{would: string, text: string}
     */
    private function reply(ActionType $type, TriggerContext $context, string $text): array
    {
        if (! $this->inbox->available()) {
            throw new StepFailed('needs_inbox', 'This action needs the Inbox, which is not available yet.');
        }

        if ($text === '') {
            throw new StepFailed('empty_text', 'The reply was empty: every variable in it was empty.');
        }

        if ($type === ActionType::ReplyComment && $context->fact('kind') !== 'comment') {
            throw new StepFailed('not_a_comment', 'Only a comment can be replied to. Use "Send a direct message" for messages.');
        }

        $person = $context->variables['message.author'] ?? '';
        $person = $person === '' ? 'the person who wrote' : $person;

        return [
            'would' => $type === ActionType::ReplyComment
                ? "Would reply to the comment of {$person} on ".self::channelName($context).'.'
                : "Would send {$person} a direct message from ".self::channelName($context).'.',
            'text' => $text,
        ];
    }

    private static function channelName(TriggerContext $context): string
    {
        $name = $context->variables['channel.name'] ?? '';

        return $name === '' ? 'its channel' : $name;
    }

    private static function hours(int $hours): string
    {
        return $hours === 1 ? '1 hour' : "{$hours} hours";
    }

    private static function minutes(int $minutes): string
    {
        return match (true) {
            $minutes % 1440 === 0 => $minutes === 1440 ? '1 day' : intdiv($minutes, 1440).' days',
            $minutes % 60 === 0 => $minutes === 60 ? '1 hour' : intdiv($minutes, 60).' hours',
            default => $minutes === 1 ? '1 minute' : "{$minutes} minutes",
        };
    }
}
