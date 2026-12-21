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
        /** @var list<array{method: string, path: string, params: array<string, mixed>, version: ?string}> */
        public array $requests = [];

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            $path = (string) parse_url($absUrl, PHP_URL_PATH);
            $version = null;

            foreach ($headers as $header) {
                if (str_starts_with(strtolower((string) $header), 'stripe-version:')) {
                    $version = trim(substr((string) $header, strlen('stripe-version:')));
                }
            }

            $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params, 'version' => $version];

            if ($path === '/v1/invoice_payments' && ($params['invoice'] ?? null) === 'in_paged') {
                return [json_encode(pagedPayments($params['starting_after'] ?? null)), 200, []];
            }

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

/**
 * An invoice paid first by card (the recorded payment) and then by two checks, listed by Stripe newest first over two
 * pages: the checks on the first, the card past it.
 *
 * @return array<string, mixed>
 */
function pagedPayments(?string $after): array
{
    $check = canned('invoice_payments.out-of-band')['data'][0];
    $card = canned('invoice_payments.card')['data'][0];
    $page = fn (array $data, bool $more): array => ['object' => 'list', 'data' => $data, 'has_more' => $more, 'url' => '/v1/invoice_payments'];
    $on = fn (array $payment, string $id, int $amount): array => array_merge($payment, ['id' => $id, 'invoice' => 'in_paged', 'amount_paid' => $amount, 'amount_requested' => $amount]);

    return match ($after) {
        null => $page([$on($check, 'inpay_check2', 2000), $on($check, 'inpay_check1', 1000)], true),
        'inpay_check1' => $page([$on($card, 'inpay_card', 1234)], false),
        default => throw new RuntimeException("No page after {$after}"),
    };
}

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
        ->and(array_column($this->transport->requests, 'method'))->toBe(['get', 'get'])
        ->and(array_column($this->transport->requests, 'version'))->toBe([StripeInvoicePayments::STRIPE_API_VERSION, StripeInvoicePayments::STRIPE_API_VERSION])
        ->and(StripeInvoicePayments::STRIPE_API_VERSION)->toBe(canned('invoice.paid.card')['api_version'])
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

it('reads every page of an invoice\'s payments, oldest first, so a card payment past the first page still counts', function () {
    $payments = $this->payments->paid('in_paged');

    expect(array_map(fn ($payment) => $payment->providerRef, $payments))->toBe(['inpay_card', 'inpay_check1', 'inpay_check2'])
        ->and($payments[0]->paidOutside)->toBeFalse()
        ->and($payments[0]->fee)->toEqual(Money::of(66, 'USD'))
        ->and(array_column($this->transport->requests, 'params'))->toMatchArray([
            ['invoice' => 'in_paged', 'status' => 'paid', 'limit' => 100],
            ['invoice' => 'in_paged', 'status' => 'paid', 'limit' => 100, 'starting_after' => 'inpay_check1'],
        ])
        ->and(array_column($this->transport->requests, 'version'))->each->toBe(StripeInvoicePayments::STRIPE_API_VERSION);

    $event = canned('invoice.paid.out-of-band');
    $event['data']['object'] = array_merge($event['data']['object'], ['id' => 'in_paged', 'amount_due' => 4234, 'amount_paid' => 4234, 'total' => 4234]);

    expect((new StripeWebhookTranslator)->invoicePaid($event, $payments)->paidOutside)->toBeFalse();
});

it('reads no payments for an invoice Stripe holds none paid for', function () {
    expect($this->payments->paid('in_unpaid'))->toBe([]);
});
