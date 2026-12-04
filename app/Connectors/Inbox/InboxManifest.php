<?php

namespace App\Connectors\Inbox;

/**
 * The inbox half of a connector's manifest: which kinds of conversation the
 * platform has and what may be done in each. Static, no IO. See
 * docs/ARCHITECTURE.md section 4.2 (`inbox`).
 */
final readonly class InboxManifest
{
    public const REPLY = 'reply';

    public const LIKE = 'like';

    public const HIDE = 'hide';

    public const DELETE = 'delete';

    /**
     * @param  array<string, list<string>>  $kinds  InboxKind value => actions (reply, like, hide, delete).
     * @param  bool  $webhook  The platform pushes new items to Zenister.
     * @param  bool  $polling  New items can be asked for (false = they only ever arrive by webhook).
     * @param  int  $pollSeconds  How often a channel is asked.
     * @param  array<string, list<string>>  $scopes  InboxKind value => scopes the channel needs for it. A kind not listed needs every inbox scope of the catalog.
     * @param  array<string, int>  $replyWindows  InboxKind value => seconds after the last inbound message during which a reply is accepted.
     * @param  array<string, int>  $replyMax  InboxKind value => longest reply, in characters.
     * @param  list<string>  $channelKinds  The kinds of channel (`channels.kind`: page, profile, ...) that have this inbox. Empty = every channel of the platform.
     */
    public function __construct(
        public array $kinds,
        public bool $webhook = false,
        public bool $polling = true,
        public int $pollSeconds = 300,
        public array $scopes = [],
        public array $replyWindows = [],
        public array $replyMax = [],
        public array $channelKinds = [],
    ) {}

    /**
     * @return list<InboxKind>
     */
    public function kinds(): array
    {
        $kinds = [];

        foreach (array_keys($this->kinds) as $kind) {
            $case = InboxKind::tryFrom($kind);

            if ($case !== null) {
                $kinds[] = $case;
            }
        }

        return $kinds;
    }

    public function has(InboxKind $kind): bool
    {
        return isset($this->kinds[$kind->value]);
    }

    /**
     * @return list<string>
     */
    public function actions(InboxKind $kind): array
    {
        return $this->kinds[$kind->value] ?? [];
    }

    public function allows(InboxKind $kind, string $action): bool
    {
        return in_array($action, $this->actions($kind), true);
    }

    /**
     * Whether a channel of this kind (`channels.kind`) has an inbox at all.
     * A LinkedIn profile has none; a LinkedIn Page does.
     */
    public function appliesTo(?string $channelKind): bool
    {
        return $this->channelKinds === [] || in_array($channelKind, $this->channelKinds, true);
    }

    public function replyWindow(InboxKind $kind): ?int
    {
        return $this->replyWindows[$kind->value] ?? null;
    }

    public function replyMax(InboxKind $kind): ?int
    {
        return $this->replyMax[$kind->value] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kinds' => $this->kinds,
            'webhook' => $this->webhook,
            'polling' => $this->polling,
            'reply_windows' => $this->replyWindows,
            'reply_max' => $this->replyMax,
        ];
    }
}
