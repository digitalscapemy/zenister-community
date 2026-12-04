<?php

namespace App\Filament\Resources\AuditLogs\Pages;

use App\Filament\Resources\AuditLogs\AuditLogResource;
use Filament\Resources\Pages\ListRecords;

class ListAuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;

    protected ?string $subheading = 'Everything superadmins change here, plus workspace membership, sign-in and account-security events. Entries cannot be edited or removed.';
}
