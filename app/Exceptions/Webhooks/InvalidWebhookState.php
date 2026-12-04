<?php

namespace App\Exceptions\Webhooks;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The endpoint or delivery is not in a state that allows the action, for
 * example resending to an endpoint that is paused (409, `invalid_state`).
 * An expected outcome, not a bug: it is not reported.
 */
class InvalidWebhookState extends RuntimeException
{
    public function errorCode(): string
    {
        return 'invalid_state';
    }

    public function report(): void
    {
        //
    }

    public function render(Request $request): JsonResponse|RedirectResponse|Response
    {
        if (! $request->hasHeader('X-Inertia') && $request->expectsJson()) {
            return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode()], Response::HTTP_CONFLICT);
        }

        if ($request->isMethodSafe()) {
            return response($this->getMessage(), Response::HTTP_CONFLICT);
        }

        Inertia::flash('toast', ['type' => 'error', 'message' => $this->getMessage()]);

        return back()->withErrors(['webhook' => $this->getMessage()]);
    }
}
