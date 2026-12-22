<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Rushing\Commerce\Contracts\CustomerVault;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\LineItem;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Data\Order;
use Rushing\Commerce\Drivers\FakeDriver;
use Rushing\Commerce\Enums\Cadence;
use Rushing\Commerce\Enums\PaymentActionKind;
use Rushing\Commerce\Enums\PurchaseKind;
use Rushing\Commerce\MoneyIn;
use Rushing\Commerce\Tests\Support\CannedStripeHttpClient;
use Rushing\Commerce\Tests\Support\RecordingCustomerVault;
use Stripe\ApiRequestor;

/**
 * hosted-expiry 01: a one-time hosted checkout may say when it expires. `Order::$expiresAt` goes to Stripe as the
 * Checkout Session's `expires_at`, is absent when null, and is refused before any call outside Stripe's window (30 minutes
 * to 24 hours). The fake rail refuses the same and keeps it on the Order it records.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->stripe = new CannedStripeHttpClient;
    ApiRequestor::setHttpClient($this->stripe);
    config()->set('commerce.stripe.secret', 'sk_test_fake');
    app()->instance(CustomerVault::class, new RecordingCustomerVault);
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    Route::middleware('web')->group(fn () => Route::commerceFakeRailRoutes());
    app('router')->getRoutes()->refreshNameLookups();
    FakeDriver::clearFakes();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 14:00:00', 'UTC'));
});

afterEach(fn () => FakeDriver::clearFakes());

function expiringOrder(?CarbonImmutable $expiresAt, ?PaymentActionKind $hosted = PaymentActionKind::Redirect, PurchaseKind $kind = PurchaseKind::CreditTopup): Order
{
    return Order::for(
        customer: new Customer(id: 'tenant-acme', name: 'Acme', email: 'billing@acme.test'),
        lineItems: [LineItem::for('Generation credits', Money::of(2500))],
        kind: $kind,
        reference: $kind === PurchaseKind::Subscription ? 'sub-1' : null,
        hosted: $hosted,
        returnUrl: 'https://acme.test/ui/settings/credits?checkout={CHECKOUT_SESSION_ID}',
        expiresAt: $expiresAt,
    );
}

function checkoutRequest(CannedStripeHttpClient $stripe): ?array
{
    return collect($stripe->requests)->first(fn ($r) => str_contains($r['url'], '/v1/checkout/sessions'));
}

it('sends expires_at as a unix timestamp on a payment-mode hosted checkout, under the same idempotency key', function (PaymentActionKind $hosted) {
    $at = now()->toImmutable()->addMinutes(30);

    app(MoneyIn::class)->place($order = expiringOrder($at, $hosted), 'stripe');

    $request = checkoutRequest($this->stripe);
    expect($request['params']['mode'])->toBe('payment')
        ->and((int) $request['params']['expires_at'])->toBe($at->getTimestamp())
        ->and(implode("\n", $request['headers']))->toContain("Idempotency-Key: order:{$order->id}");
})->with([PaymentActionKind::Redirect, PaymentActionKind::Embedded]);

it('sends no expires_at when the Order has none', function () {
    app(MoneyIn::class)->place(expiringOrder(null), 'stripe');

    expect(checkoutRequest($this->stripe)['params'])->not->toHaveKey('expires_at');
});

it('takes the edges of Stripe\'s window, 30 minutes and 24 hours', function (int $seconds) {
    app(MoneyIn::class)->place(expiringOrder(now()->toImmutable()->addSeconds($seconds)), 'stripe');

    expect((int) checkoutRequest($this->stripe)['params']['expires_at'])->toBe(now()->getTimestamp() + $seconds);
})->with(['30 minutes' => 30 * 60, '24 hours' => 24 * 60 * 60]);

it('refuses an expiry outside 30 minutes to 24 hours before calling Stripe, on stripe and fake alike', function (string $driver, int $seconds) {
    expect(fn () => app(MoneyIn::class)->place(expiringOrder(now()->toImmutable()->addSeconds($seconds)), $driver))
        ->toThrow(InvalidArgumentException::class, '30 minutes to 24 hours');

    expect($this->stripe->requests)->toBe([])
        ->and(FakeDriver::paidOrders())->toBe([]);
})->with(['stripe', 'fake'])->with([
    'one second short of 30 minutes' => 30 * 60 - 1,
    'one second past 24 hours' => 24 * 60 * 60 + 1,
    'already past' => -60,
]);

it('refuses an expiry on an Order that opens no payment checkout: a direct charge or a plan\'s card setup', function (string $driver, ?PaymentActionKind $hosted, PurchaseKind $kind) {
    expect(fn () => app(MoneyIn::class)->place(expiringOrder(now()->toImmutable()->addHour(), $hosted, $kind), $driver, beneficiaryId: 'tenant-acme', grant: ['subscription_id' => 'sub-1']))
        ->toThrow(InvalidArgumentException::class, 'Order::$expiresAt');

    expect($this->stripe->requests)->toBe([]);
})->with(['stripe', 'fake'])->with([
    'direct charge' => [null, PurchaseKind::CreditTopup],
    'plan card setup' => [PaymentActionKind::Redirect, PurchaseKind::Subscription],
]);

it('keeps the expiry on the Order the fake rail records, so a host\'s test reads it', function () {
    $at = now()->toImmutable()->addMinutes(45);

    app(MoneyIn::class)->place(expiringOrder($at), 'fake');
    app(MoneyIn::class)->place(expiringOrder(null), 'fake');

    $orders = FakeDriver::paidOrders();
    expect($orders)->toHaveCount(2)
        ->and($orders[0]->expiresAt?->equalTo($at))->toBeTrue()
        ->and($orders[1]->expiresAt)->toBeNull();
});

it('defaults to no expiry, arrives as null when an Order is rebuilt from its properties, and round-trips', function () {
    $plain = testOrder();
    expect($plain->expiresAt)->toBeNull()
        // A host rebuilds an Order by spreading its properties (the site's CoasterOrders, Gifts, GiftSubscriptions).
        ->and((new Order(...get_object_vars($plain)))->expiresAt)->toBeNull();

    $at = CarbonImmutable::parse('2026-12-22 14:30:00', 'UTC');
    $back = Order::from(expiringOrder($at)->toArray());
    expect($back->expiresAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($back->expiresAt->equalTo($at))->toBeTrue()
        ->and(Order::schemaVersion())->toBe(4);
});

it('hydrates a stored v3 payload, with no expiresAt key, to a v4 Order with none', function () {
    $v3 = expiringOrder(null)->toArray();
    unset($v3['expiresAt']);
    expect($v3)->not->toHaveKey('expiresAt');

    $order = Order::from($v3);

    expect($order->expiresAt)->toBeNull()
        ->and($order->toArray()['expiresAt'])->toBeNull();
});

it('reads the window at pay() time: a 30:00 deadline is taken at T and refused at T+1s, never extended', function () {
    $at = now()->toImmutable()->addMinutes(30);

    app(MoneyIn::class)->place(expiringOrder($at), 'stripe');
    expect((int) checkoutRequest($this->stripe)['params']['expires_at'])->toBe($at->getTimestamp());

    // The same deadline, placed again a second later, now falls under Stripe's minimum: refused, not moved.
    $this->stripe->requests = [];
    $this->travel(1)->seconds();
    expect(fn () => app(MoneyIn::class)->place(expiringOrder($at), 'stripe'))
        ->toThrow(InvalidArgumentException::class, 'it is 1799 seconds away');
    expect($this->stripe->requests)->toBe([]);
});

it('refuses an expiry on a hosted recurring Order, on stripe and fake alike, before any call or record', function (string $driver) {
    $order = Order::for(
        customer: new Customer(id: 'tenant-acme', name: 'Acme', email: 'billing@acme.test'),
        lineItems: [LineItem::for('Generation credits', Money::of(2500))],
        cadence: Cadence::Recurring,
        kind: PurchaseKind::CreditTopup,
        hosted: PaymentActionKind::Redirect,
        returnUrl: 'https://acme.test/ui/settings/credits',
        expiresAt: now()->toImmutable()->addHour(),
    );

    expect(fn () => app(MoneyIn::class)->place($order, $driver))
        ->toThrow(InvalidArgumentException::class, 'Order::$expiresAt');

    expect($this->stripe->requests)->toBe([])
        ->and(FakeDriver::paidOrders())->toBe([]);
})->with(['stripe', 'fake']);
