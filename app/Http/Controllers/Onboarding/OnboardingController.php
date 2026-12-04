<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Onboarding\Onboarding;
use App\Onboarding\OnboardingStep;
use App\Rules\TeamName;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The guided start on Plan, as JSON for `features/onboarding`. Every
 * answer is the person's state after the change.
 */
class OnboardingController extends Controller
{
    public function __construct(private Onboarding $onboarding) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->onboarding->state($request->user()));
    }

    /**
     * Step one: the workspace's name and timezone.
     */
    public function workspace(Request $request): JsonResponse
    {
        $user = $request->user();
        $team = $user->currentTeam;

        abort_if($team === null || ! $user->hasTeamPermission($team, TeamPermission::UpdateTeam), 403);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:255', new TeamName],
            'timezone' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
        ]);

        $this->onboarding->saveWorkspace($user, $team, $input['name'], $input['timezone']);

        // The workspace may have a new slug now; state() must read the saved one.
        $user->unsetRelation('currentTeam');

        return response()->json($this->onboarding->state($user));
    }

    public function skip(Request $request): JsonResponse
    {
        $input = $request->validate([
            'step' => ['required', Rule::enum(OnboardingStep::class)],
        ]);

        $this->onboarding->skip($request->user(), OnboardingStep::from($input['step']));

        return response()->json($this->onboarding->state($request->user()));
    }

    public function finish(Request $request): JsonResponse
    {
        $this->onboarding->finish($request->user());

        return response()->json($this->onboarding->state($request->user()));
    }
}
