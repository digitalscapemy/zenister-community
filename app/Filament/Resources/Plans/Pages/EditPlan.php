<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Audit\Audit;
use App\Filament\Resources\Plans\PlanEntitlementsForm;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\Plan;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditPlan extends EditRecord
{
    protected static string $resource = PlanResource::class;

    /** @var array<string, mixed> The plan as it was before this save, for the audit log. */
    private array $auditBefore = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(fn (Plan $record) => Audit::admin('admin.plan.deleted', $record, ['key' => $record->key], summary: $record->name)),
        ];
    }

    /**
     * Runs after validation, before the plan and its prices are written.
     */
    protected function beforeSave(): void
    {
        $plan = $this->getRecord();

        $this->auditBefore = $plan instanceof Plan ? PlanResource::auditSnapshot($plan) : [];
    }

    protected function afterSave(): void
    {
        $plan = $this->getRecord();

        if (! $plan instanceof Plan) {
            return;
        }

        $changes = Audit::diff($this->auditBefore, PlanResource::auditSnapshot($plan));

        if ($changes !== []) {
            Audit::admin('admin.plan.updated', $plan, $changes, summary: $plan->name);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, ...PlanEntitlementsForm::toForm((array) ($data['entitlements'] ?? []))];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();

        return PlanEntitlementsForm::fromForm($data, $record instanceof Plan ? $record->entitlements : []);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            // Only one plan can be the default (unique index).
            if ($data['is_default'] ?? false) {
                Plan::query()->whereKeyNot($record->getKey())->where('is_default', true)->update(['is_default' => false]);
            }

            return parent::handleRecordUpdate($record, $data);
        });
    }
}
