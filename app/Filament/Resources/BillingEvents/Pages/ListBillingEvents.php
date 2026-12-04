<?php

namespace App\Filament\Resources\BillingEvents\Pages;

use App\Filament\Resources\BillingEvents\BillingEventResource;
use Filament\Resources\Pages\ListRecords;

class ListBillingEvents extends ListRecords
{
    protected static string $resource = BillingEventResource::class;

    protected ?string $subheading = 'Every webhook Stripe and CHIP sent, and what billing did with it. A failed event is tried again when the gateway repeats it, or from here.';
}
