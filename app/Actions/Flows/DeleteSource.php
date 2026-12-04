<?php

namespace App\Actions\Flows;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Flows\TriggerType;
use App\Models\Flow;
use App\Models\Source;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Stop following a feed. Refused while a flow still listens to it.
 */
class DeleteSource
{
    /**
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Source $source): void
    {
        if (! $actor->hasTeamPermission($source->team, TeamPermission::ManageFlows)) {
            throw new AuthorizationException('You are not allowed to manage feeds in this workspace.');
        }

        $users = self::usedBy($source);

        if ($users !== []) {
            throw ValidationException::withMessages([
                'source' => 'This feed is used by '.implode(', ', array_map(fn (Flow $flow) => "\"{$flow->name}\"", $users)).'. Change or delete '.(count($users) === 1 ? 'that flow' : 'those flows').' first.',
            ]);
        }

        $source->delete();

        Audit::record('source.deleted', $source, ['url' => $source->url], $source->team, $source->title, $actor);
    }

    /**
     * The flows that listen to a feed.
     *
     * @return list<Flow>
     */
    public static function usedBy(Source $source): array
    {
        return array_values(Flow::query()
            ->where('team_id', $source->team_id)
            ->where('trigger_type', TriggerType::SourceItemFound->value)
            ->get()
            ->filter(fn (Flow $flow) => ($flow->trigger_config['source_id'] ?? null) === $source->id)
            ->all());
    }
}
