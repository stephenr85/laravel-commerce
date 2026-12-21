<?php

use Rushing\Commerce\Data\ChargeRefund;
use Rushing\Commerce\Data\CustomerDetails;
use Rushing\Commerce\Data\InvoicePayment;
use Rushing\Commerce\Data\InvoicePaymentFailure;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Stripe\StripeWebhookTranslator;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/*
 * stripe-reconciling 01: the Stripe events modelcity-clients 12 reads, each from a canned API 2026-12-16 event
 * (tests/Fixtures/stripe-2026-12-16, which says which are recorded and which derived). No network.
 */

it('exposes the new inbound facts as laravel-data with a schema identity', function (string $class) {
    expect(is_subclass_of($class, Data::class))->toBeTrue()
        ->and(is_subclass_of($class, SchemaIdentity::class))->toBeTrue()
        ->and($class::schemaName())->toStartWith('commerce/')
        ->and($class::schemaVersion())->toBe(1);
})->with([InvoicePayment::class, ChargeRefund::class, InvoicePaymentFailure::class, CustomerDetails::class]);

it('carries the invoice\'s bill_id on invoice.paid', function () {
    $ref = (new StripeWebhookTranslator)->invoicePaid(canned('invoice.paid.card'));

    expect($ref->providerRef)->toBe('in_1UpC50EcqVrSAcmSQvp1m6I7')
        ->and($ref->billReference)->toBe('invoice:1')
        ->and($ref->paid)->toBeTrue()
        ->and($ref->paidOutside)->toBeFalse();
});

it('leaves billReference null on a paid invoice this engine did not issue', function () {
    $event = canned('invoice.paid.card');
    $event['data']['object']['metadata'] = [];

    expect((new StripeWebhookTranslator)->invoicePaid($event)->billReference)->toBeNull();
});

it('reads a 2026-12-16 invoice marked paid out of band as paid outside, from the payments read for it', function () {
    $translator = new StripeWebhookTranslator;
    $check = canned('invoice.paid.out-of-band');
    $payments = array_values(array_filter(array_map($translator->invoicePayment(...), canned('invoice_payments.out-of-band')['data'])));

    // The event alone is the card one's twin: nothing in it says outside.
    expect($translator->invoicePaid($check)->paidOutside)->toBeFalse();

    $ref = $translator->invoicePaid($check, $payments);

    expect($ref->paidOutside)->toBeTrue()
        ->and($ref->billReference)->toBe('invoice:2')
        // The canceled intent it was first sent with is not a payment.
        ->and($payments)->toHaveCount(1)
        ->and($payments[0]->paidOutside)->toBeTrue()
        ->and($payments[0]->paymentRecordRef)->toBe('pr_test_65Vya2i2zxAxnbpdx9741EcqVrSAcmSIuu')
        ->and($payments[0]->chargeRef)->toBeNull()
        ->and($payments[0]->fee)->toBeNull()
        ->and($payments[0]->amount)->toEqual(Money::of(50000, 'USD'));
});

it('reads a 2026-12-16 invoice.paid whose payments are in the payload as paid outside when every one is a payment record', function () {
    $translator = new StripeWebhookTranslator;
    $event = canned('invoice.paid.out-of-band');
    $event['data']['object']['payments'] = canned('invoice_payments.out-of-band');

    expect($translator->invoicePaid($event)->paidOutside)->toBeTrue();

    $card = canned('invoice.paid.card');
    $card['data']['object']['payments'] = canned('invoice_payments.card');

    expect($translator->invoicePaid($card)->paidOutside)->toBeFalse();
});

it('reads an invoice paid partly by check and partly by card as not paid outside', function () {
    $translator = new StripeWebhookTranslator;
    $card = $translator->invoicePayment(canned('invoice_payments.card')['data'][0]);
    $check = $translator->invoicePayment(canned('invoice_payments.out-of-band')['data'][0]);

    expect($translator->invoicePaid(canned('invoice.paid.card'), [$check, $card])->paidOutside)->toBeFalse();
});

it('translates invoice_payment.paid into the InvoicePayment it names', function () {
    $payment = (new StripeWebhookTranslator)->invoicePaymentPaid(canned('invoice_payment.paid'));

    expect($payment)->toBeInstanceOf(InvoicePayment::class)
        ->and($payment->invoiceRef)->toBe('in_1UpC50EcqVrSAcmSQvp1m6I7')
        ->and($payment->providerRef)->toBe('inpay_1UpC52EcqVrSAcmSJseJhVyZ')
        ->and($payment->paymentIntentRef)->toBe('pi_3UpC51EcqVrSAcmS0yLEnghZ')
        ->and($payment->paymentRef())->toBe('pi_3UpC51EcqVrSAcmS0yLEnghZ')
        ->and($payment->paidOutside)->toBeFalse()
        ->and($payment->chargeRef)->toBeNull()
        ->and($payment->fee)->toBeNull()
        ->and($payment->amount)->toEqual(Money::of(1234, 'USD'));
});

it('reads a paid invoice\'s payment intent, charge and fee from the expanded intent', function () {
    $object = canned('invoice_payments.card')['data'][0];
    $object['payment']['payment_intent'] = canned('payment_intent.expanded');

    $payment = (new StripeWebhookTranslator)->invoicePayment($object);

    expect($payment->paymentIntentRef)->toBe('pi_3UpC51EcqVrSAcmS0yLEnghZ')
        ->and($payment->chargeRef)->toBe('ch_3UpC51EcqVrSAcmS0ureCMQy')
        ->and($payment->fee)->toEqual(Money::of(66, 'USD'))
        ->and($payment->rail)->toBe('stripe');
});

it('translates charge.refunded into a ChargeRefund naming the charge and its intent', function () {
    $refund = (new StripeWebhookTranslator)->chargeRefunded(canned('charge.refunded'));

    expect($refund)->toBeInstanceOf(ChargeRefund::class)
        ->and($refund->chargeRef)->toBe('ch_3UpC51EcqVrSAcmS0ureCMQy')
        ->and($refund->paymentIntentRef)->toBe('pi_3UpC51EcqVrSAcmS0yLEnghZ')
        ->and($refund->amount)->toEqual(Money::of(1234, 'USD'))
        ->and($refund->refunded)->toEqual(Money::of(1234, 'USD'))
        ->and($refund->fullyRefunded)->toBeTrue()
        ->and($refund->rail)->toBe('stripe');
});

it('reads a partial refund as what is refunded so far, not full', function () {
    $event = canned('charge.refunded');
    $event['data']['object']['amount_refunded'] = 500;
    $event['data']['object']['refunded'] = false;

    $refund = (new StripeWebhookTranslator)->chargeRefunded($event);

    expect($refund->refunded)->toEqual(Money::of(500, 'USD'))
        ->and($refund->fullyRefunded)->toBeFalse();
});

it('translates invoice.payment_failed into an InvoicePaymentFailure', function () {
    $failure = (new StripeWebhookTranslator)->invoicePaymentFailed(canned('invoice.payment_failed'));

    expect($failure)->toBeInstanceOf(InvoicePaymentFailure::class)
        ->and($failure->invoiceRef)->toBe('in_1UpC50EcqVrSAcmSQvp1m6I7')
        ->and($failure->billReference)->toBe('invoice:1')
        ->and($failure->amountDue)->toEqual(Money::of(1234, 'USD'))
        ->and($failure->attemptCount)->toBe(1)
        ->and($failure->nextAttemptAt)->toBe(canned('invoice.paid.card')['created'] + 3 * 86400)
        ->and($failure->customerRef)->toBe('cus_VqtsYjpO4T9sBe');
});

it('translates customer.updated into the CustomerDetails Stripe now holds, with what changed', function () {
    $customer = (new StripeWebhookTranslator)->customerUpdated(canned('customer.updated'));

    expect($customer)->toBeInstanceOf(CustomerDetails::class)
        ->and($customer->providerRef)->toBe('cus_Vqttff1YwfacMw')
        ->and($customer->name)->toBe('Example Client')
        ->and($customer->email)->toBe('client@example.com')
        ->and($customer->phone)->toBeNull()
        ->and($customer->address->line1)->toBe('1 Example Row')
        ->and($customer->address->postalCode)->toBe('00000')
        ->and($customer->metadata)->toBe(['business_id' => '3'])
        ->and($customer->changed)->toBe(['currency']);
});

it('returns null from each new translation for another event', function (string $method) {
    $translator = new StripeWebhookTranslator;

    expect($translator->{$method}(canned('invoice.paid.card')))->toBeNull()
        ->and($translator->{$method}(['type' => 'ping']))->toBeNull();
})->with(['chargeRefunded', 'invoicePaymentFailed', 'customerUpdated', 'invoicePaymentPaid']);

it('reads no payment from an invoice payment that is not paid', function () {
    $canceled = canned('invoice_payments.out-of-band')['data'][1];

    expect($canceled['status'])->toBe('canceled')
        ->and((new StripeWebhookTranslator)->invoicePayment($canceled))->toBeNull();
});
