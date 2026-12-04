<?php

namespace App\Flows\Steps;

use App\Enums\TeamRole;
use App\Flows\TriggerContext;
use App\Models\User;
use App\Notifications\Flows\FlowMessageNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * "Notify people" of the workspace: in the app (a database notification),
 * by email through the app's mailer, or both. Who: the member who made the
 * flow, the owners and admins, or everyone.
 */
class NotifyStep implements Step
{
    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        return null;
    }

    public function run(StepInput $input): array
    {
        $people = $this->people($input);

        if ($people->isEmpty()) {
            throw new StepFailed('nobody', 'There was nobody to notify: the member who made this flow has left the workspace.');
        }

        $message = $input->render('message');

        if ($message === '') {
            throw new StepFailed('empty_text', 'The message was empty: every variable in it was empty.');
        }

        $via = [];

        foreach ((array) ($input->config['channels'] ?? ['in_app']) as $channel) {
            $via[] = $channel === 'email' ? 'mail' : 'database';
        }

        Notification::send($people, new FlowMessageNotification(
            $input->flow,
            $message,
            array_values(array_unique($via)),
            $input->context->summary,
            $input->context->ref('post_id'),
        ));

        return ['notified' => $people->count()];
    }

    /**
     * @return Collection<int, User>
     */
    private function people(StepInput $input): Collection
    {
        $audience = $input->config['audience'] ?? 'creator';

        return User::query()
            ->whereHas('teamMemberships', fn ($query) => $query
                ->where('team_id', $input->team->id)
                ->when($audience === 'admins', fn ($query) => $query->whereIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])))
            ->when($audience === 'creator', fn ($query) => $query->whereKey($input->flow->created_by))
            ->get();
    }
}
