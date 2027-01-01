<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Rushing\Commerce\Contracts\SupplierListingSelector;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Events\QuoteAccepted;
use Rushing\Commerce\Events\QuoteDeclined;
use Rushing\Commerce\Events\QuoteSent;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Exceptions\InvalidQuoteRecord;
use Rushing\Commerce\Exceptions\InvalidQuoteTransition;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\ExchangeRatesManager;
use Rushing\Commerce\Quoting\Data\Quote as QuoteData;
use Rushing\Commerce\Quoting\Data\QuoteLine;
use Rushing\Commerce\Quoting\Data\QuoteLineSnapshot;
use Rushing\Commerce\Quoting\Data\QuoteLineSource;
use Rushing\Commerce\Quoting\Enums\QuoteStatus;
use Rushing\Commerce\Quoting\Models\Quote;
use Rushing\Commerce\Quoting\Models\QuoteRevision;
use Rushing\Commerce\Sourcing\Enums\SelectionReason;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\Supplier;
use Rushing\Commerce\Sourcing\Models\SupplierListing;
use Schemastud\DataSchemas\Generators\JsonSchemaGenerator;

/**
 * Sourcing 11: a kept Quote has revisions (ADR-0007). Sending freezes one, acceptance names one, conversion happens
 * once, and each transition is a guarded update so two racing ones cannot both win. A sourced line keeps its snapshot
 * for the shop; the Customer sees at most the supplier link, and only when the line says to show it.
 */
const KQ_LISTING = '0195f0a8-0000-7000-8000-0000000000b1';

function kqSnapshot(?string $url = 'https://supplier.example/p/77', string $listingId = KQ_LISTING): QuoteLineSnapshot
{
    return new QuoteLineSnapshot(
        listingId: $listingId,
        cost: Money::of(7777, 'EUR'),
        checkedAt: CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC'),
        reason: SelectionReason::HighestCost,
        url: $url,
        rate: new ExchangeRate('EUR', 'USD', '1.10', CarbonImmutable::parse('2026-12-29 00:00:00', 'UTC'), 'fixed'),
    );
}

function kqSourced(bool $show = false, ?QuoteLineSnapshot $snapshot = null, ?string $rollsInto = null, string $key = 'part'): QuoteLine
{
    return QuoteLine::for($key, 'Replacement part', Money::of(12000, 'USD'), 1,
        source: QuoteLineSource::supplierListing(KQ_LISTING), rollsInto: $rollsInto,
        snapshot: $snapshot ?? kqSnapshot(), showSourceUrl: $show);
}

function kqData(bool $show = false, int $labour = 5000): QuoteData
{
    return new QuoteData('merchant-a', 'USD', [
        kqSourced($show),
        QuoteLine::for('labour', 'Fitting', Money::of($labour, 'USD'), 1.5),
    ], ['ref' => 'Q-1']);
}

function kqSent(?CarbonImmutable $expires = null): Quote
{
    return Quote::draft(kqData(), 'cust-1')->send($expires);
}

function kqInvoice(array $lines): Invoice
{
    return Invoice::forLines(new Customer('cust-1'), $lines, currency: 'USD');
}

/** Run `$racer` once, the first time a revision is read during the next call: a second writer moving in between. */
function kqRaceOnRevisionRead(Closure $racer): void
{
    $fired = false;
    QuoteRevision::retrieved(function () use (&$fired, $racer): void {
        if ($fired) {
            return;
        }
        $fired = true;
        $racer();
    });
}

/** The private facts of kqSnapshot(), as they would read in JSON. */
const KQ_PRIVATE = ['"cost"', '"rate"', '"reason"', '"checkedAt"', '"snapshot":{', '7777', '1.10', 'highest_cost', '2026-12-30', '2026-12-29', KQ_LISTING, 'supplier_listing'];

describe('the snapshot on a line', function () {
    it('is allowed only on a supplier-listing source, naming that listing', function () {
        expect(fn () => QuoteLine::for('a', 'Replacement part', Money::of(1, 'USD'), snapshot: kqSnapshot()))
            ->toThrow(InvalidQuote::class, 'its source is none')
            ->and(fn () => QuoteLine::for('a', 'Replacement part', Money::of(1, 'USD'),
                source: QuoteLineSource::catalogItem(KQ_LISTING), snapshot: kqSnapshot()))
            ->toThrow(InvalidQuote::class, 'its source is catalog_item')
            ->and(fn () => QuoteLine::for('a', 'Replacement part', Money::of(1, 'USD'),
                source: QuoteLineSource::supplierListing('0195f0a8-0000-7000-8000-0000000000ff'), snapshot: kqSnapshot()))
            ->toThrow(InvalidQuote::class, 'the source names 0195f0a8-0000-7000-8000-0000000000ff')
            ->and(fn () => QuoteData::from(['merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [
                array_merge(kqSourced()->toArray(), ['source' => ['kind' => 'none', 'id' => null]]),
            ]]))->toThrow(InvalidQuote::class, 'its source is none');
    });

    it('is taken from a selection: cost, url, checkedAt, the reason and the rate', function () {
        $item = CatalogItem::create(['merchant_id' => 'merchant-a', 'sku' => 'SKU-1', 'name' => 'Replacement part', 'category_ref' => 'parts']);
        $supplier = Supplier::create(['merchant_id' => 'merchant-a', 'name' => 'Abroad']);
        config()->set('commerce.currency', 'USD');
        config()->set('commerce.exchange.driver', 'fixed');
        config()->set('commerce.exchange.fixed', ['EUR' => ['USD' => '1.10']]);
        app(ExchangeRatesManager::class)->forgetDrivers();
        $listing = SupplierListing::create(['catalog_item_id' => $item->id, 'supplier_id' => $supplier->id,
            'cost' => Money::of(7777, 'EUR'), 'url' => 'https://supplier.example/p/77',
            'checked_at' => CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC')]);

        $snapshot = QuoteLineSnapshot::fromSelection(app(SupplierListingSelector::class)->select($item, currency: 'USD'));

        expect($snapshot->listingId)->toBe($listing->id)
            ->and($snapshot->cost->toArray())->toBe(Money::of(7777, 'EUR')->toArray())
            ->and($snapshot->url)->toBe('https://supplier.example/p/77')
            ->and($snapshot->checkedAt->toIso8601String())->toBe('2026-12-30T09:00:00+00:00')
            ->and($snapshot->reason)->toBe(SelectionReason::HighestCost)
            ->and($snapshot->rate->rate)->toBe('1.10');
    });

    it('is in the shop view: shopLines() and the Data Quote\'s own array and JSON', function () {
        $quote = kqData();
        $json = $quote->toJson();

        expect($quote->shopLines()[0]->snapshot->cost->minorUnits)->toBe(7777)
            ->and($quote->toArray()['lines'][0]['snapshot']['reason'])->toBe('highest_cost')
            ->and($json)->toContain('"checkedAt"')->toContain('1.10')->toContain(KQ_LISTING);
    });

    it('reads back from its array and its JSON', function () {
        $quote = kqData(show: true);

        expect(QuoteData::from($quote->toArray())->toArray())->toBe($quote->toArray())
            ->and(QuoteData::from($quote->toJson())->toArray())->toBe($quote->toArray());
    });
});

describe('the customer view', function () {
    it('carries no cost, rate, reason, checkedAt, listing or source, whatever the flag', function (bool $show) {
        $quote = new QuoteData('merchant-a', 'USD', [
            kqSourced($show),
            kqSourced($show, key: 'fee', rollsInto: 'labour'),
            QuoteLine::for('labour', 'Fitting', Money::of(5000, 'USD'), 1.5),
        ]);

        $customer = json_encode(array_map(fn (QuoteLine $l) => $l->toArray(), $quote->customerLines()));
        $invoice = json_encode(array_map(fn (InvoiceLine $l) => $l->toArray(), $quote->toInvoiceLines()));

        foreach (KQ_PRIVATE as $private) {
            expect($customer)->not->toContain($private)
                ->and($invoice)->not->toContain($private);
        }

        expect($invoice)->not->toContain('supplier.example');
        foreach ($quote->customerLines() as $line) {
            expect($line->snapshot)->toBeNull()->and($line->source->id)->toBeNull();
        }
    })->with(['hidden' => false, 'shown' => true]);

    it('shows the supplier link only when the line asks', function () {
        $hidden = kqData(show: false)->customerLines()[0];
        $shown = kqData(show: true)->customerLines()[0];
        $noUrl = (new QuoteData('merchant-a', 'USD', [kqSourced(true, kqSnapshot(url: null))]))->customerLines()[0];

        expect($hidden->sourceUrl)->toBeNull()->and($hidden->showSourceUrl)->toBeFalse()
            ->and($shown->sourceUrl)->toBe('https://supplier.example/p/77')->and($shown->showSourceUrl)->toBeTrue()
            ->and($noUrl->sourceUrl)->toBeNull()->and($noUrl->showSourceUrl)->toBeFalse();
    });

    it('shows a roll-up target\'s own link, never a link of a line rolled into it', function () {
        $target = QuoteLine::for('labour', 'Fitting', Money::of(5000, 'USD'));
        $quote = new QuoteData('merchant-a', 'USD', [$target, kqSourced(true, rollsInto: 'labour')]);
        $line = $quote->customerLines()[0];

        expect($quote->customerLines())->toHaveCount(1)
            ->and($line->amount->minorUnits)->toBe(17000)
            ->and($line->sourceUrl)->toBeNull();
    });

    it('treats sourceUrl as output only: a given one is cleared when the quote is built', function () {
        $smuggled = fn (bool $show, ?QuoteLineSnapshot $snapshot, string $source) => new QuoteLine(
            key: 'part', description: 'Replacement part', quantity: 1,
            unitAmount: Money::of(100, 'USD'), amount: Money::of(100, 'USD'),
            source: $source === 'listing' ? QuoteLineSource::supplierListing(KQ_LISTING) : QuoteLineSource::none(),
            snapshot: $snapshot, showSourceUrl: $show, sourceUrl: 'https://elsewhere.example/x');

        foreach ([[false, kqSnapshot(), 'listing'], [true, null, 'none'], [false, null, 'none'], [true, kqSnapshot(), 'listing']] as [$show, $snapshot, $source]) {
            $quote = new QuoteData('merchant-a', 'USD', [$smuggled($show, $snapshot, $source)]);
            $fromArray = QuoteData::from(['merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [$smuggled($show, $snapshot, $source)->toArray()]]);

            expect($quote->shopLines()[0]->sourceUrl)->toBeNull()
                ->and($quote->toJson())->not->toContain('elsewhere.example')
                ->and($fromArray->toJson())->not->toContain('elsewhere.example')
                ->and(json_encode(array_map(fn ($l) => $l->toArray(), $quote->customerLines())))->not->toContain('elsewhere.example')
                ->and($quote->customerLines()[0]->sourceUrl)->toBe($show && $snapshot ? 'https://supplier.example/p/77' : null);
        }
    });
});

describe('the v3 shapes', function () {
    it('QuoteLine is commerce/quote-line/3 with snapshot, showSourceUrl and sourceUrl not required; a v2 line reads in', function () {
        $schema = (new JsonSchemaGenerator)->generate(new ReflectionClass(QuoteLine::class));
        $quoteSchema = (new JsonSchemaGenerator)->generate(new ReflectionClass(QuoteData::class));
        $v2 = ['key' => 'a', 'description' => 'Fitting', 'quantity' => 1, 'unitAmount' => ['minorUnits' => 100, 'currency' => 'USD'],
            'amount' => ['minorUnits' => 100, 'currency' => 'USD'], 'taxCode' => null, 'source' => ['kind' => 'none', 'id' => null], 'rollsInto' => null];
        $line = QuoteLine::from($v2);

        expect(QuoteLine::schemaVersion())->toBe(3)
            ->and(QuoteData::schemaVersion())->toBe(3)
            ->and(QuoteLineSnapshot::schemaName())->toBe('commerce/quote-line-snapshot')
            ->and(QuoteLineSnapshot::schemaVersion())->toBe(1)
            ->and($schema['required'])->not->toContain('snapshot')->not->toContain('showSourceUrl')->not->toContain('sourceUrl')
            ->and($quoteSchema['properties']['lines']['items']['$ref'])->toEndWith('/commerce/quote-line/3')
            ->and($line->snapshot)->toBeNull()->and($line->showSourceUrl)->toBeFalse()->and($line->sourceUrl)->toBeNull();
    });
});

describe('a kept quote', function () {
    it('starts as a draft at revision 1, its lines the shop\'s view, read back through the Data Quote', function () {
        $quote = Quote::draft(kqData(), 'cust-1');
        $revision = $quote->revision();

        expect($quote->status)->toBe(QuoteStatus::Draft)
            ->and($quote->current_revision)->toBe(1)
            ->and($quote->accepted_revision)->toBeNull()
            ->and($quote->converted_at)->toBeNull()
            ->and($quote->hostAttributes())->toBe(['ref' => 'Q-1'])
            ->and($revision->number)->toBe(1)
            ->and($revision->sent_at)->toBeNull()
            ->and($revision->lines[0]['snapshot']['cost']['minorUnits'])->toBe(7777)
            ->and($quote->toData()->toArray())->toBe(kqData()->toArray())
            ->and($quote->fresh()->customerLines()[0]->snapshot)->toBeNull();
    });

    it('rebuilds stored lines through the Data Quote, so a line stored out of step is refused on read', function () {
        $quote = Quote::draft(kqData(), 'cust-1');
        $lines = $quote->revision()->lines;
        $lines[1]['amount']['minorUnits'] = 1;
        QuoteRevision::query()->whereKey($quote->revision()->id)->update(['lines' => json_encode($lines)]);

        expect(fn () => $quote->toData())->toThrow(InvalidQuote::class);
    });

    it('send freezes the revision: a later listing cost change, or a save of its lines, leaves it alone', function () {
        Event::fake([QuoteSent::class]);
        $item = CatalogItem::create(['merchant_id' => 'merchant-a', 'sku' => 'SKU-2', 'name' => 'Replacement part', 'category_ref' => 'parts']);
        $supplier = Supplier::create(['merchant_id' => 'merchant-a', 'name' => 'Local']);
        config()->set('commerce.currency', 'USD');
        $listing = SupplierListing::create(['catalog_item_id' => $item->id, 'supplier_id' => $supplier->id,
            'cost' => Money::of(9000, 'USD'), 'checked_at' => CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC')]);
        $selection = app(SupplierListingSelector::class)->select($item, currency: 'USD');
        $line = QuoteLine::for('part', 'Replacement part', Money::of(12000, 'USD'),
            source: QuoteLineSource::supplierListing($listing->id), snapshot: QuoteLineSnapshot::fromSelection($selection));

        $quote = Quote::draft(new QuoteData('merchant-a', 'USD', [$line]), 'cust-1')->send(CarbonImmutable::now()->addDays(14));
        $listing->update(['cost' => Money::of(15000, 'USD')]);
        $revision = $quote->revision();

        expect($revision->sent_at)->not->toBeNull()
            ->and($revision->expires_at->isFuture())->toBeTrue()
            ->and($quote->status)->toBe(QuoteStatus::Sent)
            ->and($quote->shopLines()[0]->snapshot->cost->minorUnits)->toBe(9000)
            ->and(fn () => $revision->update(['lines' => []]))->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and(fn () => $revision->delete())->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and($quote->revision()->lines[0]['snapshot']['cost']['minorUnits'])->toBe(9000);
        Event::assertDispatched(QuoteSent::class, fn (QuoteSent $e) => $e->quote->is($quote) && $e->revision === 1);
    });

    it('edits a draft revision in place', function () {
        $quote = Quote::draft(kqData(), 'cust-1')->revise(kqData(labour: 6000));

        expect($quote->current_revision)->toBe(1)
            ->and(QuoteRevision::where('quote_id', $quote->id)->count())->toBe(1)
            ->and($quote->shopLines()[1]->unitAmount->minorUnits)->toBe(6000);
    });

    it('editing a sent quote makes a new draft revision, and the sent one can no longer be accepted', function () {
        $quote = kqSent()->revise(kqData(labour: 6000));

        expect($quote->status)->toBe(QuoteStatus::Draft)
            ->and($quote->current_revision)->toBe(2)
            ->and($quote->revision(1)->sent_at)->not->toBeNull()
            ->and($quote->shopLines(1)[1]->unitAmount->minorUnits)->toBe(5000)
            ->and($quote->shopLines(2)[1]->unitAmount->minorUnits)->toBe(6000)
            ->and(fn () => $quote->accept(1))->toThrow(InvalidQuoteTransition::class, 'draft')
            ->and(fn () => $quote->send()->accept(1))->toThrow(InvalidQuoteTransition::class, 'superseded')
            ->and($quote->accept(2)->accepted_revision)->toBe(2);
    });

    it('refuses a revision in another currency or for another Merchant', function () {
        $quote = Quote::draft(kqData(), 'cust-1');

        expect(fn () => $quote->revise(new QuoteData('merchant-a', 'EUR', [])))->toThrow(InvalidQuoteTransition::class, 'currency')
            ->and(fn () => $quote->revise(new QuoteData('merchant-b', 'USD', [])))->toThrow(InvalidQuoteTransition::class, 'Merchant');
    });

    it('accepts the sent current revision once, firing QuoteAccepted', function () {
        Event::fake([QuoteAccepted::class]);
        $quote = kqSent()->accept(1);

        expect($quote->status)->toBe(QuoteStatus::Accepted)
            ->and($quote->accepted_revision)->toBe(1)
            ->and(fn () => $quote->accept(1))->toThrow(InvalidQuoteTransition::class, 'accepted')
            ->and(fn () => $quote->revise(kqData()))->toThrow(InvalidQuoteTransition::class, 'accepted')
            ->and(fn () => $quote->send())->toThrow(InvalidQuoteTransition::class, 'accepted');
        Event::assertDispatchedTimes(QuoteAccepted::class, 1);
    });

    it('cannot accept a declined or an expired quote', function () {
        Event::fake([QuoteDeclined::class]);
        $declined = kqSent()->decline();
        $expired = kqSent()->expire();

        expect($declined->status)->toBe(QuoteStatus::Declined)
            ->and($expired->status)->toBe(QuoteStatus::Expired)
            ->and(fn () => $declined->accept(1))->toThrow(InvalidQuoteTransition::class, 'declined')
            ->and(fn () => $expired->accept(1))->toThrow(InvalidQuoteTransition::class, 'expired')
            ->and(fn () => $declined->revise(kqData()))->toThrow(InvalidQuoteTransition::class, 'declined')
            ->and(fn () => $expired->decline())->toThrow(InvalidQuoteTransition::class, 'expired')
            ->and(fn () => Quote::draft(kqData(), 'cust-1')->decline())->toThrow(InvalidQuoteTransition::class, 'draft');
        Event::assertDispatched(QuoteDeclined::class, fn (QuoteDeclined $e) => $e->revision === 1);
    });

    it('cannot accept a revision past its expiry, nor send one with an expiry already passed', function () {
        CarbonImmutable::setTestNow('2027-01-01 12:00:00');
        $quote = kqSent(CarbonImmutable::parse('2027-01-08 12:00:00'));
        CarbonImmutable::setTestNow('2027-01-08 12:00:00');

        expect(fn () => $quote->accept(1))->toThrow(InvalidQuoteTransition::class, 'expired')
            ->and(fn () => Quote::draft(kqData(), 'cust-1')->send(CarbonImmutable::parse('2027-01-08 11:59:59')))
            ->toThrow(InvalidQuoteTransition::class, 'already passed');
        CarbonImmutable::setTestNow();
    });

    it('converts once: the same lines again, one converted_at, and they pass Invoice::forLines', function () {
        CarbonImmutable::setTestNow('2027-01-01 12:00:00');
        $quote = kqSent()->accept(1);
        $first = $quote->toInvoiceLines();
        $stamped = $quote->converted_at;
        CarbonImmutable::setTestNow('2027-01-02 12:00:00');
        $second = $quote->toInvoiceLines();
        $invoice = kqInvoice($second);
        CarbonImmutable::setTestNow();

        expect(array_map(fn ($l) => $l->toArray(), $second))->toBe(array_map(fn ($l) => $l->toArray(), $first))
            ->and($stamped->toIso8601String())->toBe('2027-01-01T12:00:00+00:00')
            ->and($quote->converted_at->toIso8601String())->toBe('2027-01-01T12:00:00+00:00')
            ->and($invoice->chargeableMeteredAmounts())->toBe([])
            ->and($invoice->total->minorUnits)->toBe($quote->toData(1)->total()->minorUnits)
            ->and($invoice->total->minorUnits)->toBe(12000 + 7500);
    });

    it('converts only an accepted quote', function () {
        expect(fn () => Quote::draft(kqData(), 'cust-1')->toInvoiceLines())->toThrow(InvalidQuoteTransition::class, 'draft')
            ->and(fn () => kqSent()->toInvoiceLines())->toThrow(InvalidQuoteTransition::class, 'sent');
    });
});

describe('transitions under concurrency', function () {
    it('two accepts: one wins, the other throws, one event', function () {
        Event::fake([QuoteAccepted::class]);
        $quote = kqSent();
        $other = Quote::find($quote->id);
        kqRaceOnRevisionRead(fn () => $other->accept(1));

        expect(fn () => $quote->accept(1))->toThrow(InvalidQuoteTransition::class, 'changed while it was being accepted')
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
            ->and($quote->fresh()->accepted_revision)->toBe(1);
        Event::assertDispatchedTimes(QuoteAccepted::class, 1);
    });

    it('an accept racing an edit: the edit wins, and the accept of the superseded revision throws', function () {
        $quote = kqSent();
        $other = Quote::find($quote->id);
        kqRaceOnRevisionRead(fn () => $other->revise(kqData(labour: 6000)));

        expect(fn () => $quote->accept(1))->toThrow(InvalidQuoteTransition::class, 'changed')
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Draft)
            ->and($quote->fresh()->current_revision)->toBe(2)
            ->and($quote->fresh()->accepted_revision)->toBeNull();
    });

    it('an edit racing an accept: the accept wins, and the edit throws and writes no revision', function () {
        $quote = kqSent();
        $other = Quote::find($quote->id);
        Quote::retrieved(function () use (&$fired, $other): void {
            if ($fired ?? false) {
                return;
            }
            $fired = true;
            $other->accept(1);
        });

        expect(fn () => $quote->revise(kqData(labour: 6000)))->toThrow(InvalidQuoteTransition::class)
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
            ->and(QuoteRevision::where('quote_id', $quote->id)->count())->toBe(1);
    });

    it('a second edit of a sent quote cannot write the same revision number', function () {
        $quote = kqSent();
        $other = Quote::find($quote->id);
        Quote::retrieved(function () use (&$fired, $other): void {
            if ($fired ?? false) {
                return;
            }
            $fired = true;
            $other->revise(kqData(labour: 7000));
        });

        expect(fn () => $quote->revise(kqData(labour: 6000)))->toThrow(InvalidQuoteTransition::class, 'changed while it was being revised')
            ->and($quote->fresh()->current_revision)->toBe(2)
            ->and($quote->fresh()->shopLines()[1]->unitAmount->minorUnits)->toBe(7000);
    });

    it('conversion racing conversion stamps converted_at once and both get the same lines', function () {
        CarbonImmutable::setTestNow('2027-01-01 12:00:00');
        $quote = kqSent()->accept(1);
        $other = Quote::find($quote->id);
        $theirs = null;
        kqRaceOnRevisionRead(function () use ($other, &$theirs): void {
            CarbonImmutable::setTestNow('2027-01-01 12:00:05');
            $theirs = $other->toInvoiceLines();
            CarbonImmutable::setTestNow('2027-01-01 12:00:10');
        });
        $ours = $quote->toInvoiceLines();
        CarbonImmutable::setTestNow();

        expect(array_map(fn ($l) => $l->toArray(), $ours))->toBe(array_map(fn ($l) => $l->toArray(), $theirs))
            ->and($quote->converted_at->toIso8601String())->toBe('2027-01-01T12:00:05+00:00');
    });
});

describe('the save boundary', function () {
    it('a new quote starts as draft revision 1, nothing accepted or converted', function (array $overrides) {
        expect(fn () => Quote::create(array_merge(['merchant_id' => 'merchant-a', 'customer_ref' => 'cust-1', 'currency' => 'USD',
            'status' => QuoteStatus::Draft, 'current_revision' => 1, 'attributes' => []], $overrides)))
            ->toThrow(InvalidQuoteRecord::class, 'starts as a draft');
    })->with([
        'sent' => [['status' => QuoteStatus::Sent]],
        'accepted' => [['status' => QuoteStatus::Accepted]],
        'revision 2' => [['current_revision' => 2]],
        'accepted revision' => [['accepted_revision' => 1]],
        'converted' => [['converted_at' => '2027-01-01 00:00:00']],
    ]);

    it('lifecycle columns, the Merchant and the currency change only through transitions', function (string $column, mixed $value) {
        $quote = kqSent();
        $quote->{$column} = $value;

        expect(fn () => $quote->save())->toThrow(InvalidQuoteRecord::class, "quote's {$column} changes only through its transitions");
    })->with([
        'status' => ['status', QuoteStatus::Accepted],
        'current_revision' => ['current_revision', 5],
        'accepted_revision' => ['accepted_revision', 1],
        'converted_at' => ['converted_at', '2027-01-01 00:00:00'],
        'merchant_id' => ['merchant_id', 'merchant-b'],
        'currency' => ['currency', 'EUR'],
    ]);

    it('the customer reference and the host\'s attributes may be saved', function () {
        $quote = kqSent();
        $quote->customer_ref = 'cust-2';
        $quote->setAttribute('attributes', ['ref' => 'Q-2']);
        $quote->save();

        expect($quote->fresh()->customer_ref)->toBe('cust-2')
            ->and($quote->fresh()->hostAttributes())->toBe(['ref' => 'Q-2'])
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Sent);
    });

    it('refuses a blank Merchant or customer reference and a currency not three upper-case letters', function () {
        $base = ['merchant_id' => 'merchant-a', 'customer_ref' => 'cust-1', 'currency' => 'USD', 'status' => QuoteStatus::Draft, 'current_revision' => 1, 'attributes' => []];

        expect(fn () => Quote::create(array_merge($base, ['merchant_id' => ' '])))->toThrow(InvalidQuoteRecord::class, 'merchant_id')
            ->and(fn () => Quote::create(array_merge($base, ['customer_ref' => ''])))->toThrow(InvalidQuoteRecord::class, 'customer_ref')
            ->and(fn () => Quote::create(array_merge($base, ['currency' => 'USDX'])))->toThrow(InvalidQuoteRecord::class, 'currency')
            ->and(fn () => Quote::create(array_merge($base, ['currency' => "USD\n"])))->toThrow(InvalidQuoteRecord::class, 'currency')
            ->and(Quote::create(array_merge($base, ['currency' => 'usd']))->currency)->toBe('USD')
            ->and(fn () => Quote::draft(kqData(), ' '))->toThrow(InvalidQuoteRecord::class, 'customer_ref');
    });

    it('a revision starts unsent, is sent only by its quote, and keeps only QuoteLine lines', function () {
        $quote = Quote::draft(kqData(), 'cust-1');
        $revision = $quote->revision();

        expect(fn () => QuoteRevision::create(['quote_id' => $quote->id, 'number' => 2, 'lines' => [], 'sent_at' => now()]))
            ->toThrow(InvalidQuoteRecord::class, 'starts unsent')
            ->and(fn () => $revision->update(['sent_at' => now()]))->toThrow(InvalidQuoteRecord::class, 'sent_at')
            ->and(fn () => $revision->update(['number' => 3]))->toThrow(InvalidQuoteRecord::class, 'number')
            ->and(fn () => QuoteRevision::create(['quote_id' => $quote->id, 'number' => 2, 'lines' => [['key' => 'x']]]))
            ->toThrow(InvalidQuoteRecord::class, 'read as a QuoteLine')
            ->and(fn () => QuoteRevision::create(['quote_id' => $quote->id, 'number' => 0, 'lines' => []]))
            ->toThrow(InvalidQuoteRecord::class, 'numbered from 1');
    });

    it('reads its tables from commerce.table_names', function () {
        expect((new Quote)->getTable())->toBe('commerce_quotes')
            ->and((new QuoteRevision)->getTable())->toBe('commerce_quote_revisions');

        config()->set('commerce.table_names.quotes', 'shop_quotes');
        config()->set('commerce.table_names.quote_revisions', 'shop_quote_revisions');

        expect((new Quote)->getTable())->toBe('shop_quotes')
            ->and((new QuoteRevision)->getTable())->toBe('shop_quote_revisions');
    });

    it('its stubs create both tables on a fresh database', function () {
        Schema::drop('commerce_quotes');
        Schema::drop('commerce_quote_revisions');

        foreach (['quotes', 'quote_revisions'] as $table) {
            (include __DIR__."/../database/migrations/shared/create_commerce_{$table}_table.php.stub")->up();
        }

        expect(Schema::hasColumns('commerce_quotes', ['id', 'merchant_id', 'customer_ref', 'currency', 'status', 'current_revision', 'accepted_revision', 'converted_at', 'attributes', 'created_at', 'updated_at']))->toBeTrue()
            ->and(Schema::hasColumns('commerce_quote_revisions', ['id', 'quote_id', 'number', 'lines', 'sent_at', 'expires_at', 'created_at', 'updated_at']))->toBeTrue()
            ->and(Quote::draft(kqData(), 'cust-1')->send()->accept(1)->status)->toBe(QuoteStatus::Accepted);
    });
});

describe('the amend of codex\'s review', function () {
    it('a revision instance loaded before send cannot save over the frozen one, quietly or not', function () {
        $quote = Quote::draft(kqData(), 'cust-1');
        $stale = $quote->revision();
        $quote->send();
        $changed = $stale->lines;
        $changed[1]['unitAmount']['minorUnits'] = 1;
        $changed[1]['amount']['minorUnits'] = 2;
        $stale->lines = $changed;

        expect(fn () => $stale->save())->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and(fn () => $stale->saveQuietly())->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and($quote->revision()->lines[1]['unitAmount']['minorUnits'])->toBe(5000);
    });

    it('a stale save between two conversions changes nothing the Customer pays', function () {
        $quote = Quote::draft(kqData(), 'cust-1');
        $stale = $quote->revision();
        $quote->send()->accept(1);
        $first = $quote->toInvoiceLines();
        $lines = $stale->lines;
        $lines[1]['unitAmount']['minorUnits'] = 1;
        $lines[1]['amount']['minorUnits'] = 2;
        $stale->lines = $lines;

        expect(fn () => $stale->save())->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and(array_map(fn ($l) => $l->toArray(), $quote->toInvoiceLines()))->toBe(array_map(fn ($l) => $l->toArray(), $first));
    });

    it('a revision instance loaded before send cannot delete the frozen one', function () {
        $quote = Quote::draft(kqData(), 'cust-1');
        $stale = $quote->revision();
        $other = $quote->revision();
        $quote->send();

        expect(fn () => $stale->delete())->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and(fn () => $other->deleteQuietly())->toThrow(InvalidQuoteRecord::class, 'frozen')
            ->and(QuoteRevision::where('quote_id', $quote->id)->count())->toBe(1);
    });

    it('conversion finding nothing to stamp throws unless the same accepted revision is already stamped', function () {
        $repeat = kqSent()->accept(1);
        $first = $repeat->toInvoiceLines();

        $again = $repeat->toInvoiceLines();

        $moved = kqSent()->accept(1);
        kqRaceOnRevisionRead(fn () => Quote::query()->whereKey($moved->id)->update(['accepted_revision' => 2, 'current_revision' => 2]));

        expect(array_map(fn ($l) => $l->toArray(), $again))->toBe(array_map(fn ($l) => $l->toArray(), $first))
            ->and(fn () => $moved->toInvoiceLines())->toThrow(InvalidQuoteTransition::class, 'converted to invoice lines')
            ->and($moved->fresh()->converted_at)->toBeNull();
    });

    it('an acceptance whose deadline passes between the check and the write throws, and leaves the quote sent', function () {
        Event::fake([QuoteAccepted::class]);
        CarbonImmutable::setTestNow('2027-01-01 12:00:00');
        $quote = kqSent(CarbonImmutable::parse('2027-01-01 12:00:30'));
        kqRaceOnRevisionRead(fn () => CarbonImmutable::setTestNow('2027-01-01 12:00:31'));

        expect(fn () => $quote->accept(1))->toThrow(InvalidQuoteTransition::class, 'expired')
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Sent)
            ->and($quote->fresh()->accepted_revision)->toBeNull();
        CarbonImmutable::setTestNow();
        Event::assertNotDispatched(QuoteAccepted::class);
    });

    it('keeps an expiry given in another zone as the same instant, to the second', function () {
        CarbonImmutable::setTestNow('2027-01-01 11:00:00');
        $deadline = CarbonImmutable::parse('2027-01-01 17:00:00.600', '+05:00');
        $early = kqSent($deadline);
        $late = kqSent($deadline);

        expect($early->revision()->expires_at->toIso8601String())->toBe('2027-01-01T12:00:00+00:00');

        CarbonImmutable::setTestNow('2027-01-01 11:59:59');
        expect($early->accept(1)->status)->toBe(QuoteStatus::Accepted);

        CarbonImmutable::setTestNow('2027-01-01 12:00:00');
        expect(fn () => $late->accept(1))->toThrow(InvalidQuoteTransition::class, 'expired');
        CarbonImmutable::setTestNow();
    });

    it('send reads the revision through the Data Quote first, so an invalid draft saved directly is not sent', function (string $case) {
        Event::fake([QuoteSent::class]);
        $quote = Quote::draft(kqData(), 'cust-1');
        $lines = $quote->revision()->lines;
        $lines[] = match ($case) {
            'duplicate key' => $lines[1],
            'mixed currency' => QuoteLine::for('eur', 'Fitting', Money::of(100, 'EUR'))->toArray(),
            'bad roll-up' => QuoteLine::for('fee', 'Shop supplies', Money::of(100, 'USD'), rollsInto: 'nowhere')->toArray(),
        };
        $quote->revision()->update(['lines' => $lines]);

        expect(fn () => $quote->send())->toThrow(InvalidQuote::class)
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Draft)
            ->and($quote->revision()->sent_at)->toBeNull();
        Event::assertNotDispatched(QuoteSent::class);
    })->with(['duplicate key', 'mixed currency', 'bad roll-up']);

    it('send refuses a supplier-listing line with no snapshot; an older payload of one still reads in', function () {
        Event::fake([QuoteSent::class]);
        $bare = QuoteLine::for('part', 'Replacement part', Money::of(100, 'USD'), source: QuoteLineSource::supplierListing(KQ_LISTING));
        $quote = Quote::draft(new QuoteData('merchant-a', 'USD', [$bare]), 'cust-1');
        $v2 = array_diff_key($bare->toArray(), ['snapshot' => 0, 'showSourceUrl' => 0, 'sourceUrl' => 0]);

        expect(fn () => $quote->send())->toThrow(InvalidQuote::class, 'keeps no snapshot')
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Draft)
            ->and($quote->revision()->sent_at)->toBeNull()
            ->and(QuoteData::from(['merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [$v2]])->lines[0]->snapshot)->toBeNull();
        Event::assertNotDispatched(QuoteSent::class);
    });

    it('showSourceUrl takes only a real boolean, in an array and in raw JSON', function () {
        $payload = function (string $flag) {
            $line = kqSourced()->toArray();
            unset($line['showSourceUrl']);
            $quote = ['merchantId' => 'merchant-a', 'currency' => 'USD', 'lines' => [$line]];

            return match ($flag) {
                'missing' => $quote,
                'false' => array_replace_recursive($quote, ['lines' => [['showSourceUrl' => false]]]),
                'true' => array_replace_recursive($quote, ['lines' => [['showSourceUrl' => true]]]),
                default => array_replace_recursive($quote, ['lines' => [['showSourceUrl' => json_decode($flag)]]]),
            };
        };
        $customer = fn (QuoteData $q) => json_encode(array_map(fn (QuoteLine $l) => $l->toArray(), $q->customerLines()));

        foreach (['"false"', '"true"', '"1"', '"0"', '1', '0'] as $bad) {
            expect(fn () => QuoteData::from($payload($bad)))->toThrow(InvalidQuote::class, 'showSourceUrl')
                ->and(fn () => QuoteData::from(json_encode($payload($bad))))->toThrow(InvalidQuote::class, 'showSourceUrl');
        }

        foreach (['false' => false, 'true' => true, 'missing' => false] as $flag => $shown) {
            foreach ([QuoteData::from($payload($flag)), QuoteData::from(json_encode($payload($flag)))] as $quote) {
                $shown
                    ? expect($customer($quote))->toContain('supplier.example')
                    : expect($customer($quote))->not->toContain('supplier.example');
            }
        }
    });
});
