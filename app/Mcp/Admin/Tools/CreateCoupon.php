<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Filament\Resources\Coupons\CouponResource;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use App\Models\Coupon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

/**
 * "New coupon" of /admin (ManageCoupons), with the rules of its form
 * (CouponResource::form) and the same normalising and audit entry.
 */
class CreateCoupon extends AdminTool
{
    protected string $name = 'create_coupon';

    protected string $title = 'Create coupon';

    protected string $description = 'Make a discount code. Either percent_off, or amount_off_minor with a currency. Duration: "once" (first invoice), "repeating" with duration_months, or "forever". Codes are stored upper case and must be new. What a coupon takes off cannot be changed once it was used: archive it and make a new one. The code works as soon as it is made, so confirm the details with the user first.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('What people type: letters, numbers, dashes, underscores. Up to 64.')->required(),
            'name' => $schema->string()->description('For your own reference; shown on Stripe invoices.')->required(),
            'percent_off' => $schema->number()->description('0.01 to 100.'),
            'amount_off_minor' => $schema->integer()->description('A fixed amount in sen / cents: 1000 = 10.00. Needs currency.'),
            'currency' => $schema->string()->enum($this->currencies()),
            'duration' => $schema->string()->enum([Coupon::ONCE, Coupon::REPEATING, Coupon::FOREVER])->description('Default "once".'),
            'duration_months' => $schema->integer()->description('1 to 120, with duration "repeating".'),
            'max_redemptions' => $schema->integer()->description('How many workspaces may use it. Leave out for unlimited.'),
            'plans' => $schema->array()->items($schema->string())->description('Plan keys or ids it is for. Leave out for every plan.'),
            'starts_at' => $schema->string()->description('Valid from, ISO 8601.'),
            'expires_at' => $schema->string()->description('Valid until, ISO 8601.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:255'],
            'percent_off' => ['nullable', 'numeric', 'min:0.01', 'max:100', 'required_without:amount_off_minor', 'prohibits:amount_off_minor'],
            'amount_off_minor' => ['nullable', 'integer', 'min:1', 'required_without:percent_off'],
            'currency' => ['nullable', 'string', Rule::in($this->currencies()), 'required_with:amount_off_minor'],
            'duration' => ['sometimes', 'nullable', 'string', Rule::in([Coupon::ONCE, Coupon::REPEATING, Coupon::FOREVER])],
            'duration_months' => ['nullable', 'integer', 'min:1', 'max:120', 'required_if:duration,'.Coupon::REPEATING],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'plans' => ['sometimes', 'nullable', 'array', 'max:50'],
            'plans.*' => ['string', 'max:64'],
            'starts_at' => ['sometimes', 'nullable', 'string', 'max:40'],
            'expires_at' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $code = Coupon::normalise($input['code']);

        if (Coupon::query()->where('code', $code)->exists()) {
            throw new ToolError('validation_failed', 'This code is already used by another coupon.', 422, ['errors' => [['field' => 'code', 'message' => 'Taken.']]]);
        }

        $startsAt = self::time($input['starts_at'] ?? null, 'starts_at');
        $expiresAt = self::time($input['expires_at'] ?? null, 'expires_at');

        if ($startsAt !== null && $expiresAt !== null && $expiresAt->lte($startsAt)) {
            throw new ToolError('validation_failed', 'expires_at must be after starts_at.', 422);
        }

        $planIds = null;

        if (! empty($input['plans'])) {
            $planIds = [];

            foreach ($input['plans'] as $ref) {
                $planIds[] = AdminLookup::plan($ref)->id;
            }

            $planIds = array_values(array_unique($planIds));
        }

        $data = CouponResource::normalise([
            'code' => $code,
            'name' => $input['name'],
            'kind' => isset($input['amount_off_minor']) ? 'amount' : 'percent',
            'percent_off' => $input['percent_off'] ?? null,
            'amount_off_minor' => $input['amount_off_minor'] ?? null,
            'currency' => $input['currency'] ?? null,
            'duration' => $input['duration'] ?? Coupon::ONCE,
            'duration_months' => $input['duration_months'] ?? null,
            'max_redemptions' => $input['max_redemptions'] ?? null,
            'plan_ids' => $planIds,
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
            'status' => 'active',
        ]);

        $coupon = Coupon::query()->create($data);

        Audit::admin('admin.coupon.created', $coupon, CouponResource::auditSnapshot($coupon), summary: $coupon->code, by: $context->user);

        return $this->ok("Coupon {$coupon->code} made: {$coupon->describe()}.", ListCoupons::present($coupon->fresh() ?? $coupon));
    }

    /**
     * @return list<string>
     */
    private function currencies(): array
    {
        return array_values(array_map('strval', (array) config('billing.currencies', ['MYR', 'USD'])));
    }
}
