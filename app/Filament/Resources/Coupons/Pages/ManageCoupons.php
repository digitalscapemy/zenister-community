<?php

namespace App\Filament\Resources\Coupons\Pages;

use App\Audit\Audit;
use App\Filament\Resources\Coupons\CouponResource;
use App\Models\Coupon;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCoupons extends ManageRecords
{
    protected static string $resource = CouponResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('New coupon')
                ->createAnother(false)
                ->mutateDataUsing(fn (array $data): array => CouponResource::normalise($data))
                ->using(function (array $data): Coupon {
                    $coupon = Coupon::query()->create($data);

                    Audit::admin('admin.coupon.created', $coupon, CouponResource::auditSnapshot($coupon), summary: $coupon->code);

                    return $coupon;
                }),
        ];
    }
}
