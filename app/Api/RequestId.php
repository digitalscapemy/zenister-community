<?php

namespace App\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Every API response carries `Request-Id: req_…`, and an error repeats it
 * as `request_id` (docs/API.md section 1.1). Made once per request.
 */
final class RequestId
{
    private const ATTRIBUTE = 'api.request_id';

    public static function for(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);

        if (! is_string($id)) {
            $id = (string) PublicId::encode(PublicId::REQUEST, (string) Str::uuid7());

            $request->attributes->set(self::ATTRIBUTE, $id);
            // The audit log reads the request ID from here.
            $request->headers->set('X-Request-Id', $id);
        }

        return $id;
    }
}
