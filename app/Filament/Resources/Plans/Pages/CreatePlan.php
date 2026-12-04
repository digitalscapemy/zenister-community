<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Audit\Audit;
use App\Filament\Resources\Plans\PlanEntitlementsForm;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\Plan;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreatePlan extends CreateRecord
{
    protected static string $resource = PlanResource::class;

    public function mount(): void
    {
        parent::mount();

        // Start from "nothing included" rather than "everything unlimited".
        $this->form->fill([...PlanEntitlementsForm::toForm([]), 'status' => 'active', 'trial_days' => 0, 'tier' => 0, 'sort' => 0]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return PlanEntitlementsForm::fromForm($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            // Only one plan can be the default (unique index).
            if ($data['is_default'] ?? false) {
                Plan::query()->where('is_default', true)->update(['is_default' => false]);
            }

            return parent::handleRecordCreation($data);
        });
    }

    /**
     * Runs after the prices are saved too.
     */
    protected function afterCreate(): void
    {
        $plan = $this->getRecord();

        if ($plan instanceof Plan) {
            Audit::admin('admin.plan.created', $plan, PlanResource::auditSnapshot($plan), summary: $plan->name);
        }
    }
}
