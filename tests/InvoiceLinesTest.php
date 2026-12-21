<?php

use Carbon\CarbonImmutable;
use Rushing\Commerce\Data\BillingLineItem;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Enums\InvoiceStatus;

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
