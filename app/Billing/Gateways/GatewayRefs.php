<?php

namespace App\Billing\Gateways;

use Illuminate\Support\Facades\DB;

/**
 * Remembers what Zenister created at a gateway to mirror its own records
 * (a Stripe price for a plan price, a Stripe coupon for a coupon), per mode:
 * test and live objects are different objects with different ids.
 */
class GatewayRefs
{
    public function get(string $gateway, string $mode, string $kind, string $localKey): ?string
    {
        $id = DB::table('billing_gateway_refs')
            ->where(['gateway' => $gateway, 'mode' => $mode, 'kind' => $kind, 'local_key' => $localKey])
            ->value('remote_id');

        return is_string($id) ? $id : null;
    }

    public function put(string $gateway, string $mode, string $kind, string $localKey, string $remoteId): void
    {
        DB::table('billing_gateway_refs')->updateOrInsert(
            ['gateway' => $gateway, 'mode' => $mode, 'kind' => $kind, 'local_key' => $localKey],
            ['remote_id' => $remoteId, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /**
     * The local record a gateway id was created for.
     */
    public function localKey(string $gateway, string $mode, string $kind, string $remoteId): ?string
    {
        $key = DB::table('billing_gateway_refs')
            ->where(['gateway' => $gateway, 'mode' => $mode, 'kind' => $kind, 'remote_id' => $remoteId])
            ->value('local_key');

        return is_string($key) ? $key : null;
    }
}
