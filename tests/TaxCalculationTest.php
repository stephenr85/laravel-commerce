<?php

use Rushing\Commerce\Contracts\CustomerVault;
use Rushing\Commerce\Data\Order;
use Rushing\Commerce\Drivers\FakeDriver;
use Rushing\Commerce\MoneyIn;
use Rushing\Commerce\Tests\Support\CannedStripeHttpClient;
use Rushing\Commerce\Tests\Support\RecordingCustomerVault;
use Stripe\ApiRequestor;

// coaster-tax 01: an Order may carry a tax calculation the host made; the Stripe driver links it to the PaymentIntent as
// `hooks[inputs][tax][calculation]` (https://docs.stripe.com/tax/payment-intent/simplified). The canned transport only.

beforeEach(function () {
    config()->set('commerce.driver', 'stripe');
    config()->set('commerce.stripe.secret', 'sk_test_fake');
    $this->stripe = new CannedStripeHttpClient;
    ApiRequestor::setHttpClient($this->stripe);
    app()->instance(CustomerVault::class, new RecordingCustomerVault);
});

afterEach(fn () => FakeDriver::clearFakes());

function taxedOrder(bool $offSession): Order
{
    $order = testOrder(minorUnits: 2675, paymentMethodRef: 'pm_saved_1', offSession: $offSession);
    $order->taxCalculationRef = 'taxcalc_test_1';

    return $order;
}

it('defaults to no tax calculation', function () {
    expect(testOrder()->taxCalculationRef)->toBeNull()
        ->and(Order::for(customer: testOrder()->customer, lineItems: testOrder()->lineItems, taxCalculationRef: 'taxcalc_x')->taxCalculationRef)
        ->toBe('taxcalc_x');
});

it('links the calculation to the PaymentIntent and charges the Order total, on session and off', function (bool $offSession) {
    $order = taxedOrder($offSession);

    $purchase = app(MoneyIn::class)->place($order, 'stripe');

    $params = $this->stripe->requests[0]['params'];
    expect($this->stripe->requests[0]['url'])->toContain('/v1/payment_intents')
        ->and($params['hooks'])->toBe(['inputs' => ['tax' => ['calculation' => 'taxcalc_test_1']]])
        ->and($params['amount'])->toBe($order->total->minorUnits)
        ->and($params['amount'])->toBe(2675)
        ->and($purchase->payment->amount->minorUnits)->toBe(2675);

    $offSession
        ? expect($params['off_session'])->toBe('true')
        : expect($params)->not->toHaveKey('off_session');
})->with(['on session' => false, 'off session' => true]);

it('sends the same request as before when the Order carries no calculation: only `hooks` differs', function (bool $offSession) {
    $order = testOrder(minorUnits: 2675, paymentMethodRef: 'pm_saved_1', offSession: $offSession);

    app(MoneyIn::class)->place($order, 'stripe');
    $order->taxCalculationRef = 'taxcalc_test_1';
    app(MoneyIn::class)->place($order, 'stripe');

    [$without, $with] = [$this->stripe->requests[0]['params'], $this->stripe->requests[1]['params']];
    expect($without)->not->toHaveKey('hooks')
        ->and(array_diff_key($with, ['hooks' => true]))->toBe($without);
})->with(['on session' => false, 'off session' => true]);

it('records each Order the fake driver is given, its calculation kept', function () {
    app(MoneyIn::class)->place(taxedOrder(offSession: true), 'fake');
    app(MoneyIn::class)->place(testOrder(), 'fake');

    $orders = FakeDriver::paidOrders();
    expect($orders)->toHaveCount(2)
        ->and($orders[0]->taxCalculationRef)->toBe('taxcalc_test_1')
        ->and($orders[1]->taxCalculationRef)->toBeNull();

    FakeDriver::clearFakes();
    expect(FakeDriver::paidOrders())->toBe([]);
});
