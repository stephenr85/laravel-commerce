<?php

namespace Rushing\Commerce\Drivers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Rushing\Commerce\Contracts\HoldsPendingPurchases;
use Rushing\Commerce\Contracts\MoneyInDriver;
use Rushing\Commerce\Contracts\SettlesFundingOnSetup;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Order;
use Rushing\Commerce\Data\Payment;
use Rushing\Commerce\Data\PaymentAction;
use Rushing\Commerce\Data\Purchase;
use Rushing\Commerce\Data\Refund;
use Rushing\Commerce\Enums\Cadence;
use Rushing\Commerce\Enums\PaymentStatus;
use Throwable;

/**
 * Records the same neutral DTOs a real driver would and touches no network — the
 * deterministic path for seeders and feature tests. It is the single new test seam
 * the rest of the engine reuses.
 *
 * By default every pay() succeeds. To exercise the off-session reload lifecycle a
 * test *scripts* outcomes: each fake* call pushes one outcome onto a FIFO queue that
 * pay() consumes in order, so the whole failure taxonomy (decline / step-up /
 * transient-infra) is reproducible with `fake` — no Stripe involved. An empty queue
 * falls back to success, so unscripted callers are unchanged.
 *
 * ## The magic decline amount, for callers that are not in this process
 *
 * The script above is a static array, so it can only be written by code sharing the PHP process —
 * which a BROWSER fixture driving a real HTTP server never is (each request to `php -S` starts a
 * fresh lifecycle, so a scripted decline is gone before the request that needed it arrives). A
 * failed checkout is the harder and more important half of a payment journey to prove, and it was
 * unreachable end to end.
 *
 * So this rail declines one MAGIC AMOUNT, the way a real sandbox declines one magic card number:
 * an Order totalling `commerce.fake.decline_minor_units` (default 66602 — $666.02) comes back
 * `Failed` with `commerce.fake.decline_code`. Nothing else changes: any other amount succeeds, an
 * in-process script still wins over it, and the real drivers never see any of this. Set the config
 * key to null to turn it off.
 */
class FakeDriver implements HoldsPendingPurchases, MoneyInDriver, SettlesFundingOnSetup
{
    /** @var list<Throwable|array{status: PaymentStatus, errorCode: string|null}> */
    private static array $script = [];

    /** @var list<Order> A copy of every Order pay() was given, in order, so a host's test can see what it passed (a tax calculation, say). */
    private static array $orders = [];

    public function name(): string
    {
        return 'fake';
    }

    /** Cache key prefix for a hosted leg awaiting the local confirm page. */
    public const PENDING = 'commerce.fake.pending.';

    public function pay(Order $order): Payment
    {
        // coaster-tax 01: refused as the stripe rail refuses it, so a host's fake-rail tests meet the same refusal.
        if ($order->taxCalculationRef !== null && ($order->hosted !== null || $order->cadence === Cadence::Recurring)) {
            throw new InvalidArgumentException('A tax calculation is linked to a one-time direct charge only; a hosted leg or a recurring Order cannot carry Order::$taxCalculationRef (coaster-tax 01).');
        }
        // hosted-expiry 01: the same refusal as the stripe rail's. The expiry is kept with the Order's copy below
        // (paidOrders()), so a host's test reads what it would have sent; this rail's confirm page does not lapse.
        StripeDriver::refuseUnsendableExpiry($order);

        // A copy, so a later change to the caller's Order does not rewrite what this rail was given.
        self::$orders[] = clone $order;

        // BUY-02 (C-11): a hosted leg is a local confirm page, so the browser leg is exercised with no provider. It is a
        // redirect even when the Order asked for `embedded`: there is no provider session to mount under the fake.
        if ($order->hosted !== null) {
            if (! $order->kind->settlesHosted()) {
                throw new InvalidArgumentException("A hosted leg for a [{$order->kind->value}] purchase has no settling translator yet; it would charge and grant nothing (BUY-02).");
            }
            $id = (string) Str::uuid();

            return new Payment(
                id: $id,
                orderId: $order->id,
                amount: $order->total,
                status: PaymentStatus::RequiresAction,
                driver: $this->name(),
                providerRef: 'fake_cs_'.Str::lower(Str::random(16)),
                action: PaymentAction::redirect($this->route('commerce.fake.confirm', ['payment' => $id])),
            );
        }

        $outcome = array_shift(self::$script) ?? $this->magicDeclineFor($order);

        // A transient-infra outcome throws — the orchestrating queue retries the same
        // idempotency key, exactly as a real network/rate_limit error would.
        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        $status = $outcome['status'] ?? PaymentStatus::Succeeded;
        $errorCode = $outcome['errorCode'] ?? null;

        return new Payment(
            id: (string) Str::uuid(),
            orderId: $order->id,
            amount: $order->total,
            status: $status,
            driver: $this->name(),
            providerRef: 'fake_'.Str::lower(Str::random(16)),
            errorCode: $errorCode,
        );
    }

    public function holdPending(Purchase $purchase, Order $order): void
    {
        // Through store(), not the facade proxy: a tenancy cache bootstrapper tags facade calls inside a tenant and not
        // centrally, while a host places the order in a tenant and serves the confirm page centrally. The key is an
        // unguessable payment id, so the shared namespace leaks nothing across tenants.
        Cache::store()->put(self::PENDING.$purchase->payment->id, ['purchase' => $purchase, 'returnUrl' => $order->returnUrl], now()->addHour());
    }

    public function manage(Customer $customer, string $returnUrl): PaymentAction
    {
        return PaymentAction::redirect($this->route('commerce.fake.portal', ['return' => $returnUrl]));
    }

    /**
     * owner-review-20261102 FUNDING (replaces beam-commerce's LocalFakeFunding, O3 (b)): a plan's card setup confirmed on
     * this rail's page funds the plan, so a local install can finish a purchase with no provider. Never in production:
     * the manager already refuses to build this rail there ({@see \Rushing\Commerce\Exceptions\FakeDriverInProduction}),
     * and this answers false there too rather than relying on that refusal alone.
     */
    public function fundsOnSetup(Purchase $setup): bool
    {
        return $setup->payment->driver === $this->name() && ! app()->environment('production');
    }

    /** The fake rail's own pages are host-mounted (`Route::commerceFakeRailRoutes()`); unmounted is a loud error. */
    private function route(string $name, array $parameters): string
    {
        if (! Route::has($name)) {
            throw new RuntimeException("The fake rail's hosted leg needs its pages: mount Route::commerceFakeRailRoutes() (missing route [{$name}]).");
        }

        return route($name, $parameters);
    }

    public function refund(Payment $payment): Refund
    {
        return new Refund(
            id: (string) Str::uuid(),
            paymentId: $payment->id,
            amount: $payment->amount,
            driver: $this->name(),
            providerRef: 'fake_re_'.Str::lower(Str::random(16)),
        );
    }

    /**
     * The configured magic-amount decline, when this Order's total is exactly it.
     *
     * Deliberately keyed on the ORDER's own total rather than on a flag: a flag would have to be
     * flipped between requests by something outside the process, which is the problem this solves.
     * An amount travels with the purchase, so one fixture can exercise a captured payment and a
     * declined one against the same running server, in either order, with nothing to reset.
     *
     * @return array{status: PaymentStatus, errorCode: string|null}|null
     */
    private function magicDeclineFor(Order $order): ?array
    {
        $declineAt = config('commerce.fake.decline_minor_units');

        if ($declineAt === null || $order->total->minorUnits !== (int) $declineAt) {
            return null;
        }

        return [
            'status' => PaymentStatus::Failed,
            'errorCode' => (string) config('commerce.fake.decline_code', 'card_declined'),
        ];
    }

    /** Script the next pay() to succeed. */
    public static function fakeSuccess(int $times = 1): void
    {
        self::push(['status' => PaymentStatus::Succeeded, 'errorCode' => null], $times);
    }

    /** Script the next pay() as a hard card decline (instrument-decline class). */
    public static function fakeDecline(string $code = 'card_declined', int $times = 1): void
    {
        self::push(['status' => PaymentStatus::Failed, 'errorCode' => $code], $times);
    }

    /** Script the next pay() as an off-session step-up (SCA-required class). */
    public static function fakeRequiresAction(string $code = 'authentication_required', int $times = 1): void
    {
        self::push(['status' => PaymentStatus::RequiresAction, 'errorCode' => $code], $times);
    }

    /** Script the next pay() to throw — a transient-infra outcome the queue retries. */
    public static function fakeTransientError(?Throwable $error = null, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            self::$script[] = $error ?? new RuntimeException('fake transient charge error');
        }
    }

    /**
     * The Orders pay() was given since the last clearFakes(), oldest first, each as passed (its `taxCalculationRef`
     * and `expiresAt` included). In-process only, like the script.
     *
     * @return list<Order>
     */
    public static function paidOrders(): array
    {
        return self::$orders;
    }

    /** Reset the scripted outcomes and the recorded Orders — call between tests that script or read the driver. */
    public static function clearFakes(): void
    {
        self::$script = [];
        self::$orders = [];
    }

    /**
     * @param  array{status: PaymentStatus, errorCode: string|null}  $outcome
     */
    private static function push(array $outcome, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            self::$script[] = $outcome;
        }
    }
}
