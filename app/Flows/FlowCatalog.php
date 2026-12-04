<?php

namespace App\Flows;

use App\Flows\Contracts\InboxGateway;
use App\Models\Team;

/**
 * Everything the flow builder can offer, as data for the page: the
 * triggers with their variables, the conditions and actions with the
 * triggers they fit, and the ready-made recipes. One source for the
 * builder and for FlowRules, so the page never offers what a save refuses.
 */
final class FlowCatalog
{
    public function __construct(private InboxGateway $inbox, private InboxAccess $access) {}

    /**
     * @param  Team|null  $team  The workspace the builder is opened in: what needs the Inbox is only offered when its plan includes it.
     * @return array{triggers: list<array<string, mixed>>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>, recipes: list<array<string, mixed>>, inbox_available: bool, inbox_refusal: string|null}
     */
    public function toArray(?Team $team = null): array
    {
        $refusal = $team === null
            ? ($this->inbox->available() ? null : 'This needs the Inbox, which is not available yet.')
            : $this->access->refusal($team);
        $inbox = $refusal === null;

        $triggers = array_map(fn (TriggerType $type) => [
            'type' => $type->value,
            'label' => $type->label(),
            'description' => $type->description(),
            'has_channel' => $type->hasChannel(),
            'needs_inbox' => $type->needsInbox(),
            'available' => ! $type->needsInbox() || $inbox,
            'variables' => array_map(
                fn (string $name, string $description) => ['name' => $name, 'description' => $description],
                array_keys($type->variables()),
                array_values($type->variables()),
            ),
        ], TriggerType::cases());

        $conditions = array_map(fn (string $type) => [
            'type' => $type,
            'label' => self::conditionLabel($type),
            'operators' => Conditions::operators($type),
            'triggers' => array_values(array_map(
                fn (TriggerType $trigger) => $trigger->value,
                array_filter(TriggerType::cases(), fn (TriggerType $trigger) => Conditions::worksWith($type, $trigger)),
            )),
        ], Conditions::TYPES);

        $actions = array_map(fn (ActionType $type) => [
            'type' => $type->value,
            'label' => $type->label(),
            'description' => $type->description(),
            'triggers' => array_map(fn (TriggerType $trigger) => $trigger->value, $type->triggers()),
            'needs_inbox' => $type->needsInbox(),
            'available' => ! $type->needsInbox() || $inbox,
        ], ActionType::cases());

        return [
            'triggers' => $triggers,
            'conditions' => $conditions,
            'actions' => $actions,
            'recipes' => self::recipes($inbox),
            'inbox_available' => $inbox,
            // Why not, in a sentence, when it is not.
            'inbox_refusal' => $refusal,
        ];
    }

    /**
     * The ready-made recipes (the product spec section 5.5). Each prefills
     * the builder; what is left empty is what the member fills in.
     *
     * @return list<array<string, mixed>>
     */
    public static function recipes(bool $inbox): array
    {
        return [
            [
                'key' => 'rss_to_queue',
                'name' => 'Blog to queue',
                'description' => 'Every new item of your feed becomes a post in the queue of the channels you pick.',
                'fill' => ['A feed', 'Channels'],
                'needs_inbox' => false,
                'available' => true,
                'trigger' => ['type' => TriggerType::SourceItemFound->value, 'config' => ['source_id' => null]],
                'conditions' => [],
                'actions' => [[
                    'type' => ActionType::CreatePost->value,
                    'delay_minutes' => 0,
                    'config' => ['mode' => 'queue', 'channel_ids' => [], 'text_template' => "{{item.title}}\n\n{{item.link}}", 'include_image' => true],
                ]],
            ],
            [
                'key' => 'failed_notify',
                'name' => 'Tell me when a post fails',
                'description' => 'Get a message in the app and by email the moment a post could not go out.',
                'fill' => [],
                'needs_inbox' => false,
                'available' => true,
                'trigger' => ['type' => TriggerType::PostFailed->value, 'config' => ['channel_ids' => []]],
                'conditions' => [],
                'actions' => [[
                    'type' => ActionType::Notify->value,
                    'delay_minutes' => 0,
                    'config' => ['audience' => 'creator', 'channels' => ['in_app', 'email'], 'message' => 'A post to {{channel.name}} failed: {{error.message}}'],
                ]],
            ],
            [
                'key' => 'published_first_comment',
                'name' => 'First comment after publishing',
                'description' => 'Adds your comment under every post right after it goes out: a link, hashtags, a question.',
                'fill' => ['The comment'],
                'needs_inbox' => false,
                'available' => true,
                'trigger' => ['type' => TriggerType::PostPublished->value, 'config' => ['channel_ids' => []]],
                'conditions' => [],
                'actions' => [[
                    'type' => ActionType::AddFirstComment->value,
                    'delay_minutes' => 0,
                    'config' => ['text' => ''],
                ]],
            ],
            [
                'key' => 'keyword_reply',
                'name' => 'Reply to a keyword',
                'description' => 'When someone comments one of your keywords, answer them with your text. Once per person per day.',
                'fill' => ['Keywords', 'The reply'],
                'needs_inbox' => true,
                'available' => $inbox,
                'trigger' => ['type' => TriggerType::MessageKeywordMatched->value, 'config' => ['channel_ids' => [], 'kinds' => ['comment'], 'keywords' => [], 'match' => 'any']],
                'conditions' => [],
                'actions' => [[
                    'type' => ActionType::ReplyComment->value,
                    'delay_minutes' => 0,
                    'config' => ['text' => ''],
                ]],
            ],
        ];
    }

    private static function conditionLabel(string $type): string
    {
        return match ($type) {
            'channel' => 'Channel',
            'platform' => 'Platform',
            'text' => 'Text',
            'item_field' => 'Field of the item',
            'has_image' => 'Item has an image',
            'time' => 'Day and time',
            default => $type,
        };
    }
}
