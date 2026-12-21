<?php

use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Stripe\StripeInvoicePayments;
use Rushing\Commerce\Stripe\StripeWebhookTranslator;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;

/*
 * stripe-reconciling 01: a paid invoice's payment, intent, charge and fee, read through the real Stripe SDK over a
 * transport that answers with the bodies the sandbox gave on API 2026-12-16 (tests/Fixtures/stripe-2026-12-16).
 */

beforeEach(function () {
    $this->transport = new class implements ClientInterface
    {
        /** @var list<array{method: string, path: string, params: array<string, mixed>}> */
        public array $requests = [];

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            $path = (string) parse_url($absUrl, PHP_URL_PATH);
            $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params];

            $fixture = match (true) {
                $path === '/v1/invoice_payments' && ($params['invoice'] ?? null) === 'in_1UpC50EcqVrSAcmSQvp1m6I7' => 'invoice_payments.card',
                // The sandbox listed this invoice's canceled intent too; asked for paid ones, Stripe leaves it out.
                $path === '/v1/invoice_payments' && ($params['invoice'] ?? null) === 'in_1UpC5JEcqVrSAcmSLPAy69Gl' => 'invoice_payments.out-of-band',
                $path === '/v1/invoice_payments' => null,
                $path === '/v1/payment_intents/pi_3UpC51EcqVrSAcmS0yLEnghZ' => 'payment_intent.expanded',
                default => throw new RuntimeException("No canned answer for {$method} {$path}"),
            };

            $body = $fixture === null ? ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/invoice_payments'] : canned($fixture);

            if ($fixture === 'invoice_payments.out-of-band') {
                $body['data'] = array_values(array_filter($body['data'], fn (array $payment): bool => $payment['status'] === ($params['status'] ?? $payment['status'])));
            }

            return [json_encode($body), 200, []];
        }
    };

    ApiRequestor::setHttpClient($this->transport);
    $this->payments = new StripeInvoicePayments(new StripeClient('sk_test_canned'));
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('reads a card-paid invoice\'s payment intent, charge and Stripe\'s fee', function () {
    $payments = $this->payments->paid('in_1UpC50EcqVrSAcmSQvp1m6I7');

    expect($payments)->toHaveCount(1)
        ->and($payments[0]->invoiceRef)->toBe('in_1UpC50EcqVrSAcmSQvp1m6I7')
        ->and($payments[0]->paymentIntentRef)->toBe('pi_3UpC51EcqVrSAcmS0yLEnghZ')
        ->and($payments[0]->chargeRef)->toBe('ch_3UpC51EcqVrSAcmS0ureCMQy')
        ->and($payments[0]->fee)->toEqual(Money::of(66, 'USD'))
        ->and($payments[0]->amount)->toEqual(Money::of(1234, 'USD'))
        ->and($payments[0]->paidOutside)->toBeFalse();

    // The invoice's paid payments, then the intent expanded to the fee: Stripe expands no deeper than four levels.
    expect(array_column($this->transport->requests, 'path'))->toBe(['/v1/invoice_payments', '/v1/payment_intents/pi_3UpC51EcqVrSAcmS0yLEnghZ'])
        ->and($this->transport->requests[0]['params'])->toMatchArray(['invoice' => 'in_1UpC50EcqVrSAcmSQvp1m6I7', 'status' => 'paid'])
        ->and($this->transport->requests[1]['params'])->toBe(['expand' => ['latest_charge.balance_transaction']]);
});

it('reads an invoice marked paid out of band as one payment outside Stripe, with no second request', function () {
    $payments = $this->payments->paid('in_1UpC5JEcqVrSAcmSLPAy69Gl');

    expect($payments)->toHaveCount(1)
        ->and($payments[0]->paidOutside)->toBeTrue()
        ->and($payments[0]->paymentRef())->toBe('pr_test_65Vya2i2zxAxnbpdx9741EcqVrSAcmSIuu')
        ->and($this->transport->requests)->toHaveCount(1);

    expect((new StripeWebhookTranslator)->invoicePaid(canned('invoice.paid.out-of-band'), $payments)->paidOutside)->toBeTrue();
});

it('reads no payments for an invoice Stripe holds none paid for', function () {
    expect($this->payments->paid('in_unpaid'))->toBe([]);
});
