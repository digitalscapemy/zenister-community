<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ChoosePlan;
use App\Actions\Billing\UpdateBillingDetails;
use App\Billing\Data\Outcome;
use App\Billing\Data\ReturnUrls;
use App\Billing\Exceptions\BillingException;
use App\Billing\Exceptions\GatewayException;
use App\Billing\GatewayRegistry;
use App\Billing\Overview;
use App\Billing\Subscriptions;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\BillingCheckout;
use App\Models\BillingCustomer;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\Team;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Settings, Plan and billing: the plan of one workspace, what it uses, how
 * it pays. Owners manage it; admins may look.
 *
 * Nothing here changes a subscription itself: every request ends in
 * App\Billing\Subscriptions.
 */
class BillingController extends Controller
{
    public function show(Request $request, Team $team, Overview $overview, Subscriptions $subscriptions): Response
    {
        Gate::authorize('workspace', [TeamPermission::ViewBilling, $team]);

        $checkout = $this->checkout($team, $request->query('checkout'));

        // Back from the gateway before its webhook: ask it, but not on every poll.
        if ($checkout !== null && $checkout->isPending() && Cache::add("billing.settle.{$checkout->id}", true, 8)) {
            $subscriptions->settle($checkout);
            $checkout->refresh();
        }

        return Inertia::render('settings/billing', [
            'workspace' => ['name' => $team->name, 'slug' => $team->slug],
            'canManage' => $request->user()->hasTeamPermission($team, TeamPermission::ManageBilling),
            ...$overview->for($team),
            // The visit to the gateway this page was opened from, while it is being confirmed.
            'checkout' => $checkout === null ? null : ['id' => $checkout->id, 'status' => $checkout->status, 'kind' => $checkout->kind],
        ]);
    }

    /**
     * What choosing a price would do, with the sums (JSON, for the confirmation dialog).
     */
    public function preview(Request $request, Team $team, ChoosePlan $action): JsonResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        $input = $this->validatePlanChoice($request);

        try {
            return response()->json($action->preview($team, $this->price($input['price_id']), $input['gateway'] ?? null, $input['coupon'] ?? null));
        } catch (BillingException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => [$e->field ?? 'billing' => [$e->getMessage()]]], 422);
        }
    }

    /**
     * Choose a plan: start a trial, go to checkout, upgrade or downgrade.
     */
    public function subscribe(Request $request, Team $team, ChoosePlan $action): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        $input = $this->validatePlanChoice($request);

        return $this->attempt($team, fn (): Outcome => $action->handle(
            $team,
            $this->price($input['price_id']),
            $request->user(),
            $this->returnUrls($team),
            $input['gateway'] ?? null,
            $input['coupon'] ?? null,
            (bool) ($input['trial'] ?? false),
        ));
    }

    /**
     * Keep the current plan: call off a downgrade that is waiting.
     */
    public function keep(Request $request, Team $team, Subscriptions $subscriptions): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        return $this->attempt($team, function () use ($team, $subscriptions): Outcome {
            $subscriptions->cancelPendingChange($this->subscription($team, $subscriptions));

            return Outcome::done('Your plan stays as it is.');
        });
    }

    public function cancel(Request $request, Team $team, Subscriptions $subscriptions): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        $input = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return $this->attempt($team, function () use ($team, $subscriptions, $input): Outcome {
            $subscription = $this->subscription($team, $subscriptions);
            $subscriptions->cancel($subscription, $input['reason'] ?? null);

            return Outcome::done($subscription->refresh()->status->isLive() && $subscription->current_period_end !== null
                ? "Cancelled. You keep {$subscription->plan->name} until {$subscription->current_period_end->format('j F Y')}."
                : "{$team->name} is back on the free plan.");
        });
    }

    public function resume(Request $request, Team $team, Subscriptions $subscriptions): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        return $this->attempt($team, function () use ($team, $subscriptions): Outcome {
            $subscriptions->resume($this->subscription($team, $subscriptions));

            return Outcome::done('Welcome back. Your plan renews as before.');
        });
    }

    public function coupon(Request $request, Team $team, Subscriptions $subscriptions): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        $input = $request->validate(['code' => ['required', 'string', 'max:64']]);

        return $this->attempt($team, function () use ($team, $subscriptions, $input): Outcome {
            $coupon = $subscriptions->applyCoupon($this->subscription($team, $subscriptions), $input['code']);

            return Outcome::done("Coupon applied: {$coupon->describe()}, from your next invoice.");
        });
    }

    /**
     * Save who invoices are made out to.
     */
    public function details(Request $request, Team $team, UpdateBillingDetails $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        $input = $request->validate([
            'legal_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
            'tax_id' => ['nullable', 'string', 'max:255'],
        ], [
            'country.size' => 'Use the two-letter country code, for example MY.',
            'country.alpha' => 'Use the two-letter country code, for example MY.',
        ]);

        $action->handle($team, $input);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Billing details saved.']);

        return to_route('billing.show', ['team' => $team->slug]);
    }

    /**
     * Save a new payment method, at the gateway.
     */
    public function paymentMethod(Request $request, Team $team, Subscriptions $subscriptions): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        return $this->attempt($team, fn (): Outcome => $subscriptions->updatePaymentMethod($team, $request->user(), $this->returnUrls($team)));
    }

    /**
     * Pay the invoice a past-due plan is waiting for.
     */
    public function pay(Request $request, Team $team, Subscriptions $subscriptions): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        return $this->attempt($team, fn (): Outcome => $subscriptions->payOpenInvoice($this->subscription($team, $subscriptions), $request->user(), $this->returnUrls($team)));
    }

    /**
     * The gateway's own self-service page (Stripe customer portal).
     */
    public function portal(Request $request, Team $team, Subscriptions $subscriptions, GatewayRegistry $gateways): HttpResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageBilling, $team]);

        return $this->attempt($team, function () use ($team, $subscriptions, $gateways): Outcome {
            $subscription = $this->subscription($team, $subscriptions);
            $gateway = $gateways->get($subscription->gateway);

            try {
                $url = $gateway->portalUrl(BillingCustomer::for($team), route('billing.show', ['team' => $team->slug]));
            } catch (GatewayException $e) {
                report($e);

                throw new BillingException('The payment provider could not open its page right now. Try again in a moment.');
            }

            return $url === null
                ? throw new BillingException('Everything about this plan is managed on this page.')
                : Outcome::redirect($url);
        });
    }

    /**
     * Where the gateway sends people back to. The redirect proves nothing by
     * itself: the gateway is asked, and its webhook has the last word.
     */
    public function back(Request $request, Team $team, Subscriptions $subscriptions): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ViewBilling, $team]);

        $checkout = $this->checkout($team, $request->route('checkout'));

        abort_if($checkout === null, 404);

        if ($request->query('state') === 'cancelled') {
            // They may have paid and then pressed back: only close what the gateway does not know as paid.
            $subscriptions->settle($checkout);

            if ($checkout->refresh()->isPending()) {
                $subscriptions->closeCheckout($checkout, BillingCheckout::CANCELED);

                Inertia::flash('toast', ['type' => 'info', 'message' => 'Checkout cancelled. Nothing was changed.']);

                return to_route('billing.show', ['team' => $team->slug]);
            }
        } else {
            $subscriptions->settle($checkout);
            $checkout->refresh();
        }

        if ($checkout->status === BillingCheckout::COMPLETED) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $checkout->kind === BillingCheckout::KIND_PAYMENT_METHOD ? 'Payment method saved.' : 'Payment received. Thank you!']);

            return to_route('billing.show', ['team' => $team->slug]);
        }

        // Still unknown: the page shows "Confirming your payment" until the webhook arrives.
        return to_route('billing.show', ['team' => $team->slug, 'checkout' => $checkout->id]);
    }

    /**
     * Run a billing request and answer it: a redirect to the gateway, or
     * back to the billing screen with what happened.
     *
     * @param  Closure(): Outcome  $request
     */
    private function attempt(Team $team, Closure $request): HttpResponse
    {
        try {
            $outcome = $request();
        } catch (BillingException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back()->withErrors([$e->field ?? 'billing' => $e->getMessage()]);
        }

        if ($outcome->needsRedirect()) {
            return Inertia::location((string) $outcome->redirect);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $outcome->message]);

        return to_route('billing.show', ['team' => $team->slug]);
    }

    /**
     * @return array{price_id: string, gateway?: string|null, coupon?: string|null, trial?: bool}
     */
    private function validatePlanChoice(Request $request): array
    {
        /** @var array{price_id: string, gateway?: string|null, coupon?: string|null, trial?: bool} */
        return $request->validate([
            'price_id' => ['required', 'uuid'],
            'gateway' => ['nullable', 'string', 'in:stripe,chip'],
            'coupon' => ['nullable', 'string', 'max:64'],
            'trial' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @throws BillingException
     */
    private function price(string $id): PlanPrice
    {
        return PlanPrice::query()->with('plan')->find($id) ?? throw new BillingException('This plan is not available.');
    }

    /**
     * @throws BillingException
     */
    private function subscription(Team $team, Subscriptions $subscriptions): Subscription
    {
        return $subscriptions->current($team) ?? throw new BillingException('This workspace has no plan to change.');
    }

    /**
     * A checkout of this workspace, by the id in the URL. Never one of another workspace.
     */
    private function checkout(Team $team, mixed $id): ?BillingCheckout
    {
        if (! is_string($id) || preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1) {
            return null;
        }

        return BillingCheckout::query()->where('team_id', $team->id)->find($id);
    }

    /**
     * @return Closure(BillingCheckout): ReturnUrls
     */
    private function returnUrls(Team $team): Closure
    {
        return fn (BillingCheckout $checkout): ReturnUrls => new ReturnUrls(
            route('billing.back', ['team' => $team->slug, 'checkout' => $checkout->id, 'state' => 'success']),
            route('billing.back', ['team' => $team->slug, 'checkout' => $checkout->id, 'state' => 'cancelled']),
        );
    }
}
