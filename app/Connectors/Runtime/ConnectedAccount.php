<?php

namespace App\Connectors\Runtime;

/**
 * One account a finished connect flow gives access to. A flow can return
 * several (Pages, blogs, locations); each becomes a channel.
 */
final readonly class ConnectedAccount
{
    /**
     * @param  string  $kind  page | profile | business | channel | group | blog | location
     * @param  list<string>  $scopes  Scopes the platform really granted; empty when it does not say.
     */
    public function __construct(
        public ChannelProfile $profile,
        public TokenSet $tokens,
        public string $kind = 'profile',
        public array $scopes = [],
    ) {}
}
