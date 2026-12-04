<?php

namespace App\Webhooks;

use App\Enums\TeamPermission;
use App\Models\Channel;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The checks every way of changing an endpoint shares (the settings page
 * today, the REST API later): who may, and what an address, an event list
 * and a channel filter must look like.
 */
final class WebhookInput
{
    public const MAX_URL_LENGTH = 1000;

    public const MAX_DESCRIPTION_LENGTH = 200;

    /**
     * Only members who may manage webhooks in this workspace (owners and admins).
     *
     * @throws AuthorizationException
     */
    public static function authorize(User $actor, Team $team): void
    {
        if (! $actor->hasTeamPermission($team, TeamPermission::ManageWebhooks)) {
            throw new AuthorizationException('You are not allowed to manage webhooks in this workspace.');
        }
    }

    /**
     * A public https address that this workspace does not use yet in the
     * same mode: one address may be a live and a test endpoint.
     *
     * @throws ValidationException
     */
    public static function url(mixed $url, Team $team, ?string $exceptEndpointId = null, bool $livemode = true): string
    {
        $url = is_string($url) ? trim($url) : '';

        if ($url === '') {
            throw ValidationException::withMessages(['url' => 'Enter the address events should be sent to.']);
        }

        if (strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f-\xff]/', $url) === 1) {
            throw ValidationException::withMessages(['url' => 'Enter a plain web address without spaces, at most '.self::MAX_URL_LENGTH.' characters.']);
        }

        try {
            // https only, a public host, no credentials, the standard port. Checked again on every send.
            SafeHttp::inspect($url);
        } catch (UnsafeUrlException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        if (parse_url($url, PHP_URL_FRAGMENT) !== null) {
            throw ValidationException::withMessages(['url' => 'The address must not contain a # part.']);
        }

        $taken = WebhookEndpoint::query()
            ->where('team_id', $team->id)
            ->where('url', $url)
            ->where('livemode', $livemode)
            ->when($exceptEndpointId !== null, fn ($query) => $query->whereKeyNot($exceptEndpointId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['url' => 'This workspace already sends events to that address.']);
        }

        return $url;
    }

    /**
     * Event names of docs/API.md section 5.2, or `*` for all of them.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function events(mixed $events): array
    {
        $events = is_array($events) ? array_values(array_unique(array_filter($events, 'is_string'))) : [];

        if ($events === []) {
            throw ValidationException::withMessages(['events' => 'Pick at least one event.']);
        }

        if (in_array(WebhookEventType::ALL, $events, true)) {
            return [WebhookEventType::ALL];
        }

        $unknown = array_diff($events, WebhookEventType::subscribable());

        if ($unknown !== []) {
            throw ValidationException::withMessages(['events' => 'Unknown event: '.Str::limit((string) reset($unknown), 60).'.']);
        }

        // Kept in the order of the catalogue, whatever order they arrived in.
        return array_values(array_intersect(WebhookEventType::subscribable(), $events));
    }

    public static function description(mixed $description): ?string
    {
        $description = is_string($description) ? trim($description) : '';

        if (mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            throw ValidationException::withMessages(['description' => 'Keep the description under '.self::MAX_DESCRIPTION_LENGTH.' characters.']);
        }

        return $description === '' ? null : $description;
    }

    /**
     * Live (the default) or test. Decided when the endpoint is made and
     * never changed after: what an address receives must not switch from
     * real events to simulated ones under it.
     *
     * @throws ValidationException
     */
    public static function livemode(mixed $livemode): bool
    {
        return match (true) {
            $livemode === null, $livemode === '' => true,
            is_bool($livemode) => $livemode,
            in_array($livemode, [1, '1', 'true', 'live'], true) => true,
            in_array($livemode, [0, '0', 'false', 'test'], true) => false,
            default => throw ValidationException::withMessages(['livemode' => 'An endpoint is either live or test.']),
        };
    }

    /**
     * Channels of this workspace to limit the endpoint to. Null or empty =
     * every channel.
     *
     * @return list<string>|null
     *
     * @throws ValidationException
     */
    public static function channelIds(mixed $channelIds, Team $team): ?array
    {
        if (! is_array($channelIds) || $channelIds === []) {
            return null;
        }

        $ids = array_values(array_unique(array_filter($channelIds, fn ($id) => is_string($id) && Str::isUuid($id))));

        $found = Channel::query()->where('team_id', $team->id)->whereIn('id', $ids)->pluck('id')->all();

        if ($ids === [] || count($found) !== count($channelIds)) {
            throw ValidationException::withMessages(['channel_ids' => 'One of those channels is not in this workspace.']);
        }

        return array_values($found);
    }
}
