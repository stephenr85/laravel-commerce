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
 * (tests/Support/cashier-invoice-issuer.php says why, and what stands in for Cashier there). This is SDK-level adapter
 * parity under a Cashier stand-in: it pins what the adapter asks the Stripe SDK for, not what the installed Cashier or
 * Stripe itself does.
 *
 * @param  array{customer?: string, customerCurrency?: string|null}  $options
 * @return array{requests: list<array{method: string, path: string, params: array<string, mixed>, idempotencyKey: string|null}>, ref: array<string, mixed>}
 */
function recordedStripeInvoice(string $operation, Invoice|string $argument, array $options = []): array
{
    $input = base64_encode(json_encode([$operation, $argument instanceof Invoice ? $argument->toArray() : $argument, (object) $options]));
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

it('makes the requests it made before for a customer Stripe already has', function () {
    // The other half of createOrGetStripeCustomer: nothing is created, the customer is read. Recorded from the adapter
    // as it stood at 2ece6b1 under the same stand-in.
    expect(recordedStripeInvoice('issue', meteredInvoice(), ['customer' => 'cus_existing_9'])['requests'])->toBe([
        ['method' => 'get', 'path' => '/v1/customers/cus_existing_9', 'params' => [], 'idempotencyKey' => null],
        ['method' => 'post', 'path' => '/v1/customers/cus_existing_9', 'params' => ['name' => 'Ada', 'email' => 'ada@example.test'], 'idempotencyKey' => null],
        ['method' => 'get', 'path' => '/v1/customers/cus_existing_9', 'params' => [], 'idempotencyKey' => null],
        ['method' => 'post', 'path' => '/v1/invoices', 'params' => [
            'automatic_tax' => [],
            'customer' => 'cus_existing_9',
            'currency' => 'usd',
            'pending_invoice_items_behavior' => 'exclude',
            'collection_method' => 'send_invoice',
            'days_until_due' => 30,
            'auto_advance' => 'false',
            'metadata' => ['bill_id' => 'bill_42'],
        ], 'idempotencyKey' => 'broker-bill-bill_42-invoice'],
        ['method' => 'post', 'path' => '/v1/invoiceitems', 'params' => ['customer' => 'cus_existing_9', 'currency' => 'usd', 'description' => 'Base tier', 'amount' => 2900, 'invoice' => 'in_recorded_1'], 'idempotencyKey' => 'broker-bill-bill_42-item-0'],
        ['method' => 'post', 'path' => '/v1/invoiceitems', 'params' => ['customer' => 'cus_existing_9', 'currency' => 'usd', 'description' => 'Generation usage', 'amount' => 0, 'invoice' => 'in_recorded_1'], 'idempotencyKey' => 'broker-bill-bill_42-item-1'],
        ['method' => 'post', 'path' => '/v1/invoices/in_recorded_1/send', 'params' => [], 'idempotencyKey' => 'broker-bill-bill_42-send'],
    ]);
});

/** The invoice items of a recording, and what Stripe will total them to. */
function recordedItems(array $recorded): array
{
    return array_values(array_filter($recorded['requests'], fn (array $r): bool => $r['path'] === '/v1/invoiceitems'));
}

function recordedItemsTotal(array $recorded): int
{
    return array_sum(array_column(array_column(recordedItems($recorded), 'params'), 'amount'));
}

it('sends a Bill\'s Invoice with plain lines added as exactly its recorded total', function () {
    $invoice = meteredInvoice()->withLines([InvoiceLine::for('Setup', Money::of(5000)), InvoiceLine::for('Consulting', Money::of(15000), 1.5)]);
    $recorded = recordedStripeInvoice('issue', $invoice);
    $items = recordedItems($recorded);

    // The Bill's own total, plus each plain line's whole cents.
    expect($invoice->total->minorUnits)->toBe(2900 + 5000 + 22500)
        // Metered lines first, under the keys they always had; plain lines after, under their own.
        ->and(array_column($items, 'idempotencyKey'))->toBe(['broker-bill-bill_42-item-0', 'broker-bill-bill_42-item-1', 'broker-bill-bill_42-line-0', 'broker-bill-bill_42-line-1'])
        ->and(array_column(array_column($items, 'params'), 'amount'))->toBe([2900, 0, 5000, 22500])
        ->and(array_unique(array_column(array_column($items, 'params'), 'currency')))->toBe(['usd'])
        ->and(recordedItemsTotal($recorded))->toBe($invoice->total->minorUnits);
});

it('sends metered lines that round apart from the Bill\'s total as exactly the recorded total, when plain lines are beside them', function () {
    // Three lines of $0.333: 33 cents each on their own, and $0.999, so $1.00, on the Bill. The Bill's total stands.
    $bill = new Invoice(
        id: 'inv_2',
        customer: new Customer('cus_1', 'Ada', 'ada@example.test'),
        lineItems: [new BillingLineItem('per_token', 'Input', 0.333), new BillingLineItem('per_token', 'Output', 0.333), new BillingLineItem('per_token', 'Cache', 0.333)],
        total: Money::fromUsd(0.999),
        billReference: 'bill_43',
    );
    $invoice = $bill->withLines([InvoiceLine::for('Setup', Money::of(5000))]);
    $recorded = recordedStripeInvoice('issue', $invoice);

    expect($invoice->total->minorUnits)->toBe(5100)
        // The cent the lines lost goes on the largest metered line, the first of equals.
        ->and(array_column(array_column(recordedItems($recorded), 'params'), 'amount'))->toBe([34, 33, 33, 5000])
        ->and(recordedItemsTotal($recorded))->toBe(5100)
        // The same Bill with no plain lines goes up as it always did, each line rounded on its own.
        ->and(array_column(array_column(recordedItems(recordedStripeInvoice('issue', $bill)), 'params'), 'amount'))->toBe([33, 33, 33]);
});

it('refuses an Invoice with plain lines that does not add up, before anything is written', function (Closure $invoice, string $why) {
    $recorded = recordedStripeInvoice('issue', $invoice());

    expect($recorded['requests'])->toBe([])
        ->and($recorded['error']['class'])->toBe('Rushing\Commerce\Exceptions\InvoiceDoesNotAddUp')
        ->and($recorded['error']['message'])->toContain($why);
})->with([
    'plain lines set on a Bill\'s Invoice without their amounts in the total' => [function () {
        $invoice = meteredInvoice();
        $invoice->lines = [InvoiceLine::for('Setup', Money::of(5000))];

        return $invoice;
    }, 'its total is 2900 and its lines come to 7900'],
    'a line amount that is not quantity x unit price' => [
        fn () => new Invoice('inv_1', new Customer('cus_1'), [], Money::of(100), lines: [new InvoiceLine('Consulting', 1.5, Money::of(15000), Money::of(100))]),
        'says 100, and its quantity x unit price is 22500',
    ],
    'a total that is not the sum of the plain lines' => [
        fn () => new Invoice('inv_1', new Customer('cus_1'), [], Money::of(4999), lines: [InvoiceLine::for('Setup', Money::of(5000))]),
        'its total is 4999 and its lines come to 5000',
    ],
    'a line in another currency than the invoice' => [
        fn () => new Invoice('inv_1', new Customer('cus_1'), [], Money::of(5000), lines: [InvoiceLine::for('Setup', Money::of(5000, 'EUR'))]),
        'is priced in EUR and amounts to EUR, on an invoice in USD',
    ],
    'a unit price in another currency than its amount' => [
        fn () => new Invoice('inv_1', new Customer('cus_1'), [], Money::of(5000), lines: [new InvoiceLine('Setup', 1, Money::of(5000, 'EUR'), Money::of(5000))]),
        'is priced in EUR and amounts to USD',
    ],
    'metered dollars on an invoice in a currency without cents' => [
        fn () => new Invoice('inv_1', new Customer('cus_1'), [new BillingLineItem('subscription', 'Base tier', 29.00)], Money::of(7900, 'JPY'), lines: [InvoiceLine::for('Setup', Money::of(5000, 'JPY'))]),
        'metered lines are fractional dollars and cannot be charged in JPY',
    ],
]);

it('refuses an Invoice with plain lines in another currency than the Stripe customer holds, having only read the customer', function () {
    $invoice = Invoice::forLines(new Customer('cus_1', 'Ada', 'ada@example.test'), [InvoiceLine::for('Setup', Money::of(5000, 'EUR'))], currency: 'EUR');
    $recorded = recordedStripeInvoice('issue', $invoice, ['customer' => 'cus_existing_9', 'customerCurrency' => 'usd']);

    expect($recorded['requests'])->toBe([
        ['method' => 'get', 'path' => '/v1/customers/cus_existing_9', 'params' => [], 'idempotencyKey' => null],
    ])
        ->and($recorded['error']['class'])->toBe('Rushing\Commerce\Exceptions\InvoiceDoesNotAddUp')
        ->and($recorded['error']['message'])->toContain('it is in EUR and the Stripe customer is billed in USD');
});

it('sends an Invoice of plain lines in its own currency, the invoice and every item alike', function (string $currency, ?string $held, int $unitPrice, string $described, int $amount) {
    $invoice = Invoice::forLines(
        customer: new Customer('cus_1', 'Ada', 'ada@example.test'),
        lines: [InvoiceLine::for('Consulting', Money::of($unitPrice, $currency), 1.5), InvoiceLine::for('Setup', Money::of($unitPrice, $currency))],
        billReference: 'invoice_8',
        currency: $currency,
    );
    $recorded = recordedStripeInvoice('issue', $invoice, ['customer' => 'cus_existing_9', 'customerCurrency' => $held]);
    $create = invoiceRequests($recorded)[0];
    $items = array_column(recordedItems($recorded), 'params');

    expect($create['path'])->toBe('/v1/invoices')
        ->and($create['params']['currency'])->toBe(strtolower($currency))
        ->and(array_column($items, 'currency'))->toBe([strtolower($currency), strtolower($currency)])
        ->and(array_column($items, 'description'))->toBe([$described, 'Setup'])
        ->and(array_column($items, 'amount'))->toBe([$amount, $unitPrice])
        ->and(recordedItemsTotal($recorded))->toBe($invoice->total->minorUnits);
})->with([
    'euros, for a customer already billed in euros' => ['EUR', 'eur', 15000, 'Consulting (1.5 × 150.00 EUR)', 22500],
    'euros, for a customer Stripe has never invoiced' => ['EUR', null, 15000, 'Consulting (1.5 × 150.00 EUR)', 22500],
    // No minor unit: 15000 is fifteen thousand yen, and is written so.
    'yen, a currency with no decimal places' => ['JPY', 'jpy', 15000, 'Consulting (1.5 × 15000 JPY)', 22500],
    'dinars, a currency with three' => ['KWD', null, 15000, 'Consulting (1.5 × 15.000 KWD)', 22500],
]);

it('creates a new customer for an Invoice of plain lines without asking its currency, there being none to differ', function () {
    $invoice = Invoice::forLines(new Customer('cus_1', 'Ada', 'ada@example.test'), [InvoiceLine::for('Setup', Money::of(5000, 'EUR'))], billReference: 'invoice_8', currency: 'EUR');

    expect(array_map(fn (array $r): string => $r['method'].' '.$r['path'], recordedStripeInvoice('issue', $invoice, ['customerCurrency' => null])['requests']))->toBe([
        'post /v1/customers',
        'post /v1/customers/cus_recorded_1',
        'post /v1/invoices',
        'post /v1/invoiceitems',
        'post /v1/invoices/in_recorded_1/send',
    ]);
});

it('marks an invoice paid outside Stripe', function () {
    $recorded = recordedStripeInvoice('paidOutside', 'in_recorded_1');

    expect($recorded['requests'])->toBe([
        ['method' => 'post', 'path' => '/v1/invoices/in_recorded_1/pay', 'params' => ['paid_out_of_band' => 'true'], 'idempotencyKey' => null],
    ])
        ->and($recorded['ref'])->toBe(['providerRef' => 'in_recorded_1', 'paid' => true, 'billReference' => 'bill_42', 'status' => 'paid', 'paidOutside' => true]);
});

it('says an invoice was paid outside Stripe when the answer is of an API version that no longer says so', function () {
    // 2025-03-31 (Basil) and later: `paid_out_of_band` is still the request parameter and no longer a field of the
    // invoice that comes back. The ref says paid outside because the adapter asked for it and Stripe did not refuse.
    $recorded = recordedStripeInvoice('paidOutside', 'in_basil_1');

    expect($recorded['requests'])->toBe([
        ['method' => 'post', 'path' => '/v1/invoices/in_basil_1/pay', 'params' => ['paid_out_of_band' => 'true'], 'idempotencyKey' => null],
    ])
        ->and($recorded['ref'])->toBe(['providerRef' => 'in_basil_1', 'paid' => true, 'billReference' => 'bill_42', 'status' => 'paid', 'paidOutside' => true]);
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
