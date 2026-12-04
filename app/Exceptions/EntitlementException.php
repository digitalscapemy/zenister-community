<?php

namespace App\Exceptions;

use App\Billing\UpgradeUrl;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A plan does not allow what was attempted. An expected outcome, not a bug:
 * it is not reported, and it renders as a 402 that names what ran out and
 * links to where the plan is changed.
 */
abstract class EntitlementException extends RuntimeException
{
    public const STATUS = Response::HTTP_PAYMENT_REQUIRED;

    /** The workspace whose plan said no, when whoever threw this knew it. */
    private ?Team $team = null;

    /**
     * Machine readable code, as listed in the API error catalogue.
     */
    abstract public function code(): string;

    /**
     * Short human readable title for the error.
     */
    abstract public function title(): string;

    /**
     * Fields specific to this error, added to the JSON body.
     *
     * @return array<string, mixed>
     */
    abstract public function context(): array;

    /**
     * Say which workspace this is about, so the answer can link to its plans.
     */
    public function forTeam(Team $team): static
    {
        $this->team = $team;

        return $this;
    }

    /**
     * Where the plan is changed: the workspace's Plan and billing screen.
     * The workspace is the one given with forTeam(), else the one the
     * request is about. Null when neither is known (a job, a command).
     */
    public function upgradeUrl(): ?string
    {
        return $this->team !== null ? UpgradeUrl::for($this->team) : UpgradeUrl::current();
    }

    /**
     * Expected outcome; keep it out of the logs.
     */
    public function report(): void
    {
        //
    }

    /**
     * Render the exception as an HTTP response.
     *
     * JSON clients get a problem document. Inertia form submissions go back
     * to where they came from with an error toast that links to the plans
     * and an `entitlement` validation error, so the page can show the limit
     * inline.
     */
    public function render(Request $request): JsonResponse|RedirectResponse|Response
    {
        if (! $request->hasHeader('X-Inertia') && $request->expectsJson()) {
            return response()->json($this->toArray(), self::STATUS, ['Content-Type' => 'application/problem+json']);
        }

        if ($request->isMethodSafe()) {
            return response($this->getMessage(), self::STATUS);
        }

        $url = $this->upgradeUrl();

        Inertia::flash('toast', [
            'type' => 'error',
            'message' => $this->getMessage(),
            ...($url === null ? [] : ['action' => ['label' => 'See plans', 'url' => $url]]),
        ]);

        return back()->withErrors(['entitlement' => $this->getMessage()]);
    }

    /**
     * The problem document for API and MCP clients.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => 'https://zenister.ai/problems/'.$this->code(),
            'title' => $this->title(),
            'status' => self::STATUS,
            'detail' => $this->getMessage(),
            'code' => $this->code(),
            ...$this->context(),
            'upgrade_url' => $this->upgradeUrl(),
        ];
    }
}
