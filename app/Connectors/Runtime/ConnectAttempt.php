<?php

namespace App\Connectors\Runtime;

/**
 * One try at connecting a channel, as the connector sees it. The engine
 * keeps `state` and `pending` on the server between start and finish.
 */
final readonly class ConnectAttempt
{
    /**
     * @param  string  $redirectUri  The fixed callback URL: /connect/{platform}/callback.
     * @param  string  $state  Random, bound to the session, workspace and user.
     * @param  list<string>  $scopes  Scopes to ask for (capabilities the admin switched on).
     * @param  array<string, mixed>  $input  What the person typed, already validated with `AuthFlow::inputRules()`.
     * @param  array<string, mixed>  $pending  What `AuthFlow::start()` asked to keep (PKCE verifier, code hash).
     */
    public function __construct(
        public string $platform,
        public AppCredentials $app,
        public string $redirectUri,
        public string $state,
        public array $scopes = [],
        public array $input = [],
        public array $pending = [],
    ) {}

    /**
     * @param  array<string, mixed>  $pending
     */
    public function withPending(array $pending): self
    {
        return new self($this->platform, $this->app, $this->redirectUri, $this->state, $this->scopes, $this->input, $pending);
    }
}
