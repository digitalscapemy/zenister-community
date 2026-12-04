<?php

namespace App\Filament\Resources\EmailSuppressions\Pages;

use App\Audit\Audit;
use App\Enums\EmailSuppressionReason;
use App\Filament\Resources\EmailSuppressions\EmailSuppressionResource;
use App\Models\EmailSuppression;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageEmailSuppressions extends ManageRecords
{
    protected static string $resource = EmailSuppressionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add address')
                ->modalHeading('Suppress an address')
                ->modalSubmitActionLabel('Add')
                ->createAnother(false)
                ->using(function (array $data): EmailSuppression {
                    // An address already listed for a bounce or complaint keeps its reason.
                    $suppression = EmailSuppression::suppress(
                        (string) $data['email'],
                        EmailSuppressionReason::Manual,
                        EmailSuppression::SOURCE_ADMIN,
                    );

                    if (filled($data['expires_at'] ?? null) && $suppression->source === EmailSuppression::SOURCE_ADMIN) {
                        $suppression->update(['expires_at' => $data['expires_at']]);
                    }

                    Audit::admin('admin.email_suppression.added', $suppression, [
                        'email' => $suppression->email,
                        'reason' => $suppression->reason->value,
                        'expires_at' => $suppression->expires_at?->toIso8601String(),
                    ], summary: $suppression->email);

                    return $suppression;
                }),
        ];
    }
}
