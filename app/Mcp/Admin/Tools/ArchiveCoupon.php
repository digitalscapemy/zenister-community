<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Filament\Resources\Coupons\CouponResource;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use App\Models\Coupon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/**
 * Setting a coupon's status to archived, as /admin's coupon form does, with
 * the same `admin.coupon.updated` audit entry.
 */
#[IsIdempotent]
class ArchiveCoupon extends AdminTool
{
    protected string $name = 'archive_coupon';

    protected string $title = 'Archive coupon';

    protected string $description = 'Stop a coupon from being entered any more. Subscriptions that already have it keep it. Give the code or the coupon id.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'coupon' => $schema->string()->description('The code or the coupon id.')->required(),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate(['coupon' => ['required', 'string', 'max:64']]);

        $coupon = Coupon::findByCode($input['coupon']) ?? (Str::isUuid($input['coupon']) ? Coupon::query()->find(strtolower($input['coupon'])) : null)
            ?? throw new ToolError('not_found', 'No coupon with that code or id. list_coupons lists them.', 404);

        if ($coupon->status === 'archived') {
            return $this->ok("{$coupon->code} is already archived.", ListCoupons::present($coupon));
        }

        $before = CouponResource::auditSnapshot($coupon);
        $coupon->update(['status' => 'archived']);
        $changes = Audit::diff($before, CouponResource::auditSnapshot($coupon));

        if ($changes !== []) {
            Audit::admin('admin.coupon.updated', $coupon, $changes, summary: $coupon->code, by: $context->user);
        }

        return $this->ok("{$coupon->code} archived.", ListCoupons::present($coupon));
    }
}
