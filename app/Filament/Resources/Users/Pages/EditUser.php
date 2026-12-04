<?php

namespace App\Filament\Resources\Users\Pages;

use App\Audit\Audit;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        $user = $this->getRecord();

        if (! $user instanceof User) {
            return;
        }

        $changes = [];

        foreach (['name', 'email'] as $field) {
            if ($user->wasChanged($field)) {
                $changes[$field] = ['from' => $user->getPrevious()[$field] ?? null, 'to' => $user->getAttribute($field)];
            }
        }

        if ($changes !== []) {
            Audit::admin('admin.user.updated', $user, $changes, summary: $user->email);
        }
    }
}
