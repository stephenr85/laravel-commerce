<?php

use Carbon\CarbonImmutable;
use Rushing\Commerce\Data\BillingLineItem;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Enums\InvoiceStatus;
use Rushing\Commerce\Exceptions\InvoiceDoesNotAddUp;

it('extends a plain line to whole minor units, rounding half away from zero', function (float $quantity, int $unitMinorUnits, int $expected) {
    expect(InvoiceLine::for('Work', Money::of($unitMinorUnits), $quantity)->amount->minorUnits)->toBe($expected);
})->with([
    'a single unit' => [1, 250000, 250000],
    'whole units' => [3, 1999, 5997],
    'an hour and a half' => [1.5, 15000, 22500],
    'a quarter hour' => [0.25, 12500, 3125],
    'half a cent rounds up' => [1.5, 33, 50],
    'under half a cent rounds down' => [0.3333, 100, 33],
    // 1.005 x 100 is 100.49999999999999 in floating point; on integers it is 100.5, and rounds to 101.
    'a product floating point gets wrong' => [1.005, 100, 101],
    'a tenth, which no float holds exactly' => [0.1, 12345, 1235],
    'a credit rounds away from zero too' => [-1.5, 33, -50],
    'the quantity is read to four places' => [1.00004, 1000000, 1000000],
]);

it('keeps the tax code and defaults to one unit', function () {
    $line = InvoiceLine::for('Hosting', Money::of(1999), taxCode: 'txcd_10701100');

    expect($line->quantity)->toBe(1.0)
        ->and($line->unitPrice->minorUnits)->toBe(1999)
        ->and($line->amount->minorUnits)->toBe(1999)
        ->and($line->taxCode)->toBe('txcd_10701100')
        ->and(InvoiceLine::for('Hosting', Money::of(1999))->taxCode)->toBeNull();
});

it('totals an Invoice of plain lines as the sum of their amounts', function () {
    $due = CarbonImmutable::parse('2027-01-15 23:59:59', 'UTC');
    $invoice = Invoice::forLines(
        customer: new Customer('cus_1'),
        lines: [
            InvoiceLine::for('Site build', Money::of(250000)),
            InvoiceLine::for('Consulting', Money::of(15000), 1.5),
            InvoiceLine::for('Odd minutes', Money::of(33), 1.5),
        ],
        dueDate: $due,
        note: 'Thank you.',
        billReference: 'invoice_7',
    );

    expect($invoice->total->minorUnits)->toBe(250000 + 22500 + 50)
        ->and($invoice->total->currency)->toBe('USD')
        ->and($invoice->lineItems)->toBe([])
        ->and($invoice->lines)->toHaveCount(3)
        ->and($invoice->status)->toBe(InvoiceStatus::Open)
        ->and($invoice->dueDate)->toBe($due)
        ->and($invoice->note)->toBe('Thank you.')
        ->and($invoice->billReference)->toBe('invoice_7');
});

it('refuses to total lines in a currency other than the Invoice\'s', function () {
    Invoice::forLines(new Customer('cus_1'), [InvoiceLine::for('Work', Money::of(100, 'EUR'))]);
})->throws(InvalidArgumentException::class);

it('leaves an Invoice built as before with no due date, plain lines or note', function () {
    $invoice = new Invoice('inv_1', new Customer('cus_1'), [new BillingLineItem('subscription', 'Base tier', 29.00)], Money::of(2900));

    expect($invoice->dueDate)->toBeNull()
        ->and($invoice->lines)->toBe([])
        ->and($invoice->note)->toBeNull();
});

it('keeps the due date, plain lines and note when the status changes', function () {
    $invoice = Invoice::forLines(new Customer('cus_1'), [InvoiceLine::for('Work', Money::of(100))], CarbonImmutable::parse('2027-01-15'), 'Thank you.');
    $paid = $invoice->withStatus(InvoiceStatus::Paid);

    expect($paid->status)->toBe(InvoiceStatus::Paid)
        ->and($paid->dueDate)->toBe($invoice->dueDate)
        ->and($paid->lines)->toBe($invoice->lines)
        ->and($paid->note)->toBe('Thank you.');
});

it('round-trips the additions through the data array, and reads a payload written before them', function () {
    $invoice = Invoice::forLines(new Customer('cus_1'), [InvoiceLine::for('Consulting', Money::of(15000), 1.5, 'txcd_1')], CarbonImmutable::parse('2027-01-15 23:59:59', 'UTC'), 'Thank you.');

    $array = $invoice->toArray();
    $read = Invoice::from($array);

    expect($array['lines'][0])->toMatchArray(['description' => 'Consulting', 'quantity' => 1.5, 'taxCode' => 'txcd_1'])
        ->and($array['lines'][0]['amount']['minorUnits'])->toBe(22500)
        ->and($read->lines[0])->toBeInstanceOf(InvoiceLine::class)
        ->and($read->lines[0]->amount->minorUnits)->toBe(22500)
        ->and($read->dueDate->getTimestamp())->toBe($invoice->dueDate->getTimestamp())
        ->and($read->note)->toBe('Thank you.');

    unset($array['dueDate'], $array['lines'], $array['note']);
    $before = Invoice::from($array);

    expect($before->dueDate)->toBeNull()
        ->and($before->lines)->toBe([])
        ->and($before->note)->toBeNull();
});

it('adds plain lines to a Bill\'s Invoice, their amounts onto the Bill\'s own total', function () {
    $bill = new Invoice('inv_1', new Customer('cus_1'), [new BillingLineItem('subscription', 'Base tier', 29.00)], Money::of(2900), billReference: 'bill_42', note: 'Thank you.');
    $mixed = $bill->withLines([InvoiceLine::for('Setup', Money::of(5000))])->withLines([InvoiceLine::for('Consulting', Money::of(15000), 1.5)]);

    expect($mixed->total->minorUnits)->toBe(2900 + 5000 + 22500)
        ->and($mixed->lineItems)->toBe($bill->lineItems)
        ->and(array_map(fn (InvoiceLine $line): string => $line->description, $mixed->lines))->toBe(['Setup', 'Consulting'])
        ->and($mixed->id)->toBe('inv_1')
        ->and($mixed->billReference)->toBe('bill_42')
        ->and($mixed->note)->toBe('Thank you.')
        // The Bill's Invoice itself is untouched.
        ->and($bill->total->minorUnits)->toBe(2900)
        ->and($bill->lines)->toBe([]);
});

it('refuses to add a plain line in another currency', function () {
    (new Invoice('inv_1', new Customer('cus_1'), [], Money::zero()))->withLines([InvoiceLine::for('Setup', Money::of(5000, 'EUR'))]);
})->throws(InvalidArgumentException::class, 'Cannot combine USD with EUR.');

it('charges the metered lines of an Invoice with plain lines so that everything sums to its total', function (array $meteredUsd, array $expected) {
    $bill = new Invoice(
        id: 'inv_1',
        customer: new Customer('cus_1'),
        lineItems: array_map(fn (float $usd): BillingLineItem => new BillingLineItem('per_token', 'Usage', $usd), $meteredUsd),
        total: Money::fromUsd(array_sum($meteredUsd)),
    );
    $invoice = $bill->withLines([InvoiceLine::for('Setup', Money::of(5000))]);

    expect($invoice->chargeableMeteredAmounts())->toBe($expected)
        ->and(array_sum($expected) + 5000)->toBe($invoice->total->minorUnits);
})->with([
    'lines that are whole cents' => [[29.00, 1.25], [2900, 125]],
    'a sub-cent line beside a whole one' => [[29.00, 0.004], [2900, 0]],
    'three thirds that lose a cent: it goes on the first of the largest' => [[0.333, 0.333, 0.333], [34, 33, 33]],
    'lines that each round up past the total: the largest gives the cent back' => [[0.006, 2.006, 0.006], [1, 200, 1]],
    'sub-cent lines that are a cent together' => [[0.004, 0.004, 0.004], [1, 0, 0]],
]);

it('has nothing metered to charge on an Invoice of plain lines that add up', function () {
    expect(Invoice::forLines(new Customer('cus_1'), [InvoiceLine::for('Consulting', Money::of(15000), 1.5)])->chargeableMeteredAmounts())->toBe([]);
});

it('refuses a total further from its lines than rounding explains', function () {
    $invoice = new Invoice('inv_1', new Customer('cus_1'), [new BillingLineItem('subscription', 'Base tier', 29.00)], Money::of(7902), lines: [InvoiceLine::for('Setup', Money::of(5000))]);

    $invoice->chargeableMeteredAmounts();
})->throws(InvoiceDoesNotAddUp::class, 'Invoice [inv_1] does not add up: its total is 7902 and its lines come to 7900.');

it('knows how many decimal places a currency has', function (string $currency, int $decimals) {
    expect(Money::of(100, $currency)->decimals())->toBe($decimals);
})->with([['USD', 2], ['EUR', 2], ['JPY', 0], ['KRW', 0], ['KWD', 3], ['usd', 2]]);
