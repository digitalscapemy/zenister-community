<?php

namespace App\Mcp\Admin\Tools;

use App\Mcp\Admin\AdminMcpContext;
use App\Models\Coupon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListCoupons extends AdminTool
{
    protected string $name = 'list_coupons';

    protected string $title = 'List coupons';

    protected string $description = 'Discount codes, newest first: code, what it takes off and for how long, how often it was used of its limit, which plans it is for, when it is valid, and whether it is active or archived.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['active', 'archived']),
            'q' => $schema->string()->description('Part of the code or the name.'),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'in:active,archived'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $q = trim((string) ($input['q'] ?? ''));

        $query = Coupon::query()
            ->when(filled($input['status'] ?? null), fn ($query) => $query->where('status', $input['status']))
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('code', 'like', '%'.addcslashes(strtoupper($q), '%_\\').'%')
                ->orWhere('name', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->latest('created_at');

        $page = self::page($query, $request, fn (Coupon $coupon): array => self::present($coupon));

        return $this->ok(count($page['data']).' coupon(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Coupon $coupon): array
    {
        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'name' => $coupon->name,
            'discount' => $coupon->describe(),
            'percent_off' => $coupon->percent_off === null ? null : (float) $coupon->percent_off,
            'amount_off_minor' => $coupon->amount_off_minor,
            'currency' => $coupon->currency,
            'duration' => $coupon->duration,
            'duration_months' => $coupon->duration_months,
            'times_redeemed' => (int) $coupon->times_redeemed,
            'max_redemptions' => $coupon->max_redemptions,
            'plan_ids' => $coupon->plan_ids,
            'starts_at' => self::iso($coupon->starts_at),
            'expires_at' => self::iso($coupon->expires_at),
            'status' => $coupon->status,
        ];
    }
}
