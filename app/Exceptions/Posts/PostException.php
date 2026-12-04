<?php

namespace App\Exceptions\Posts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Something about a post cannot be done as asked. An expected outcome, not
 * a bug: it is not reported, and it renders as JSON for the composer's own
 * requests or as a redirect back with a toast for Inertia form posts.
 *
 * JSON body: `{ message, code, ...context() }`.
 */
abstract class PostException extends RuntimeException
{
    /**
     * Machine readable code, as listed in docs/API.md section 2.
     */
    abstract public function errorCode(): string;

    public function status(): int
    {
        return Response::HTTP_CONFLICT;
    }

    /**
     * Fields specific to this error, added to the JSON body.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [];
    }

    /**
     * Expected outcome; keep it out of the logs.
     */
    public function report(): void
    {
        //
    }

    public function render(Request $request): JsonResponse|RedirectResponse|Response
    {
        if (! $request->hasHeader('X-Inertia') && $request->expectsJson()) {
            return response()->json($this->toArray(), $this->status());
        }

        if ($request->isMethodSafe()) {
            return response($this->getMessage(), $this->status());
        }

        Inertia::flash('toast', ['type' => 'error', 'message' => $this->getMessage()]);

        return back()->withErrors(['post' => $this->getMessage()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->errorCode(),
            ...$this->context(),
        ];
    }
}
