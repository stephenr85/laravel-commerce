<?php

use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Quoting\Data\Quote;
use Rushing\Commerce\Quoting\Data\QuoteLine;
use Rushing\Commerce\Quoting\Data\QuoteLineSource;
use Rushing\Commerce\Quoting\Enums\QuoteLineSourceKind;

/**
 * Sourcing 09: a Quote as a value (ADR-0006, CONTEXT.md "Quoting"). Its customer view becomes InvoiceLines that pass
 * the Invoice's own check; nothing is stored.
 */
function qtThreeLines(string $currency = 'USD'): Quote
{
    return new Quote(
        merchantId: 'merchant-a',
        currency: $currency,
        lines: [
            QuoteLine::for('part', 'Intake assembly', Money::of(18999, $currency), 2, 'txcd_99999999', QuoteLineSource::supplierListing('0195f0a8-0000-7000-8000-000000000001')),
            QuoteLine::for('labour', 'Fitting', Money::of(9500, $currency), 1.5),
            QuoteLine::for('disposal', 'Disposal of old parts', Money::of(1250, $currency)),
        ],
    );
}

describe('the customer view', function () {
    it('turns a listing-sourced part, a labour line and a one-off into InvoiceLines the Invoice accepts, totalling the quote', function () {
        $quote = qtThreeLines();
        $lines = $quote->toInvoiceLines();

        $invoice = Invoice::forLines(new Customer('cust-1'), $lines, currency: $quote->currency);

        expect($lines)->toHaveCount(3)->each->toBeInstanceOf(InvoiceLine::class)
            ->and(array_map(fn (InvoiceLine $line) => $line->description, $lines))->toBe(['Intake assembly', 'Fitting', 'Disposal of old parts'])
            ->and($lines[0]->taxCode)->toBe('txcd_99999999')
            ->and($invoice->chargeableMeteredAmounts())->toBe([])
            ->and($quote->total())->toEqual(Money::of(37998 + 14250 + 1250, 'USD'))
            ->and($invoice->total)->toEqual($quote->total());
    });

    it('extends a fractional quantity as an InvoiceLine does: 1.5 x 0.33 is 50 cents, and as a credit -50', function () {
        $hours = QuoteLine::for('labour', 'Fitting', Money::of(33, 'USD'), 1.5);
        $credit = QuoteLine::for('credit', 'Goodwill', Money::of(-33, 'USD'), 1.5);

        expect($hours->amount)->toEqual(InvoiceLine::for('Fitting', Money::of(33, 'USD'), 1.5)->amount)
            ->and($hours->amount->minorUnits)->toBe(50)
            ->and($credit->amount->minorUnits)->toBe(-50)
            ->and($hours->toInvoiceLine())->toEqual(InvoiceLine::for('Fitting', Money::of(33, 'USD'), 1.5));

        $quote = new Quote('merchant-a', 'USD', [$hours, $credit]);
        $invoice = Invoice::forLines(new Customer('cust-1'), $quote->toInvoiceLines());

        expect($invoice->chargeableMeteredAmounts())->toBe([])
            ->and($invoice->total)->toEqual($quote->total())
            ->and($quote->total()->minorUnits)->toBe(0);
    });

    it('invoices a zero-decimal currency in whole units', function () {
        $quote = new Quote('merchant-a', 'jpy', [QuoteLine::for('labour', 'Fitting', Money::of(3333, 'JPY'), 1.5)]);
        $invoice = Invoice::forLines(new Customer('cust-1'), $quote->toInvoiceLines(), currency: 'JPY');

        expect($quote->currency)->toBe('JPY')
            ->and($quote->total()->minorUnits)->toBe(5000)
            ->and($invoice->chargeableMeteredAmounts())->toBe([])
            ->and($invoice->total)->toEqual($quote->total());
    });

    it('keeps line order and gives zero for a quote with no lines', function () {
        $empty = new Quote('merchant-a', 'EUR');

        expect($empty->total())->toEqual(Money::zero('EUR'))
            ->and($empty->toInvoiceLines())->toBe([]);
    });
});

describe('building a quote', function () {
    it('throws for a line in another currency than the quote', function () {
        new Quote('merchant-a', 'USD', [
            QuoteLine::for('part', 'Intake assembly', Money::of(18999, 'USD')),
            QuoteLine::for('freight', 'Freight', Money::of(2000, 'EUR')),
        ]);
    })->throws(InvalidQuote::class, 'EUR, on a quote in USD');

    it('throws for two lines with one key', function () {
        new Quote('merchant-a', 'USD', [
            QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD')),
            QuoteLine::for('labour', 'Diagnosis', Money::of(4000, 'USD')),
        ]);
    })->throws(InvalidQuote::class, '[labour]');

    it('throws for a blank key', function () {
        QuoteLine::for(' ', 'Fitting', Money::of(9500, 'USD'));
    })->throws(InvalidQuote::class, 'needs a key');

    it('throws for a currency that is not a three-letter code', function () {
        new Quote('merchant-a', 'US$');
    })->throws(InvalidQuote::class, 'three-letter');

    it('takes a lower-case code on a line or the quote as the same currency', function () {
        $quote = new Quote('merchant-a', 'usd', [QuoteLine::for('part', 'Intake assembly', new Money(18999, 'usd'))]);

        expect($quote->currency)->toBe('USD')
            ->and($quote->lines[0]->amount)->toEqual(Money::of(18999, 'USD'))
            ->and($quote->total())->toEqual(Money::of(18999, 'USD'));
    });

    it('refuses a line whose amount is not its quantity x unit amount, or whose amount is in another currency', function () {
        expect(fn () => new QuoteLine('labour', 'Fitting', 1.5, Money::of(33, 'USD'), Money::of(49, 'USD')))
            ->toThrow(InvalidQuote::class, 'says 49, and its quantity x unit amount is 50')
            ->and(fn () => new QuoteLine('labour', 'Fitting', 1, Money::of(33, 'USD'), Money::of(33, 'EUR')))
            ->toThrow(InvalidQuote::class, 'unit amount in USD and its amount in EUR');
    });
});

describe('a line changed after it was built', function () {
    it('is checked again by new Quote: a changed unit amount, amount or currency throws', function (Closure $change, string $message) {
        $line = QuoteLine::for('labour', 'Fitting', Money::of(33, 'USD'), 1.5);
        $change($line);

        expect(fn () => new Quote('merchant-a', 'USD', [$line]))->toThrow(InvalidQuote::class, $message);
    })->with([
        'unit amount raised' => [fn (QuoteLine $line) => $line->unitAmount->minorUnits = 44, 'says 50, and its quantity x unit amount is 66'],
        'amount lowered' => [fn (QuoteLine $line) => $line->amount->minorUnits = 49, 'says 49'],
        'amount in EUR' => [fn (QuoteLine $line) => $line->amount->currency = 'EUR', 'unit amount in USD and its amount in EUR'],
        'both in EUR' => [function (QuoteLine $line) {
            $line->unitAmount->currency = 'EUR';
            $line->amount->currency = 'EUR';
        }, 'EUR, on a quote in USD'],
    ]);

    it('cannot have its quantity or its Money replaced', function () {
        $line = QuoteLine::for('labour', 'Fitting', Money::of(33, 'USD'), 1.5);

        expect(fn () => $line->quantity = 2)->toThrow(Error::class, 'readonly')
            ->and(fn () => $line->amount = Money::of(66, 'USD'))->toThrow(Error::class, 'readonly');
    });

    it('is checked again by Quote::from, given the changed line itself', function () {
        $line = QuoteLine::for('labour', 'Fitting', Money::of(33, 'USD'), 1.5);
        $line->unitAmount->minorUnits = 44;

        Quote::from(['merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [$line]]);
    })->throws(InvalidQuote::class, 'quantity x unit amount is 66');

    it('leaves a quote built before the change as it was checked', function () {
        $line = QuoteLine::for('labour', 'Fitting', Money::of(33, 'USD'), 1.5);
        $quote = new Quote('merchant-a', 'USD', [$line]);

        $line->unitAmount->minorUnits = 44;
        $line->amount->currency = 'EUR';

        expect($quote->lines[0]->unitAmount)->toEqual(Money::of(33, 'USD'))
            ->and($quote->total())->toEqual(Money::of(50, 'USD'))
            ->and(Invoice::forLines(new Customer('cust-1'), $quote->toInvoiceLines())->chargeableMeteredAmounts())->toBe([]);
    });

    it('hands out Money of its own: changing an exported line or total leaves the quote and the next projection as they were', function () {
        $quote = qtThreeLines();

        $exported = $quote->toInvoiceLines();
        $exported[1]->amount->minorUnits = 1;
        $exported[1]->unitPrice->currency = 'EUR';
        $quote->total()->minorUnits = 7;

        $again = $quote->toInvoiceLines();

        expect($quote->total())->toEqual(Money::of(53498, 'USD'))
            ->and($quote->lines[1]->amount)->toEqual(Money::of(14250, 'USD'))
            ->and($again[1]->amount)->toEqual(Money::of(14250, 'USD'))
            ->and($again[1]->unitPrice)->toEqual(Money::of(9500, 'USD'))
            ->and(Invoice::forLines(new Customer('cust-1'), $again)->total)->toEqual($quote->total());
    });
});

describe('a quote read from data', function () {
    it('throws for a duplicate key or a line in another currency, from an array and from a JSON string', function (array $payload, string $message, bool $asJson) {
        expect(fn () => Quote::from($asJson ? json_encode($payload) : $payload))->toThrow(InvalidQuote::class, $message);
    })->with([
        'duplicate key' => [[
            'merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [
                ['key' => 'labour', 'description' => 'Fitting', 'quantity' => 1, 'unitAmount' => ['minorUnits' => 9500, 'currency' => 'USD'], 'amount' => ['minorUnits' => 9500, 'currency' => 'USD']],
                ['key' => 'labour', 'description' => 'Diagnosis', 'quantity' => 1, 'unitAmount' => ['minorUnits' => 4000, 'currency' => 'USD'], 'amount' => ['minorUnits' => 4000, 'currency' => 'USD']],
            ],
        ], '[labour]'],
        'line in another currency' => [[
            'merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [
                ['key' => 'freight', 'description' => 'Freight', 'quantity' => 1, 'unitAmount' => ['minorUnits' => 2000, 'currency' => 'EUR'], 'amount' => ['minorUnits' => 2000, 'currency' => 'EUR']],
            ],
        ], 'EUR, on a quote in USD'],
    ])->with(['as an array' => false, 'as a JSON string' => true]);
});

describe('a line\'s source', function () {
    it('names a supplier listing, a catalog item or none, and none by default', function () {
        expect(QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD'))->source->kind)->toBe(QuoteLineSourceKind::None)
            ->and(QuoteLineSource::supplierListing('l-1'))->kind->toBe(QuoteLineSourceKind::SupplierListing)->id->toBe('l-1')
            ->and(QuoteLineSource::catalogItem('i-1'))->kind->toBe(QuoteLineSourceKind::CatalogItem)->id->toBe('i-1')
            ->and(array_map(fn (QuoteLineSourceKind $kind) => $kind->value, QuoteLineSourceKind::cases()))->toBe(['supplier_listing', 'catalog_item', 'none']);
    });

    it('refuses a listing or item source with no id, and a none source with one', function () {
        expect(fn () => new QuoteLineSource(QuoteLineSourceKind::SupplierListing))->toThrow(InvalidQuote::class, 'needs the id')
            ->and(fn () => new QuoteLineSource(QuoteLineSourceKind::CatalogItem, ''))->toThrow(InvalidQuote::class, 'needs the id')
            ->and(fn () => new QuoteLineSource(QuoteLineSourceKind::None, 'x'))->toThrow(InvalidQuote::class, 'takes no id');
    });

    it('spells no source one way: an empty id on a none source is null', function () {
        $empty = new QuoteLineSource(QuoteLineSourceKind::None, '');
        $read = QuoteLineSource::from(['kind' => 'none', 'id' => '']);

        expect($empty->toArray())->toBe(['kind' => 'none', 'id' => null])
            ->and($read->toArray())->toBe(['kind' => 'none', 'id' => null])
            ->and(QuoteLineSource::none()->toArray())->toBe(['kind' => 'none', 'id' => null])
            ->and((new QuoteLineSource)->toArray())->toBe(['kind' => 'none', 'id' => null]);
    });

    it('does not reach the InvoiceLine', function () {
        $line = qtThreeLines()->toInvoiceLines()[0];

        expect(array_keys($line->toArray()))->toBe(['description', 'quantity', 'unitPrice', 'amount', 'taxCode']);
    });
});

describe('as data', function () {
    it('round-trips a quote, its lines, their sources and the host\'s attributes untouched', function () {
        $attributes = ['reference' => 'R-1042', 'notes' => ['first' => 'Call before 5', 'second' => null], 'count' => 3, 'ratio' => 0.5, 'flag' => false];
        $quote = new Quote('merchant-a', 'USD', qtThreeLines()->lines, $attributes);

        $array = $quote->toArray();
        $back = Quote::from($array);

        expect($array['attributes'])->toBe($attributes)
            ->and($back->attributes)->toBe($attributes)
            ->and($back->toArray())->toBe($array)
            ->and($back->total())->toEqual($quote->total())
            ->and($back->lines[0]->source->toArray())->toBe(['kind' => 'supplier_listing', 'id' => '0195f0a8-0000-7000-8000-000000000001'])
            ->and($back->lines[1]->source->kind)->toBe(QuoteLineSourceKind::None)
            ->and(Quote::from(json_decode(json_encode($array), true))->toArray())->toBe($array);
    });

    it('refuses an array whose line amount was altered', function () {
        $array = qtThreeLines()->toArray();
        $array['lines'][1]['amount']['minorUnits'] = 14249;

        Quote::from($array);
    })->throws(InvalidQuote::class, 'says 14249');
});
