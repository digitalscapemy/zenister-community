<?php

namespace App\Api;

/**
 * What an API key may be allowed to do (docs/API.md section 1.3). Every
 * endpoint asks for exactly one scope.
 *
 * A scope is a ceiling, not a grant: the key also never does more than the
 * role of the member who created it (see App\Api\Middleware\RequireScope).
 */
enum ApiScope: string
{
    case WorkspaceRead = 'workspace:read';
    case MembersRead = 'members:read';
    case MembersWrite = 'members:write';
    case ChannelsRead = 'channels:read';
    case ChannelsWrite = 'channels:write';
    case MediaRead = 'media:read';
    case MediaWrite = 'media:write';
    case PostsRead = 'posts:read';
    case PostsWrite = 'posts:write';
    case InboxRead = 'inbox:read';
    case InboxWrite = 'inbox:write';
    case InsightsRead = 'insights:read';
    case FlowsRead = 'flows:read';
    case FlowsWrite = 'flows:write';
    case WebhooksRead = 'webhooks:read';
    case WebhooksWrite = 'webhooks:write';

    /**
     * Whether the API has endpoints for this scope yet. Only these can be
     * put on a key. A scope added before its endpoints exist is switched
     * off here until they are in routes/api.php.
     */
    public function isAvailable(): bool
    {
        return true;
    }

    public function label(): string
    {
        return match ($this) {
            self::WorkspaceRead => 'Workspace',
            self::MembersRead => 'Members',
            self::MembersWrite => 'Manage members',
            self::ChannelsRead => 'Channels',
            self::ChannelsWrite => 'Manage channels',
            self::MediaRead => 'Media',
            self::MediaWrite => 'Upload media',
            self::PostsRead => 'Posts',
            self::PostsWrite => 'Write posts',
            self::InboxRead => 'Inbox',
            self::InboxWrite => 'Reply in the inbox',
            self::InsightsRead => 'Insights',
            self::FlowsRead => 'Flows',
            self::FlowsWrite => 'Manage flows',
            self::WebhooksRead => 'Webhooks',
            self::WebhooksWrite => 'Manage webhooks',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::WorkspaceRead => 'Read the workspace, its usage and what its plan includes.',
            self::MembersRead => 'Read who is in the workspace and who was invited.',
            self::MembersWrite => 'Send and cancel invitations, change the role of a member and remove members.',
            self::ChannelsRead => 'Read channels, their health, their limits and their queue slots.',
            self::ChannelsWrite => 'Pause, resume, check and disconnect channels, make connect links, and change queue slots.',
            self::MediaRead => 'Read files in the media library, and what arrived through an upload link.',
            self::MediaWrite => 'Upload files to the media library, and make upload links.',
            self::PostsRead => 'Read posts, repeating posts and batches, and check a post before sending it.',
            self::PostsWrite => 'Create, change, delete, publish and retry posts; repeating posts and batches.',
            self::InboxRead => 'Read conversations and saved replies.',
            self::InboxWrite => 'Reply, write notes, assign and change conversations; manage saved replies.',
            self::InsightsRead => 'Read and export insights.',
            self::FlowsRead => 'Read flows, their runs and their feeds.',
            self::FlowsWrite => 'Create, change, delete and switch flows; add and remove feeds.',
            self::WebhooksRead => 'Read webhook endpoints and deliveries.',
            self::WebhooksWrite => 'Create, change and test webhook endpoints.',
        };
    }

    /**
     * The scopes a key can be given today.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $scope) => $scope->isAvailable()));
    }

    /**
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $scope) => [
            'value' => $scope->value,
            'label' => $scope->label(),
            'description' => $scope->description(),
        ], self::available());
    }
}
