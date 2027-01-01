<?php

use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidFeeTemplate;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Exceptions\InvalidRollUp;
use Rushing\Commerce\Exceptions\RollUpCurrencyMismatch;
use Rushing\Commerce\Exceptions\RollUpNested;
use Rushing\Commerce\Exceptions\RollUpOutOfRange;
use Rushing\Commerce\Exceptions\RollUpTargetAmbiguous;
use Rushing\Commerce\Exceptions\RollUpTargetMissing;
use Rushing\Commerce\Exceptions\RollUpTaxCodeMismatch;
use Rushing\Commerce\Quoting\Data\Quote;
use Rushing\Commerce\Quoting\Data\QuoteLine;
use Rushing\Commerce\Quoting\Data\QuoteLineSource;
use Rushing\Commerce\Quoting\Models\FeeTemplate;
use Schemastud\DataSchemas\Generators\JsonSchemaGenerator;

/**
 * Sourcing 10: roll-ups and fee templates (ADR-0006, CONTEXT.md "Roll-up", "Fee template"). A rolled-in line leaves
 * the customer view and lifts its target, which shows at quantity 1; the three totals stay equal and the Invoice's
 * own check passes.
 */
function ruInvoice(Quote $quote): Invoice
{
    return Invoice::forLines(new Customer('cust-1'), $quote->toInvoiceLines(), currency: $quote->currency);
}

function ruPartsSuppliesFee(): Quote
{
    return new Quote('merchant-a', 'USD', [
        QuoteLine::for('parts', 'Replacement part', Money::of(1000, 'USD'), 2, source: QuoteLineSource::catalogItem('0195f0a8-0000-7000-8000-00000000000a')),
        QuoteLine::for('supplies', 'Shop supplies', Money::of(500, 'USD')),
        QuoteLine::for('env-fee', 'Environmental fee', Money::of(1, 'USD'), rollsInto: 'supplies'),
    ]);
}

describe('the customer view', function () {
    it('shows two $10 parts and a $0.01 fee rolled into shop supplies as the parts and one supplies line of its amount plus $0.01, and the Invoice accepts it', function () {
        $quote = ruPartsSuppliesFee();
        $view = $quote->customerLines();
        $invoice = ruInvoice($quote);

        expect(array_map(fn (QuoteLine $l) => [$l->key, $l->quantity, $l->unitAmount->minorUnits, $l->amount->minorUnits, $l->rollsInto], $view))->toBe([
            ['parts', 2.0, 1000, 2000, null],
            ['supplies', 1.0, 501, 501, null],
        ])
            ->and(array_map(fn (InvoiceLine $l) => [$l->description, $l->amount->minorUnits], $quote->toInvoiceLines()))->toBe([
                ['Replacement part', 2000],
                ['Shop supplies', 501],
            ])
            ->and($invoice->chargeableMeteredAmounts())->toBe([])
            ->and($invoice->total->minorUnits)->toBe(2501);
    });

    it('shows a $0.01 fee rolled into the two $10 parts as one line at quantity 1 of $20.01, never 2 x $10.005', function () {
        $quote = new Quote('merchant-a', 'USD', [
            QuoteLine::for('parts', 'Replacement part', Money::of(1000, 'USD'), 2),
            QuoteLine::for('env-fee', 'Environmental fee', Money::of(1, 'USD'), rollsInto: 'parts'),
        ]);
        [$parts] = $quote->customerLines();
        $invoice = ruInvoice($quote);

        expect($quote->customerLines())->toHaveCount(1)
            ->and($parts->quantity)->toBe(1.0)
            ->and($parts->unitAmount)->toEqual(Money::of(2001, 'USD'))
            ->and($parts->amount)->toEqual(Money::of(2001, 'USD'))
            ->and($invoice->lines[0]->quantity)->toBe(1.0)
            ->and($invoice->chargeableMeteredAmounts())->toBe([])
            ->and($invoice->total)->toEqual(Money::of(2001, 'USD'));
    });

    it('shows a fee rolled into a 1.5-quantity line as that line at quantity 1, whatever the rounding of the line', function () {
        // 1.5 x 0.33 extends to 0.50 (half away from zero); with 0.07 rolled in it is one line of 0.57.
        $quote = new Quote('merchant-a', 'USD', [
            QuoteLine::for('labour', 'Fitting', Money::of(33, 'USD'), 1.5),
            QuoteLine::for('handling', 'Handling', Money::of(7, 'USD'), rollsInto: 'labour'),
        ]);
        [$labour] = $quote->customerLines();

        expect($labour->quantity)->toBe(1.0)
            ->and($labour->description)->toBe('Fitting')
            ->and($labour->unitAmount->minorUnits)->toBe(57)
            ->and($labour->amount->minorUnits)->toBe(57)
            ->and(ruInvoice($quote)->chargeableMeteredAmounts())->toBe([]);
    });

    it('sums several roll-ups into one line, credits included, and leaves a line nothing rolls into as entered', function () {
        $quote = new Quote('merchant-a', 'USD', [
            QuoteLine::for('service', 'General service', Money::of(4999, 'USD'), taxCode: 'txcd_20030000'),
            QuoteLine::for('fee-a', 'Filing fee', Money::of(250, 'USD'), taxCode: 'txcd_20030000', rollsInto: 'service'),
            QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD'), 1.5),
            QuoteLine::for('fee-b', 'Courtesy', Money::of(-100, 'USD'), taxCode: 'txcd_20030000', rollsInto: 'service'),
        ]);
        $view = $quote->customerLines();

        expect(array_map(fn (QuoteLine $l) => [$l->key, $l->amount->minorUnits], $view))->toBe([['service', 5149], ['labour', 14250]])
            ->and($view[0]->taxCode)->toBe('txcd_20030000')
            ->and($view[1]->toArray())->toBe($quote->lines[2]->toArray());
    });

    it('keeps the customer total, the shop total and the invoice total equal', function (Quote $quote) {
        $customer = array_reduce($quote->customerLines(), fn (int $sum, QuoteLine $l) => $sum + $l->amount->minorUnits, 0);
        $shop = array_reduce($quote->shopLines(), fn (int $sum, QuoteLine $l) => $sum + $l->amount->minorUnits, 0);
        $invoice = ruInvoice($quote);

        expect($customer)->toBe($shop)
            ->and($shop)->toBe($quote->total()->minorUnits)
            ->and($invoice->total)->toEqual($quote->total())
            ->and($invoice->chargeableMeteredAmounts())->toBe([]);
    })->with([
        'a fee into supplies' => fn () => ruPartsSuppliesFee(),
        'fees into a fractional line' => fn () => new Quote('merchant-a', 'USD', [
            QuoteLine::for('labour', 'Fitting', Money::of(3333, 'USD'), 2.25),
            QuoteLine::for('a', 'Handling', Money::of(1, 'USD'), 3, rollsInto: 'labour'),
            QuoteLine::for('b', 'Disposal', Money::of(33, 'USD'), 1.5, rollsInto: 'labour'),
        ]),
        'zero-decimal' => fn () => new Quote('merchant-a', 'JPY', [
            QuoteLine::for('labour', 'Fitting', Money::of(3333, 'JPY'), 1.5),
            QuoteLine::for('fee', 'Handling', Money::of(1, 'JPY'), rollsInto: 'labour'),
        ]),
        'no roll-ups' => fn () => new Quote('merchant-a', 'USD', [
            QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD'), 1.5),
            QuoteLine::for('disposal', 'Disposal of old parts', Money::of(1250, 'USD')),
        ]),
    ]);

    it('keeps every line as entered in the shop view, rolled-in lines and their sources included', function () {
        $quote = ruPartsSuppliesFee();
        $shop = $quote->shopLines();

        expect(array_map(fn (QuoteLine $l) => [$l->key, $l->quantity, $l->amount->minorUnits, $l->rollsInto], $shop))->toBe([
            ['parts', 2.0, 2000, null],
            ['supplies', 1.0, 500, null],
            ['env-fee', 1.0, 1, 'supplies'],
        ])
            ->and($shop[0]->source->id)->toBe('0195f0a8-0000-7000-8000-00000000000a')
            ->and($shop[0])->not->toBe($quote->lines[0]);
    });

    it('carries no source to the Customer, on a plain line or a target, serialized too, while the shop view keeps them', function () {
        $listing = '0195f0a8-0000-7000-8000-0000000000b1';
        $item = '0195f0a8-0000-7000-8000-00000000000a';
        $quote = new Quote('merchant-a', 'USD', [
            QuoteLine::for('parts', 'Replacement part', Money::of(1000, 'USD'), 2, source: QuoteLineSource::catalogItem($item)),
            QuoteLine::for('supplies', 'Shop supplies', Money::of(500, 'USD'), source: QuoteLineSource::supplierListing($listing)),
            QuoteLine::for('env-fee', 'Environmental fee', Money::of(1, 'USD'), source: QuoteLineSource::supplierListing($listing), rollsInto: 'supplies'),
        ]);
        $view = $quote->customerLines();
        $serialized = json_encode(array_map(fn (QuoteLine $l) => $l->toArray(), $view));

        expect(array_map(fn (QuoteLine $l) => $l->source->toArray(), $view))->toBe([
            ['kind' => 'none', 'id' => null],
            ['kind' => 'none', 'id' => null],
        ])
            ->and($serialized)->not->toContain($listing)->not->toContain($item)->not->toContain('catalog_item')->not->toContain('supplier_listing')
            ->and(array_map(fn (QuoteLine $l) => $l->source->id, $quote->shopLines()))->toBe([$item, $listing, $listing])
            ->and(json_encode(array_map(fn (QuoteLine $l) => $l->toArray(), $quote->shopLines())))->toContain($listing)
            ->and($view[0]->amount->minorUnits)->toBe(2000)
            ->and($view[1]->amount->minorUnits)->toBe(501);
    });

    it('hands out Money of its own in both views', function () {
        $quote = ruPartsSuppliesFee();
        $quote->customerLines()[1]->amount->minorUnits = 1;
        $quote->shopLines()[1]->amount->minorUnits = 1;

        expect($quote->customerLines()[1]->amount->minorUnits)->toBe(501)
            ->and($quote->lines[1]->amount->minorUnits)->toBe(500);
    });
});

describe('the roll-up rules', function () {
    it('refuses a roll-up into a missing key', function () {
        new Quote('merchant-a', 'USD', [
            QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD')),
            QuoteLine::for('fee', 'Handling', Money::of(100, 'USD'), rollsInto: 'supplies'),
        ]);
    })->throws(RollUpTargetMissing::class, 'Quote line [fee] rolls into [supplies]');

    it('refuses a roll-up into a line that rolls in itself, in either order', function (array $order) {
        $lines = [
            'a' => QuoteLine::for('service', 'General service', Money::of(1000, 'USD')),
            'b' => QuoteLine::for('handling', 'Handling', Money::of(100, 'USD'), rollsInto: 'service'),
            'c' => QuoteLine::for('fee', 'Filing fee', Money::of(10, 'USD'), rollsInto: 'handling'),
        ];

        new Quote('merchant-a', 'USD', array_map(fn ($k) => $lines[$k], $order));
    })->with([[['a', 'b', 'c']], [['c', 'b', 'a']]])->throws(RollUpNested::class, 'a roll-up is one level deep');

    it('refuses a cycle and a line that rolls into itself', function (array $lines) {
        new Quote('merchant-a', 'USD', $lines);
    })->with([
        'a cycle' => [[
            QuoteLine::for('a', 'One', Money::of(1, 'USD'), rollsInto: 'b'),
            QuoteLine::for('b', 'Two', Money::of(1, 'USD'), rollsInto: 'a'),
        ]],
        'itself' => [[QuoteLine::for('a', 'One', Money::of(1, 'USD'), rollsInto: 'a')]],
    ])->throws(RollUpNested::class);

    it('refuses a roll-up across currencies as that, before the quote currency', function () {
        new Quote('merchant-a', 'USD', [
            QuoteLine::for('service', 'General service', Money::of(1000, 'USD')),
            QuoteLine::for('fee', 'Handling', Money::of(100, 'EUR'), rollsInto: 'service'),
        ]);
    })->throws(RollUpCurrencyMismatch::class, 'Quote line [fee] is in EUR and rolls into [service], in USD');

    it('refuses a roll-up across tax codes, no tax code counting as one of its own', function (?string $line, ?string $target) {
        new Quote('merchant-a', 'USD', [
            QuoteLine::for('service', 'General service', Money::of(1000, 'USD'), taxCode: $target),
            QuoteLine::for('fee', 'Handling', Money::of(100, 'USD'), taxCode: $line, rollsInto: 'service'),
        ]);
    })->with([
        'two codes' => ['txcd_10000000', 'txcd_20030000'],
        'a code into none' => ['txcd_10000000', null],
        'none into a code' => [null, 'txcd_20030000'],
    ])->throws(RollUpTaxCodeMismatch::class);

    it('gives each rule its own exception, each an InvalidRollUp and an InvalidQuote', function () {
        foreach ([RollUpTargetMissing::class, RollUpNested::class, RollUpCurrencyMismatch::class, RollUpTaxCodeMismatch::class] as $class) {
            expect(is_subclass_of($class, InvalidRollUp::class))->toBeTrue()
                ->and(is_subclass_of($class, InvalidQuote::class))->toBeTrue();
        }
    });

    it('checks the roll-ups of lines given as arrays and as JSON through Quote::from', function (string $case, bool $json) {
        $missing = [
            'merchantId' => 'merchant-a', 'currency' => 'USD', 'attributes' => [],
            'lines' => [[
                'key' => 'fee', 'description' => 'Handling', 'quantity' => 1,
                'unitAmount' => ['minorUnits' => 100, 'currency' => 'USD'], 'amount' => ['minorUnits' => 100, 'currency' => 'USD'],
                'taxCode' => null, 'source' => ['kind' => 'none', 'id' => null], 'rollsInto' => 'supplies',
            ]],
        ];
        $nested = ruPartsSuppliesFee()->toArray();
        $nested['lines'][1]['rollsInto'] = 'parts'; // supplies takes env-fee and now rolls into parts
        $tax = ruPartsSuppliesFee()->toArray();
        $tax['lines'][2]['taxCode'] = 'txcd_10000000';
        $currency = ruPartsSuppliesFee()->toArray();
        $currency['lines'][2]['unitAmount']['currency'] = 'EUR'; // both Money of the fee, so the line itself is sound
        $currency['lines'][2]['amount']['currency'] = 'EUR';
        $self = ruPartsSuppliesFee()->toArray();
        $self['lines'][2]['rollsInto'] = 'env-fee';
        $cycle = ruPartsSuppliesFee()->toArray();
        $cycle['lines'][1]['rollsInto'] = 'env-fee'; // supplies -> env-fee -> supplies
        $cycle['lines'][0]['rollsInto'] = null;

        [$payload, $exception] = [
            'missing' => [$missing, RollUpTargetMissing::class],
            'nested' => [$nested, RollUpNested::class],
            'self' => [$self, RollUpNested::class],
            'cycle' => [$cycle, RollUpNested::class],
            'currency' => [$currency, RollUpCurrencyMismatch::class],
            'tax code' => [$tax, RollUpTaxCodeMismatch::class],
        ][$case];

        expect(fn () => Quote::from($json ? json_encode($payload) : $payload))->toThrow($exception);
    })->with(['missing', 'nested', 'self', 'cycle', 'currency', 'tax code'])->with(['array' => false, 'JSON' => true]);

    it('names a cross-currency roll-up through Quote::from as that, not as the quote currency', function (bool $json) {
        $payload = ruPartsSuppliesFee()->toArray();
        $payload['lines'][2]['unitAmount']['currency'] = 'EUR';
        $payload['lines'][2]['amount']['currency'] = 'EUR';

        expect(fn () => Quote::from($json ? json_encode($payload) : $payload))
            ->toThrow(RollUpCurrencyMismatch::class, 'Quote line [env-fee] is in EUR and rolls into [supplies], in USD');
    })->with(['array' => false, 'raw JSON' => true]);

    it('refuses a roll-up whose sum an InvoiceLine could not extend, and takes one at the limit', function () {
        $limit = Quote::ROLL_UP_LIMIT;
        $big = fn (int $a, int $b) => new Quote('merchant-a', 'USD', [
            QuoteLine::for('service', 'General service', Money::of($a, 'USD')),
            QuoteLine::for('fee', 'Handling', Money::of($b, 'USD'), rollsInto: 'service'),
        ]);

        expect(fn () => $big(250_000_000_000_000, 250_000_000_000_000))->toThrow(RollUpOutOfRange::class, 'Quote line [service]')
            ->and(fn () => $big(-250_000_000_000_000, -250_000_000_000_000))->toThrow(RollUpOutOfRange::class)
            ->and(fn () => $big($limit, 1))->toThrow(RollUpOutOfRange::class)
            ->and(RollUpOutOfRange::class)->toExtend(InvalidRollUp::class);

        $atLimit = $big($limit - 1, 1);
        $invoice = ruInvoice($atLimit);

        expect($atLimit->customerLines()[0]->amount->minorUnits)->toBe($limit)
            ->and($invoice->total->minorUnits)->toBe($limit)
            ->and($invoice->chargeableMeteredAmounts())->toBe([]);
    });

    it('round-trips rollsInto through an array and JSON, and reads an empty key as none', function () {
        $quote = ruPartsSuppliesFee();

        expect(Quote::from($quote->toArray())->toArray())->toBe($quote->toArray())
            ->and(Quote::from($quote->toJson())->lines[2]->rollsInto)->toBe('supplies')
            ->and(QuoteLine::for('a', 'One', Money::of(1, 'USD'), rollsInto: '')->rollsInto)->toBeNull();
    });

    it('carries rollsInto through a rebuilt line, and re-checks one written to before the quote is built', function () {
        $line = QuoteLine::for('fee', 'Handling', Money::of(1, 'USD'), rollsInto: 'supplies');
        $supplies = QuoteLine::for('supplies', 'Shop supplies', Money::of(500, 'USD'));

        expect($line->rebuilt()->rollsInto)->toBe('supplies');

        $line->rollsInto = 'nowhere';

        expect(fn () => new Quote('merchant-a', 'USD', [$supplies, $line]))->toThrow(RollUpTargetMissing::class, '[nowhere]');

        $line->rollsInto = 'fee';

        expect(fn () => new Quote('merchant-a', 'USD', [$supplies, $line]))->toThrow(RollUpNested::class);
    });

    it('keeps the quote it built as checked when a line given to it is written to afterwards', function () {
        $fee = QuoteLine::for('fee', 'Handling', Money::of(1, 'USD'), rollsInto: 'supplies');
        $quote = new Quote('merchant-a', 'USD', [QuoteLine::for('supplies', 'Shop supplies', Money::of(500, 'USD')), $fee]);

        $fee->rollsInto = null;

        expect($quote->lines[1]->rollsInto)->toBe('supplies')
            ->and($quote->customerLines())->toHaveCount(1);
    });

    it('is commerce/quote-line v2 and commerce/quote v2, reads a v1 payload with rollsInto null, and does not require it', function () {
        $v1Line = [
            'key' => 'labour', 'description' => 'Fitting', 'quantity' => 1.5,
            'unitAmount' => ['minorUnits' => 9500, 'currency' => 'USD'], 'amount' => ['minorUnits' => 14250, 'currency' => 'USD'],
            'taxCode' => null, 'source' => ['kind' => 'none', 'id' => null],
        ];
        $v1Quote = ['merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [$v1Line], 'attributes' => []];
        $lineSchema = (new JsonSchemaGenerator)->generate(new ReflectionClass(QuoteLine::class));
        $quoteSchema = (new JsonSchemaGenerator)->generate(new ReflectionClass(Quote::class));

        expect(QuoteLine::schemaVersion())->toBeGreaterThanOrEqual(2)
            ->and(Quote::schemaVersion())->toBeGreaterThanOrEqual(2)
            ->and(QuoteLine::from($v1Line)->rollsInto)->toBeNull()
            ->and(Quote::from($v1Quote)->lines[0]->rollsInto)->toBeNull()
            ->and(Quote::from(json_encode($v1Quote))->customerLines()[0]->amount->minorUnits)->toBe(14250)
            ->and($lineSchema['properties'])->toHaveKey('rollsInto')
            ->and($lineSchema['required'])->not->toContain('rollsInto')
            ->and($quoteSchema['properties']['lines']['items']['$ref'])->toEndWith('/commerce/quote-line/'.QuoteLine::schemaVersion());
    });

    it('re-checks a rebuilt line whose Money was written to before the quote was built', function () {
        $fee = QuoteLine::for('fee', 'Handling', Money::of(100, 'USD'), rollsInto: 'service');
        $fee->unitAmount->currency = 'EUR';
        $fee->amount->currency = 'EUR';

        new Quote('merchant-a', 'USD', [QuoteLine::for('service', 'General service', Money::of(1000, 'USD')), $fee]);
    })->throws(RollUpCurrencyMismatch::class);
});

describe('a fee template', function () {
    function ruTemplate(array $attributes = []): FeeTemplate
    {
        return FeeTemplate::query()->create($attributes + [
            'merchant_id' => 'merchant-a',
            'name' => 'environmental',
            'description' => 'Environmental fee',
            'amount' => Money::of(1, 'USD'),
            'tax_code' => null,
            'rolls_into_name' => 'Shop supplies',
        ]);
    }

    it('rolls into the line it names by default, and the quote shows it inside that line', function () {
        $template = ruTemplate();
        $lines = [
            QuoteLine::for('parts', 'Replacement part', Money::of(1000, 'USD'), 2),
            QuoteLine::for('supplies', 'Shop supplies', Money::of(500, 'USD')),
        ];
        $fee = $template->fresh()->toQuoteLine('env-fee', $lines);
        $quote = new Quote('merchant-a', 'USD', [...$lines, $fee]);

        expect($fee->rollsInto)->toBe('supplies')
            ->and($fee->description)->toBe('Environmental fee')
            ->and($fee->quantity)->toBe(1.0)
            ->and($fee->amount)->toEqual(Money::of(1, 'USD'))
            ->and($quote->customerLines()[1]->amount->minorUnits)->toBe(501)
            ->and(ruInvoice($quote)->chargeableMeteredAmounts())->toBe([]);
    });

    it('shows as a line of its own when it names no line', function () {
        $fee = ruTemplate(['rolls_into_name' => null, 'tax_code' => 'txcd_20030000', 'amount' => Money::of(2500, 'USD')])
            ->fresh()->toQuoteLine('callout');
        $quote = new Quote('merchant-a', 'USD', [QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD')), $fee]);

        expect($fee->rollsInto)->toBeNull()
            ->and($fee->taxCode)->toBe('txcd_20030000')
            ->and(array_map(fn (QuoteLine $l) => [$l->key, $l->amount->minorUnits], $quote->customerLines()))->toBe([['labour', 9500], ['callout', 2500]]);
    });

    it('skips a line that itself rolls in when finding its target, and throws when the quote has no such line', function () {
        $template = ruTemplate();
        $rolled = QuoteLine::for('x', 'Shop supplies', Money::of(1, 'USD'), rollsInto: 'supplies');

        expect($template->toQuoteLine('fee', [$rolled, QuoteLine::for('supplies', 'Shop supplies', Money::of(500, 'USD'))])->rollsInto)->toBe('supplies')
            ->and(fn () => $template->toQuoteLine('fee', [QuoteLine::for('labour', 'Fitting', Money::of(9500, 'USD'))]))
            ->toThrow(RollUpTargetMissing::class, 'Fee template [environmental] rolls into the line [Shop supplies]')
            ->and(fn () => $template->toQuoteLine('fee'))->toThrow(RollUpTargetMissing::class);
    });

    it('refuses two lines of its description that could take it, in either order, rather than pick by order', function (bool $reversed) {
        $template = ruTemplate();
        $lines = [
            QuoteLine::for('supplies-a', 'Shop supplies', Money::of(500, 'USD')),
            QuoteLine::for('supplies-b', 'Shop supplies', Money::of(700, 'USD'), taxCode: 'txcd_20030000'),
        ];
        $lines = $reversed ? array_reverse($lines) : $lines;

        expect(fn () => $template->toQuoteLine('fee', $lines))
            ->toThrow(RollUpTargetAmbiguous::class, '2 lines are so described')
            ->and(RollUpTargetAmbiguous::class)->toExtend(InvalidRollUp::class)
            ->and(RollUpTargetAmbiguous::class)->not->toExtend(RollUpTargetMissing::class);
    })->with(['in order' => false, 'reversed' => true]);

    it('stores the amount as whole minor units and an upper-case code, and reads fresh Money every time', function () {
        $template = ruTemplate(['amount' => new Money(1250, 'eur')]);
        $fresh = $template->fresh();

        expect($fresh->amount_minor_units)->toBe(1250)
            ->and($fresh->currency)->toBe('EUR')
            ->and($fresh->amount)->toEqual(Money::of(1250, 'EUR'))
            ->and($fresh->amount)->not->toBe($fresh->amount);

        $fresh->amount_minor_units = '1300';
        $fresh->save();

        expect($fresh->fresh()->amount_minor_units)->toBe(1300);
    });

    it('refuses an amount that is not whole minor units or a code that is not three upper-case letters', function (array $columns, string $message) {
        $template = new FeeTemplate(['merchant_id' => 'merchant-a', 'name' => 'n', 'description' => 'd'] + $columns);

        expect(fn () => $template->save())->toThrow(InvalidFeeTemplate::class, $message)
            ->and(FeeTemplate::query()->count())->toBe(0);
    })->with([
        'a float' => [['amount_minor_units' => 12.5, 'currency' => 'USD'], 'integer'],
        'a decimal string' => [['amount_minor_units' => '12.50', 'currency' => 'USD'], 'integer'],
        'none' => [['currency' => 'USD'], 'integer'],
        'lower-case' => [['amount_minor_units' => 100, 'currency' => 'usd'], 'upper-case'],
        'four letters' => [['amount_minor_units' => 100, 'currency' => 'USDX'], 'upper-case'],
        'a trailing newline' => [['amount_minor_units' => 100, 'currency' => "USD\n"], 'upper-case'],
    ]);

    it('refuses a non-Money amount', function () {
        new FeeTemplate(['amount' => 12.5]);
    })->throws(InvalidArgumentException::class, 'Money');

    it('refuses a blank merchant, name or description, and stores an empty tax code and roll-into name as none', function () {
        foreach (['merchant_id', 'name', 'description'] as $column) {
            expect(fn () => ruTemplate([$column => ' ']))->toThrow(InvalidFeeTemplate::class, $column);
        }

        $template = ruTemplate(['tax_code' => '', 'rolls_into_name' => ''])->fresh();

        expect($template->tax_code)->toBeNull()
            ->and($template->rolls_into_name)->toBeNull();
    });

    it('writes the amount and its currency together, so two edits never mix them', function () {
        $template = ruTemplate();
        $a = FeeTemplate::query()->find($template->id);
        $b = FeeTemplate::query()->find($template->id);

        $a->amount = Money::of(999, 'JPY');
        $a->save();
        $b->amount_minor_units = 5;
        $b->save();

        expect($template->fresh()->amount)->toEqual(Money::of(5, 'USD'));
    });

    it('keeps one template of a name for each Merchant', function () {
        ruTemplate();
        ruTemplate(['merchant_id' => 'merchant-b']);

        expect(fn () => ruTemplate())->toThrow(Illuminate\Database\QueryException::class)
            ->and(FeeTemplate::query()->count())->toBe(2);
    });

    it('reads its table from commerce.table_names with the default written in', function () {
        expect((new FeeTemplate)->getTable())->toBe('commerce_fee_templates');

        config()->set('commerce.table_names', ['orders' => 'x']);

        expect((new FeeTemplate)->getTable())->toBe('commerce_fee_templates');
    });
});
