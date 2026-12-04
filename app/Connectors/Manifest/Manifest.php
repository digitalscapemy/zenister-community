<?php

namespace App\Connectors\Manifest;

use App\Connectors\ConnectorDefinition;
use App\Connectors\Inbox\InboxManifest;

/**
 * What a connector can do, as static data with no IO. See
 * docs/ARCHITECTURE.md section 4.2.
 *
 * The admin half (name, auth method, credential fields, scopes) is the
 * catalog's ConnectorDefinition; this adds what the product needs: the
 * connect form, post types with their limits, features and operating
 * defaults. Option schemas, inbox and metrics sections are added by the
 * phases that build them.
 */
final readonly class Manifest
{
    /** Refresh a token this long before it expires, unless the connector says otherwise. */
    public const DEFAULT_REFRESH_MARGIN = 900;

    /**
     * @param  list<ConnectField>  $connectFields  What the person types to connect.
     * @param  list<PostType>  $postTypes  What `Publisher` of this connector can publish TODAY.
     * @param  array<string, bool>  $features  firstComment, thread, deletePost, nativeIdempotency.
     * @param  array<string, int>  $ops  refreshMarginSeconds, dailyPostLimit, ... (admin overrides win).
     * @param  string|null  $connectHelp  One or two sentences shown above the connect form.
     * @param  string|null  $helpUrl  Where the platform explains the credential the form asks for.
     * @param  list<OptionField>  $options  Platform options of a post for a channel (`post_targets.options`).
     */
    public function __construct(
        public ConnectorDefinition $definition,
        public array $connectFields = [],
        public array $postTypes = [],
        public array $features = [],
        public array $ops = [],
        public ?string $connectHelp = null,
        public ?string $helpUrl = null,
        public array $options = [],
        /** What `InboxSource` of this connector reads and answers; null = no inbox. */
        public ?InboxManifest $inbox = null,
    ) {}

    public function platform(): string
    {
        return $this->definition->platform;
    }

    public function postType(string $key): ?PostType
    {
        foreach ($this->postTypes as $type) {
            if ($type->key === $key) {
                return $type;
            }
        }

        return null;
    }

    public function refreshMarginSeconds(): int
    {
        return $this->ops['refreshMarginSeconds'] ?? self::DEFAULT_REFRESH_MARGIN;
    }

    /**
     * The JSON sent to the frontend (and later `GET /api/v1/connectors`).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'platform' => $this->definition->platform,
            'name' => $this->definition->name,
            'channel' => $this->definition->channel,
            'auth' => $this->definition->auth,
            'capabilities' => $this->definition->capabilities,
            'connect_fields' => array_map(fn (ConnectField $field) => $field->toArray(), $this->connectFields),
            'connect_help' => $this->connectHelp,
            'help_url' => $this->helpUrl,
            'post_types' => array_map(fn (PostType $type) => $type->toArray(), $this->postTypes),
            'features' => $this->features,
            'options' => array_map(fn (OptionField $field) => $field->toArray(), $this->options),
            'inbox' => $this->inbox?->toArray(),
        ];
    }
}
