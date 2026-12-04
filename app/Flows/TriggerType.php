<?php

namespace App\Flows;

/**
 * What can set a flow off. Stored in `flows.trigger_type`. Names follow
 * docs/API.md section 4.12.
 */
enum TriggerType: string
{
    case SourceItemFound = 'source_item_found';
    case PostPublished = 'post_published';
    case PostFailed = 'post_failed';
    case MessageKeywordMatched = 'message_keyword_matched';

    public function label(): string
    {
        return match ($this) {
            self::SourceItemFound => 'A feed has a new item',
            self::PostPublished => 'A post is published',
            self::PostFailed => 'A post fails',
            self::MessageKeywordMatched => 'A comment or message has a keyword',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SourceItemFound => 'Runs once for every new item of an RSS or Atom feed.',
            self::PostPublished => 'Runs once for every channel a post goes out on.',
            self::PostFailed => 'Runs once for every channel a post could not go out on.',
            self::MessageKeywordMatched => 'Runs when someone writes one of your keywords in a comment or a direct message.',
        };
    }

    /**
     * Whether the trigger gets its events from the Inbox.
     */
    public function needsInbox(): bool
    {
        return $this === self::MessageKeywordMatched;
    }

    /**
     * Whether what sets the flow off belongs to a channel.
     */
    public function hasChannel(): bool
    {
        return $this !== self::SourceItemFound;
    }

    /**
     * The variables a template can use: name => what it holds.
     *
     * @return array<string, string>
     */
    public function variables(): array
    {
        return match ($this) {
            self::SourceItemFound => [
                'item.title' => 'Title of the item',
                'item.link' => 'Link to the item',
                'item.summary' => 'Summary of the item',
                'item.author' => 'Author of the item',
                'item.published_at' => 'When the item was published',
                'feed.name' => 'Name of the feed',
            ],
            self::PostPublished => [
                'post.text' => 'Text of the post',
                'post.url' => 'Link to the post on the platform',
                'post.published_at' => 'When it went out',
                'channel.name' => 'Name of the channel',
                'channel.platform' => 'Platform of the channel',
            ],
            self::PostFailed => [
                'post.text' => 'Text of the post',
                'channel.name' => 'Name of the channel',
                'channel.platform' => 'Platform of the channel',
                'error.message' => 'Why it failed',
                'error.class' => 'Kind of failure',
            ],
            self::MessageKeywordMatched => [
                'message.text' => 'What the person wrote',
                'message.author' => 'Who wrote it',
                'message.kind' => 'comment or dm',
                'channel.name' => 'Name of the channel',
                'channel.platform' => 'Platform of the channel',
                'post.url' => 'Link to the post that was commented on',
            ],
        };
    }
}
