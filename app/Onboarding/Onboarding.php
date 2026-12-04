<?php

namespace App\Onboarding;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Models\Channel;
use App\Models\Post;
use App\Models\Team;
use App\Models\User;
use App\Models\UserOnboarding;
use App\Posts\ScheduleTime;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * The guided start a new person sees on Plan: connect a channel, write a
 * post. (The workspace is made at sign-up and renamed in Settings.) Every step can be skipped,
 * the place is remembered per user, and once finished it never comes back.
 *
 * Steps two and three are done by using the product (connecting a channel,
 * writing a post), so `state()` looks at what exists and moves on by itself.
 */
class Onboarding
{
    /**
     * Where the person is, after catching up with what they already did.
     *
     * @return array{step: string, finished: bool, workspace: array{name: string, slug: string, timezone: string}|null, timezones: list<string>}
     */
    public function state(User $user): array
    {
        $record = $this->record($user);
        $team = $user->currentTeam;

        if ($record->finished_at === null) {
            $this->catchUp($record, $user, $team);
        }

        $finished = $record->finished_at !== null;
        $atWorkspace = ! $finished && $record->step === OnboardingStep::Workspace;

        return [
            'step' => $record->step->value,
            'finished' => $finished,
            'workspace' => $team === null ? null : [
                'name' => $team->name,
                'slug' => $team->slug,
                'timezone' => ScheduleTime::zone($team),
            ],
            // The list is long; only sent while it is being chosen from.
            'timezones' => $atWorkspace ? DateTimeZone::listIdentifiers() : [],
        ];
    }

    /**
     * Step one: name the workspace and set its timezone, then move on.
     * Renaming gives the workspace a new address (slug); the caller sends
     * the person there.
     */
    public function saveWorkspace(User $user, Team $team, string $name, string $timezone): Team
    {
        $team = DB::transaction(function () use ($team, $name, $timezone) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            $oldName = $team->name;
            $oldTimezone = $team->timezone;

            $team->update(['name' => $name]);

            if ($oldTimezone !== $timezone) {
                $team->forceFill(['timezone' => $timezone])->save();
            }

            if ($team->name !== $oldName) {
                Audit::record('workspace.renamed', $team, ['from' => $oldName, 'to' => $team->name], team: $team, summary: $team->name);
            }

            if ($oldTimezone !== $timezone) {
                Audit::record('workspace.timezone_changed', $team, ['from' => $oldTimezone, 'to' => $timezone], team: $team, summary: $timezone);
            }

            return $team;
        });

        $record = $this->record($user);

        if ($record->finished_at === null && $record->step === OnboardingStep::Workspace) {
            $record->update(['step' => OnboardingStep::Channel]);
        }

        return $team;
    }

    /**
     * Skip the given step. Does nothing when the person is no longer on it
     * (a second click, another tab), so a step is never skipped unseen.
     */
    public function skip(User $user, OnboardingStep $step): void
    {
        $record = $this->record($user);

        if ($record->finished_at !== null || $record->step !== $step) {
            return;
        }

        if ($step === OnboardingStep::Done) {
            $this->finish($user);

            return;
        }

        $record->update(['step' => $step->next()]);
    }

    /**
     * Close the guide for good: "Skip setup" on any step, or "Done" on the last card.
     */
    public function finish(User $user): void
    {
        $record = $this->record($user);

        if ($record->finished_at === null) {
            $record->update(['step' => OnboardingStep::Done, 'finished_at' => now()]);
        }
    }

    /**
     * The person's row, made on first use.
     */
    public function record(User $user): UserOnboarding
    {
        return UserOnboarding::query()->firstOrCreate(['user_id' => $user->id]);
    }

    /**
     * Move past steps that are already done, or that this person cannot do
     * in this workspace (a viewer cannot rename it or write posts).
     */
    private function catchUp(UserOnboarding $record, User $user, ?Team $team): void
    {
        $step = $record->step;
        $finished = false;

        if ($team === null) {
            // Nothing to set up without a workspace; ask again when there is one.
            return;
        }

        // Naming the workspace is no longer a step: sign-up makes it, Settings renames it.
        // Rows saved before that still say `workspace`, so they move on here.
        if ($step === OnboardingStep::Workspace) {
            $step = OnboardingStep::Channel;
        }

        if ($step === OnboardingStep::Channel) {
            $connected = Channel::query()->where('team_id', $team->id)->connected()->exists();

            if ($connected || ! $user->hasTeamPermission($team, TeamPermission::ConnectChannels)) {
                $step = OnboardingStep::Post;
            }
        }

        if ($step === OnboardingStep::Post) {
            if (Post::query()->where('team_id', $team->id)->exists()) {
                // The first post is written: Plan shows it instead of the guide.
                $step = OnboardingStep::Done;
                $finished = true;
            } elseif (! $user->hasTeamPermission($team, TeamPermission::DraftPosts)) {
                $step = OnboardingStep::Done;
            }
        }

        if ($step !== $record->step || $finished) {
            $record->update([
                'step' => $step,
                'finished_at' => $finished ? now() : null,
            ]);
        }
    }
}
