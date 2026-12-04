<?php

namespace App\Connectors;

use App\Settings\Field;

/**
 * The 14 platforms Zenister connects to, in one place. /admin builds its
 * Connectors screen from this, and the connectors themselves build on it.
 *
 * Source: the product spec section 4 (4.1 connect method, 4.4 capabilities).
 * The docs do not list credential fields or scopes per platform, so those
 * follow each platform's developer documentation.
 *
 * Checked against the connectors' own code (26 Nov 2026): every credential
 * field below is read by its connector under this name, and every API call
 * a connector makes is covered by a scope listed here. A field or a webhook
 * address is only listed once something reads it (the Meta webhook verify
 * token and addresses came back with the inbox, 27 Nov 2026). The names and the
 * meaning of the scopes themselves still have to be held against each
 * platform's live documentation before a developer app goes to review.
 */
class ConnectorCatalog
{
    /** @var array<string, ConnectorDefinition>|null */
    private ?array $definitions = null;

    /**
     * @return array<string, ConnectorDefinition>
     */
    public function all(): array
    {
        return $this->definitions ??= collect($this->definitions())
            ->keyBy(fn (ConnectorDefinition $definition) => $definition->platform)
            ->all();
    }

    public function get(string $platform): ?ConnectorDefinition
    {
        return $this->all()[$platform] ?? null;
    }

    /**
     * @return list<string>
     */
    public function platforms(): array
    {
        return array_keys($this->all());
    }

    /**
     * @return list<ConnectorDefinition>
     */
    private function definitions(): array
    {
        return [
            new ConnectorDefinition(
                platform: 'facebook',
                name: 'Facebook',
                channel: 'Page',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('app_id', 'App ID')->required(),
                    Field::secret('app_secret', 'App secret')->required(),
                    Field::text('config_id', 'Login configuration ID')
                        ->help('Only for apps that use Facebook Login for Business.'),
                    Field::secret('webhook_verify_token', 'Webhook verify token')
                        ->help('Any random string. Type the same one into the Webhooks product of the Meta app; without it the inbox is only polled.'),
                ],
                scopes: [
                    'publish' => ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement', 'business_management'],
                    'inbox' => ['pages_manage_engagement', 'pages_read_user_content', 'pages_manage_metadata', 'pages_messaging'],
                    'insights' => ['read_insights'],
                ],
                appReview: true,
                hasWebhook: true,
                consoleUrl: 'https://developers.facebook.com/apps',
            ),
            new ConnectorDefinition(
                platform: 'instagram',
                name: 'Instagram',
                channel: 'Professional account (Business or Creator)',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('app_id', 'Instagram app ID')->required()
                        ->help('From the Instagram product of the Meta app (Instagram Login), not the Meta app ID.'),
                    Field::secret('app_secret', 'Instagram app secret')->required(),
                    Field::secret('webhook_verify_token', 'Webhook verify token')
                        ->help('Any random string. Type the same one into the Instagram webhooks of the Meta app; without it the inbox is only polled.'),
                ],
                scopes: [
                    'publish' => ['instagram_business_basic', 'instagram_business_content_publish'],
                    'inbox' => ['instagram_business_manage_comments', 'instagram_business_manage_messages'],
                    'insights' => ['instagram_business_manage_insights'],
                ],
                appReview: true,
                hasWebhook: true,
                consoleUrl: 'https://developers.facebook.com/apps',
                note: 'Uses Instagram Login (a professional account; no Facebook Page needed).',
            ),
            new ConnectorDefinition(
                platform: 'threads',
                name: 'Threads',
                channel: 'Threads account',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('app_id', 'Threads app ID')->required()
                        ->help('From the Threads product of the Meta app.'),
                    Field::secret('app_secret', 'Threads app secret')->required(),
                ],
                scopes: [
                    // threads_delete: the connector deletes posts (`DELETE /{id}`), which Threads only allows with it.
                    'publish' => ['threads_basic', 'threads_content_publish', 'threads_delete'],
                    // Replies under the account's posts (read, answer, hide), and posts that mention it.
                    'inbox' => ['threads_read_replies', 'threads_manage_replies', 'threads_manage_mentions'],
                    'insights' => ['threads_manage_insights'],
                ],
                appReview: true,
                consoleUrl: 'https://developers.facebook.com/apps',
                // Without threads_delete an account still connects and publishes; only deleting from Zenister is refused.
                optionalScopes: ['threads_delete'],
            ),
            new ConnectorDefinition(
                platform: 'tiktok',
                name: 'TikTok',
                channel: 'TikTok account',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('client_key', 'Client key')->required(),
                    Field::secret('client_secret', 'Client secret')->required(),
                    Field::toggle('audited', 'This app passed TikTok\'s audit')
                        ->help('Off: only "Only me" (private) posts are offered, which is all TikTok accepts from an unaudited app. Switch it on once TikTok approved the app for direct posting.'),
                ],
                scopes: [
                    'publish' => ['user.info.basic', 'video.publish', 'video.upload'],
                    'insights' => ['user.info.stats', 'video.list'],
                ],
                capabilities: ['publish', 'insights'],
                appReview: true,
                consoleUrl: 'https://developers.tiktok.com/apps',
                note: 'Content Posting API. Posts stay private until the app passes TikTok\'s audit. No inbox: comments can only be read through TikTok\'s Business API, which is a different app and sign-in.',
                // Everything the connector calls (creator info, direct post, status) runs on video.publish.
                // video.upload is the "send to the TikTok inbox as a draft" flow, which is not built: asked for, never needed.
                optionalScopes: ['video.upload'],
            ),
            new ConnectorDefinition(
                platform: 'x',
                name: 'X',
                channel: 'X account',
                auth: ConnectorDefinition::AUTH_OAUTH2_PKCE,
                credentialFields: [
                    Field::text('client_id', 'OAuth 2.0 client ID')->required(),
                    Field::secret('client_secret', 'OAuth 2.0 client secret')->required(),
                ],
                scopes: [
                    'publish' => ['tweet.read', 'tweet.write', 'users.read', 'media.write', 'offline.access'],
                    // Replies and mentions are read with the publish scopes; these add liking, hiding a reply, and direct messages.
                    'inbox' => ['like.write', 'tweet.moderate.write', 'dm.read', 'dm.write'],
                    'insights' => ['tweet.read'],
                ],
                consoleUrl: 'https://developer.x.com/en/portal/dashboard',
                note: 'What works depends on the API tier of the app: reading mentions and direct messages is not part of the free tier.',
                // Without media.write an account still connects, for text posts only.
                optionalScopes: ['media.write'],
            ),
            new ConnectorDefinition(
                platform: 'bluesky',
                name: 'Bluesky',
                channel: 'Account (handle)',
                auth: ConnectorDefinition::AUTH_CREDENTIALS,
                credentialFields: [
                    Field::url('service_url', 'Default service URL')->default('https://bsky.social')
                        ->help('The PDS used when a handle does not name its own.'),
                ],
                hasRedirectUrl: false,
                note: 'People connect with their handle and an app password, so no developer app is needed.',
            ),
            new ConnectorDefinition(
                platform: 'mastodon',
                name: 'Mastodon',
                channel: 'Account on any server',
                auth: ConnectorDefinition::AUTH_INSTANCE_OAUTH,
                credentialFields: [
                    Field::text('app_name', 'App name')->default('Zenister')
                        ->help('Shown on the server\'s authorization screen.'),
                    Field::url('website', 'App website'),
                ],
                scopes: [
                    'publish' => ['read:accounts', 'write:statuses', 'write:media'],
                    'inbox' => ['read:notifications', 'read:statuses', 'write:favourites'],
                    'insights' => ['read:statuses'],
                ],
                note: 'An app is registered automatically on each server the first time someone connects, so there are no credentials to enter.',
            ),
            new ConnectorDefinition(
                platform: 'telegram',
                name: 'Telegram',
                channel: 'Channel or group',
                auth: ConnectorDefinition::AUTH_BOT_CODE,
                credentialFields: [
                    Field::secret('bot_token', 'Bot token')->required()
                        ->help('From @BotFather. One bot is shared by every workspace.'),
                    Field::text('bot_username', 'Bot username')->required()
                        ->help('Without the @. Shown to people so they can add the bot as an admin.'),
                    Field::secret('webhook_secret', 'Webhook secret token')
                        ->help('Any random string. Sent by Telegram with each update.'),
                ],
                capabilities: ['publish', 'inbox'],
                hasRedirectUrl: false,
                hasWebhook: true,
                consoleUrl: 'https://t.me/BotFather',
                note: 'Inbox: replies to the bot and mentions of it in a connected group, through the webhook only. Comments in a channel\'s linked discussion group are not read.',
            ),
            new ConnectorDefinition(
                platform: 'pinterest',
                name: 'Pinterest',
                channel: 'Pinterest account',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('app_id', 'App ID')->required(),
                    Field::secret('app_secret', 'App secret key')->required(),
                ],
                scopes: [
                    'publish' => ['boards:read', 'boards:write', 'pins:read', 'pins:write', 'user_accounts:read'],
                    'insights' => ['pins:read', 'user_accounts:read'],
                ],
                capabilities: ['publish', 'insights'],
                appReview: true,
                consoleUrl: 'https://developers.pinterest.com/apps/',
                note: 'Pinterest has no comments API, so there is no inbox.',
            ),
            new ConnectorDefinition(
                platform: 'linkedin',
                name: 'LinkedIn',
                channel: 'Personal profile or Company Page',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('client_id', 'Client ID')->required(),
                    Field::secret('client_secret', 'Primary client secret')->required(),
                    Field::select('pages', 'Company Pages', ['on' => 'Ask for Company Page access', 'off' => 'Personal profiles only'])
                        ->default('on')
                        ->help('Choose "Personal profiles only" while the app does not have the Community Management API product: LinkedIn refuses the whole sign-in when an app asks for a permission it does not have.'),
                ],
                scopes: [
                    'publish' => ['openid', 'profile', 'w_member_social', 'w_organization_social', 'rw_organization_admin'],
                    'inbox' => ['r_organization_social', 'w_organization_social'],
                    'insights' => ['r_organization_social', 'rw_organization_admin'],
                ],
                appReview: true,
                consoleUrl: 'https://www.linkedin.com/developers/apps',
                note: 'Company Page features need the Community Management API product on the app. Inbox: comments on a Page\'s posts only; LinkedIn does not open the comments on a personal profile to apps.',
                // A member who grants no Page permissions still connects their own profile.
                optionalScopes: ['w_organization_social', 'rw_organization_admin'],
            ),
            new ConnectorDefinition(
                platform: 'youtube',
                name: 'YouTube',
                channel: 'YouTube channel',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('client_id', 'Google OAuth client ID')->required(),
                    Field::secret('client_secret', 'Google OAuth client secret')->required(),
                ],
                scopes: [
                    'publish' => [
                        'https://www.googleapis.com/auth/youtube.upload',
                        'https://www.googleapis.com/auth/youtube.readonly',
                    ],
                    'inbox' => ['https://www.googleapis.com/auth/youtube.force-ssl'],
                    'insights' => ['https://www.googleapis.com/auth/yt-analytics.readonly'],
                ],
                appReview: true,
                consoleUrl: 'https://console.cloud.google.com/apis/credentials',
                note: 'Use a Google client separate from sign-in and Google Business, so each is verified on its own.',
            ),
            new ConnectorDefinition(
                platform: 'google_business',
                name: 'Google Business',
                channel: 'Location',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('client_id', 'Google OAuth client ID')->required(),
                    Field::secret('client_secret', 'Google OAuth client secret')->required(),
                ],
                scopes: [
                    'publish' => ['https://www.googleapis.com/auth/business.manage'],
                    'inbox' => ['https://www.googleapis.com/auth/business.manage'],
                    'insights' => ['https://www.googleapis.com/auth/business.manage'],
                ],
                appReview: true,
                consoleUrl: 'https://console.cloud.google.com/apis/credentials',
                note: 'Google must approve the project for the Business Profile APIs before it works.',
            ),
            new ConnectorDefinition(
                platform: 'tumblr',
                name: 'Tumblr',
                channel: 'Blog',
                auth: ConnectorDefinition::AUTH_OAUTH2,
                credentialFields: [
                    Field::text('consumer_key', 'OAuth consumer key')->required(),
                    Field::secret('consumer_secret', 'OAuth consumer secret')->required(),
                ],
                scopes: [
                    'publish' => ['basic', 'write', 'offline_access'],
                ],
                capabilities: ['publish'],
                consoleUrl: 'https://www.tumblr.com/oauth/apps',
                note: 'No inbox: Tumblr\'s API lists the notes on a post but has no way to answer a reply.',
            ),
            new ConnectorDefinition(
                platform: 'wordpress',
                name: 'WordPress',
                channel: 'Site (self-hosted)',
                auth: ConnectorDefinition::AUTH_CREDENTIALS,
                // No fields: people paste an application password they made on their own site.
                // An app name and a callback URL come back with the "Authorize application" redirect.
                // Inbox: comments on the site's articles, with the same application password.
                capabilities: ['publish', 'inbox'],
                hasRedirectUrl: false,
                note: 'People create an application password on their own site and paste it in, so no developer app is needed.',
            ),
        ];
    }
}
