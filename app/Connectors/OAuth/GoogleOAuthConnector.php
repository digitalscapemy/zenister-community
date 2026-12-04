<?php

namespace App\Connectors\OAuth;

use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\PlatformHttp;

/**
 * Google's OAuth 2 endpoints, shared by YouTube and Google Business.
 */
abstract class GoogleOAuthConnector extends OAuth2Connector
{
    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return 'https://oauth2.googleapis.com/token';
    }

    protected function authorizeParams(ConnectAttempt $attempt): array
    {
        // offline + consent: Google only returns a refresh token on a fresh consent.
        return [
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
        ];
    }

    public function revoke(ChannelContext $ctx): void
    {
        $url = 'https://oauth2.googleapis.com/revoke';
        $token = $ctx->tokens->refreshToken ?? $this->accessToken($ctx);

        PlatformHttp::send($this->label(), fn () => $this->http($url)->asForm()->post($url, ['token' => $token]));
    }
}
