<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Rushing\Commerce\Data\BillingAddress;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\LineItem;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Data\Order;
use Rushing\Commerce\Enums\Cadence;
use Rushing\Commerce\Enums\PurchaseKind;
use Rushing\Commerce\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('.');

/**
 * A one-line Order builder so tests read as behavior, not DTO plumbing.
 */
function testOrder(
    int $minorUnits = 900,
    Cadence $cadence = Cadence::OneTime,
    ?PurchaseKind $kind = null,
    string $currency = 'USD',
    ?string $paymentMethodRef = null,
    bool $savePaymentMethod = false,
    bool $offSession = false,
    ?BillingAddress $billingAddress = null,
): Order {
    return Order::for(
        customer: new Customer(id: 'cus_1', name: 'Ada', email: 'ada@example.test'),
        lineItems: [LineItem::for('Own-a-song', Money::of($minorUnits, $currency))],
        cadence: $cadence,
        kind: $kind,
        currency: $currency,
        paymentMethodRef: $paymentMethodRef,
        savePaymentMethod: $savePaymentMethod,
        offSession: $offSession,
        billingAddress: $billingAddress,
    );
}

/**
 * A canned Stripe body from tests/Fixtures/stripe-2026-12-16 (stripe-reconciling 01), decoded.
 *
 * @return array<string, mixed>
 */
function canned(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__."/Fixtures/stripe-2026-12-16/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}
