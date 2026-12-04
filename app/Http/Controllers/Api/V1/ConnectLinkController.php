<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Links\ConnectLinks;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Models\Channel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * E11 · `POST /connect_links` (docs/API.md section 4.3): a short-lived
 * signed address where a person connects a platform to the workspace, or
 * reconnects a channel.
 *
 * The link is not a credential and has nothing of the key in it. Whoever
 * opens it signs in to Zenister as themselves and must be a member of the
 * workspace whose role may connect channels; then they go through the
 * same start as on the Channels screen (App\Api\Links\ConnectLinks).
 */
class ConnectLinkController extends ApiController
{
    public function store(Request $request, ConnectLinks $links): JsonResponse
    {
        $body = Input::body($request, ['platform' => true, 'reconnect_channel_id' => true, 'expires_in_minutes' => true]);

        $minutes = ConnectLinks::minutes();

        $input = Validator::make($body, [
            'platform' => ['required_without:reconnect_channel_id', 'nullable', 'string', 'max:40'],
            'reconnect_channel_id' => ['sometimes', 'nullable', 'string'],
            'expires_in_minutes' => ['sometimes', 'integer', "min:{$minutes['min']}", "max:{$minutes['max']}"],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('make a connect link: channels are real');

        $reconnect = null;

        if (isset($input['reconnect_channel_id'])) {
            $reconnect = Channel::query()
                ->where('team_id', $context->team->id)
                ->connected()
                ->find(PublicId::uuid(PublicId::CHANNEL, $input['reconnect_channel_id']) ?? '')
                ?? throw Problem::invalid('reconnect_channel_id', 'unknown_reference', 'No channel with this ID exists in this workspace.');
        }

        $platform = $input['platform'] ?? ($reconnect === null ? '' : $reconnect->platform);

        if (! $links->knows($platform)) {
            throw Problem::invalid('platform', 'invalid_value', 'This is not a platform Zenister connects to.');
        }

        if ($reconnect !== null && $reconnect->platform !== $platform) {
            throw Problem::invalid('platform', 'invalid_value', "The channel to reconnect is on {$reconnect->platform}, not on {$platform}.");
        }

        $link = $links->create($context->team, $platform, $reconnect, isset($input['expires_in_minutes']) ? (int) $input['expires_in_minutes'] : null);

        return response()->json([
            'url' => $link['url'],
            'platform' => $link['platform'],
            'reconnect_channel_id' => PublicId::encode(PublicId::CHANNEL, $reconnect?->id),
            // Opening the link asks for a Zenister sign-in: it grants nothing by itself.
            'requires_sign_in' => true,
            'expires_at' => ApiTime::format($link['expires_at']),
            'created_at' => ApiTime::format(now()),
        ], 201);
    }
}
