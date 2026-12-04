<?php

namespace App\Inbox;

use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\InboxWebhooks;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Models\Channel;

/**
 * Which connectors have an inbox, and what a given channel may use of it.
 *
 * A platform has an inbox when its connector implements InboxSource. A
 * channel may use a kind of conversation when a superadmin has the inbox
 * switched on for the platform and the channel was granted the scopes that
 * kind needs. A channel connected before the inbox existed (or without
 * allowing everything) is not an error: it is reported as "reconnect to
 * enable inbox".
 */
class InboxSources
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ConnectorApps $apps,
        private ConnectorCatalog $catalog,
    ) {}

    /**
     * Every platform whose connector can read an inbox, switched on or not.
     *
     * @return list<string>
     */
    public function platforms(): array
    {
        return array_values(array_filter(
            $this->registry->platforms(),
            fn (string $platform) => $this->registry->has($platform) && $this->registry->get($platform) instanceof InboxSource,
        ));
    }

    /**
     * Platforms whose inbox is switched on in /admin.
     *
     * @return list<string>
     */
    public function enabledPlatforms(): array
    {
        return array_values(array_filter($this->platforms(), fn (string $platform) => $this->apps->allows($platform, 'inbox')));
    }

    /**
     * The platform's inbox, or null when it has none or a superadmin
     * switched it off.
     */
    public function source(string $platform): ?InboxSource
    {
        if (! $this->registry->has($platform) || ! $this->apps->allows($platform, 'inbox')) {
            return null;
        }

        $connector = $this->registry->get($platform);

        return $connector instanceof InboxSource ? $connector : null;
    }

    public function webhooks(string $platform): ?InboxWebhooks
    {
        $source = $this->source($platform);

        return $source instanceof InboxWebhooks ? $source : null;
    }

    /**
     * What the platform's connector declares, whether or not it is switched on.
     */
    public function manifest(string $platform): ?InboxManifest
    {
        if (! $this->registry->has($platform)) {
            return null;
        }

        $connector = $this->registry->get($platform);

        return $connector instanceof InboxSource ? $connector->inboxManifest() : null;
    }

    /**
     * Whether this channel has an inbox at all: its platform has one that
     * is switched on, and it is the kind of channel the inbox is for (a
     * LinkedIn Page, not a profile).
     */
    public function appliesTo(Channel $channel): bool
    {
        return $this->source($channel->platform) !== null
            && $this->manifest($channel->platform)?->appliesTo($channel->kind) === true;
    }

    /**
     * Whether the workspace's plan offers the channel's platform. When it
     * does not, the channel's inbox is not pulled: nothing is recorded as
     * a failure, and pulling starts again once the plan includes it.
     */
    public function inPlan(Channel $channel): bool
    {
        return $this->registry->inPlan($channel->team, $channel->platform);
    }

    /**
     * The kinds of conversation this channel can read right now.
     *
     * @return list<InboxKind>
     */
    public function kindsFor(Channel $channel): array
    {
        $manifest = $this->appliesTo($channel) ? $this->manifest($channel->platform) : null;

        if ($manifest === null) {
            return [];
        }

        return array_values(array_filter($manifest->kinds(), fn (InboxKind $kind) => $this->missingScopes($channel, $kind) === []));
    }

    /**
     * Scopes the channel still needs for a kind. Empty also when the
     * platform never told which scopes it granted: then nothing is assumed
     * and the first pull finds out.
     *
     * @return list<string>
     */
    public function missingScopes(Channel $channel, InboxKind $kind): array
    {
        $manifest = $this->manifest($channel->platform);

        if ($manifest === null || ! $manifest->has($kind)) {
            return [];
        }

        $needed = $manifest->scopes[$kind->value] ?? ($this->catalog->get($channel->platform)->scopes['inbox'] ?? []);
        $granted = $channel->scopes ?? [];

        if ($needed === [] || $granted === []) {
            return [];
        }

        return array_values(array_diff($needed, $granted));
    }

    /**
     * Whether the channel has to be connected again before its inbox works
     * at all: none of the kinds the platform offers can be read with what
     * the channel was given. A channel that reads some kinds (a Facebook Page
     * with comments but no Messenger permission, which a Pages-only Meta app
     * cannot even grant) is not asked to reconnect: reconnecting would give
     * it nothing more, so the warning would never go away.
     */
    public function needsReconnect(Channel $channel): bool
    {
        $manifest = $this->appliesTo($channel) ? $this->manifest($channel->platform) : null;

        if ($manifest === null || $manifest->kinds() === []) {
            return false;
        }

        return $this->kindsFor($channel) === [];
    }
}
