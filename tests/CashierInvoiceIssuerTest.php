<?php

use Carbon\CarbonImmutable;
use Rushing\Commerce\Data\BillingLineItem;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Symfony\Component\Process\Process;

/**
 * The Stripe requests CashierInvoiceIssuer makes, recorded from the real SDK in a PHP process of its own
 * (tests/Support/cashier-invoice-issuer.php says why, and what stands in for Cashier there).
 *
 * @return array{requests: list<array{method: string, path: string, params: array<string, mixed>, idempotencyKey: string|null}>, ref: array<string, mixed>}
 */
function recordedStripeInvoice(string $operation, Invoice|string $argument): array
{
    $input = base64_encode(json_encode([$operation, $argument instanceof Invoice ? $argument->toArray() : $argument]));
    $process = new Process([PHP_BINARY, __DIR__.'/Support/cashier-invoice-issuer.php', $input]);
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

/** The requests to the invoice and invoice-item endpoints: the adapter's own, without the customer's. */
function invoiceRequests(array $recorded): array
{
    return array_values(array_filter($recorded['requests'], fn (array $r): bool => ! str_starts_with($r['path'], '/v1/customers')));
}

function meteredInvoice(): Invoice
{
    return new Invoice(
        id: 'inv_1',
        customer: new Customer('cus_1', 'Ada', 'ada@example.test'),
        lineItems: [
            new BillingLineItem('subscription', 'Base tier', 29.00),
            new BillingLineItem('per_token', 'Generation usage', 0.004, ['tokens' => 4]),
        ],
        total: Money::of(2900),
        billReference: 'bill_42',
    );
}

it('makes the Stripe requests it made before when the Invoice carries no due date, plain lines or note', function () {
    // Recorded from the adapter as it stood at 2ece6b1, before an Invoice could carry any of the three. Every request,
    // in order, with its parameters and its Idempotency-Key.
    expect(recordedStripeInvoice('issue', meteredInvoice())['requests'])->toBe([
        ['method' => 'post', 'path' => '/v1/customers', 'params' => [], 'idempotencyKey' => 'broker-bill-bill_42-customer'],
        ['method' => 'post', 'path' => '/v1/customers/cus_recorded_1', 'params' => ['name' => 'Ada', 'email' => 'ada@example.test'], 'idempotencyKey' => null],
        ['method' => 'get', 'path' => '/v1/customers/cus_recorded_1', 'params' => [], 'idempotencyKey' => null],
        ['method' => 'post', 'path' => '/v1/invoices', 'params' => [
            'automatic_tax' => [],
            'customer' => 'cus_recorded_1',
            'currency' => 'usd',
            'pending_invoice_items_behavior' => 'exclude',
            'collection_method' => 'send_invoice',
            'days_until_due' => 30,
            'auto_advance' => 'false',
            'metadata' => ['bill_id' => 'bill_42'],
        ], 'idempotencyKey' => 'broker-bill-bill_42-invoice'],
        ['method' => 'post', 'path' => '/v1/invoiceitems', 'params' => [
            'customer' => 'cus_recorded_1',
            'currency' => 'usd',
            'description' => 'Base tier',
            'amount' => 2900,
            'invoice' => 'in_recorded_1',
        ], 'idempotencyKey' => 'broker-bill-bill_42-item-0'],
        ['method' => 'post', 'path' => '/v1/invoiceitems', 'params' => [
            'customer' => 'cus_recorded_1',
            'currency' => 'usd',
            'description' => 'Generation usage',
            'amount' => 0,
            'invoice' => 'in_recorded_1',
        ], 'idempotencyKey' => 'broker-bill-bill_42-item-1'],
        ['method' => 'post', 'path' => '/v1/invoices/in_recorded_1/send', 'params' => [], 'idempotencyKey' => 'broker-bill-bill_42-send'],
    ]);
});

it('keys an Invoice with no bill reference by its own id, as before', function () {
    $invoice = new Invoice('inv_1', new Customer('cus_1'), [], Money::zero());

    expect(invoiceRequests(recordedStripeInvoice('issue', $invoice)))->toBe([
        ['method' => 'post', 'path' => '/v1/invoices', 'params' => [
            'automatic_tax' => [],
            'customer' => 'cus_recorded_1',
            'currency' => 'usd',
            'pending_invoice_items_behavior' => 'exclude',
            'collection_method' => 'send_invoice',
            'days_until_due' => 30,
            'auto_advance' => 'false',
            'metadata' => ['bill_id' => 'inv_1'],
        ], 'idempotencyKey' => 'broker-bill-inv_1-invoice'],
        ['method' => 'post', 'path' => '/v1/invoices/in_recorded_1/send', 'params' => [], 'idempotencyKey' => 'broker-bill-inv_1-send'],
    ]);
});

it('sends the Invoice\'s own due date in place of the fixed days', function () {
    $due = CarbonImmutable::parse('2027-01-15 23:59:59', 'UTC');
    $invoice = meteredInvoice();
    $invoice->dueDate = $due;

    $create = invoiceRequests(recordedStripeInvoice('issue', $invoice))[0];

    expect($create['path'])->toBe('/v1/invoices')
        ->and($create['params']['due_date'])->toBe($due->getTimestamp())
        ->and($create['params'])->not->toHaveKey('days_until_due')
        ->and($create['params'])->not->toHaveKey('description');
});

it('sends the note as the invoice memo', function () {
    $invoice = meteredInvoice();
    $invoice->note = 'Thank you. Checks to Model City Technologies LLC.';

    $create = invoiceRequests(recordedStripeInvoice('issue', $invoice))[0];

    expect($create['params']['description'])->toBe('Thank you. Checks to Model City Technologies LLC.')
        ->and($create['params']['days_until_due'])->toBe(30);
});

it('sends each plain line as its whole-cent amount, so Stripe\'s total is ours', function () {
    $invoice = Invoice::forLines(
        customer: new Customer('cus_1', 'Ada', 'ada@example.test'),
        lines: [
            InvoiceLine::for('Site build', Money::of(250000)),
            InvoiceLine::for('Consulting', Money::of(15000), 1.5),
            InvoiceLine::for('Hosting', Money::of(1999), 3, 'txcd_10701100'),
            InvoiceLine::for('Odd minutes', Money::of(33), 1.5),
        ],
        billReference: 'invoice_7',
    );

    $requests = invoiceRequests(recordedStripeInvoice('issue', $invoice));
    $items = array_values(array_filter($requests, fn (array $r): bool => $r['path'] === '/v1/invoiceitems'));

    expect(array_column($items, 'params'))->toBe([
        ['customer' => 'cus_recorded_1', 'currency' => 'usd', 'description' => 'Site build', 'amount' => 250000, 'invoice' => 'in_recorded_1'],
        ['customer' => 'cus_recorded_1', 'currency' => 'usd', 'description' => 'Consulting (1.5 × 150.00 USD)', 'amount' => 22500, 'invoice' => 'in_recorded_1'],
        ['customer' => 'cus_recorded_1', 'currency' => 'usd', 'description' => 'Hosting (3 × 19.99 USD)', 'amount' => 5997, 'invoice' => 'in_recorded_1', 'tax_code' => 'txcd_10701100'],
        ['customer' => 'cus_recorded_1', 'currency' => 'usd', 'description' => 'Odd minutes (1.5 × 0.33 USD)', 'amount' => 50, 'invoice' => 'in_recorded_1'],
    ])
        ->and(array_column($items, 'idempotencyKey'))->toBe(['broker-bill-invoice_7-line-0', 'broker-bill-invoice_7-line-1', 'broker-bill-invoice_7-line-2', 'broker-bill-invoice_7-line-3'])
        // What Stripe will total is what the Invoice says is owed.
        ->and(array_sum(array_column(array_column($items, 'params'), 'amount')))->toBe($invoice->total->minorUnits)
        ->and(end($requests)['path'])->toBe('/v1/invoices/in_recorded_1/send');
});

it('attaches plain lines after the metered ones, leaving the metered keys as they were', function () {
    $invoice = meteredInvoice();
    $invoice->lines = [InvoiceLine::for('Setup', Money::of(5000))];

    $items = array_values(array_filter(invoiceRequests(recordedStripeInvoice('issue', $invoice)), fn (array $r): bool => $r['path'] === '/v1/invoiceitems'));

    expect(array_column($items, 'idempotencyKey'))->toBe(['broker-bill-bill_42-item-0', 'broker-bill-bill_42-item-1', 'broker-bill-bill_42-line-0']);
});

it('marks an invoice paid outside Stripe', function () {
    $recorded = recordedStripeInvoice('paidOutside', 'in_recorded_1');

    expect($recorded['requests'])->toBe([
        ['method' => 'post', 'path' => '/v1/invoices/in_recorded_1/pay', 'params' => ['paid_out_of_band' => 'true'], 'idempotencyKey' => null],
    ])
        ->and($recorded['ref'])->toBe(['providerRef' => 'in_recorded_1', 'paid' => true, 'billReference' => 'bill_42', 'status' => 'paid', 'paidOutside' => true]);
});

it('voids an invoice in Stripe', function () {
    $recorded = recordedStripeInvoice('void', 'in_recorded_1');

    expect($recorded['requests'])->toBe([
        ['method' => 'post', 'path' => '/v1/invoices/in_recorded_1/void', 'params' => [], 'idempotencyKey' => null],
    ])
        ->and($recorded['ref'])->toBe(['providerRef' => 'in_recorded_1', 'paid' => false, 'billReference' => 'bill_42', 'status' => 'void', 'paidOutside' => false]);
});

it('reports Stripe\'s refusal to close an invoice as InvoiceNotOpen', function () {
    $recorded = recordedStripeInvoice('void', 'in_refused');

    expect($recorded['requests'])->toHaveCount(1)
        ->and($recorded['error'])->toBe([
            'class' => 'Rushing\Commerce\Exceptions\InvoiceNotOpen',
            'message' => 'Cannot void invoice [in_refused]: You can only pass in open invoices. This invoice isn\'t open.',
            'previous' => 'Stripe\Exception\InvalidRequestException',
        ]);
});
