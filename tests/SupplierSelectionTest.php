<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Rushing\Commerce\Contracts\SupplierListingSelector;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\ExchangeRateUnavailable;
use Rushing\Commerce\Exceptions\InvalidSupplierDefault;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\ExchangeRatesManager;
use Rushing\Commerce\Sourcing\Data\SupplierSelection;
use Rushing\Commerce\Sourcing\DefaultSupplierListingSelector;
use Rushing\Commerce\Sourcing\Enums\SelectionReason;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant;
use Rushing\Commerce\Sourcing\Models\Supplier;
use Rushing\Commerce\Sourcing\Models\SupplierDefault;
use Rushing\Commerce\Sourcing\Models\SupplierListing;

/**
 * Sourcing 07: which listing a quote is figured from (ADR-0005, CONTEXT.md "Sourcing", PRD
 * "Selection"). The item's preferred Supplier, then the category default, then the highest
 * normalised cost; ties to the latest checked_at, then the lowest id. A missing rate throws.
 */
function selRates(array $rates = ['EUR' => ['USD' => '1.10']]): void
{
    config()->set('commerce.currency', 'USD');
    config()->set('commerce.exchange.driver', 'fixed');
    config()->set('commerce.exchange.fixed', $rates);
    app(ExchangeRatesManager::class)->forgetDrivers();
}

function selItem(array $overrides = []): CatalogItem
{
    return CatalogItem::create(array_merge([
        'merchant_id' => 'merchant-a',
        'sku' => 'AP-INT-'.fake()->unique()->numerify('####'),
        'name' => 'Cold air intake',
        'category_ref' => 'intake',
    ], $overrides));
}

function selSupplier(string $name, string $merchant = 'merchant-a'): Supplier
{
    return Supplier::create(['merchant_id' => $merchant, 'name' => $name]);
}

function selListing(CatalogItem $item, Supplier $supplier, Money $cost, array $overrides = []): SupplierListing
{
    return SupplierListing::create(array_merge([
        'catalog_item_id' => $item->id,
        'supplier_id' => $supplier->id,
        'cost' => $cost,
        'checked_at' => CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC'),
    ], $overrides));
}

function selDefault(string $category, Supplier $supplier, string $merchant = 'merchant-a'): SupplierDefault
{
    return SupplierDefault::create(['merchant_id' => $merchant, 'category_ref' => $category, 'supplier_id' => $supplier->id]);
}

function selector(): SupplierListingSelector
{
    return app(SupplierListingSelector::class);
}

beforeEach(fn () => selRates());

describe('the selection, each case naming its reason', function () {
    it('preferred_supplier: the preferred supplier wins over the category default and over a dearer listing', function () {
        $preferred = selSupplier('Preferred');
        $default = selSupplier('Default');
        $dear = selSupplier('Dear');
        $item = selItem(['preferred_supplier_id' => $preferred->id]);
        selDefault('intake', $default);

        $chosen = selListing($item, $preferred, Money::of(10000, 'USD'));
        selListing($item, $default, Money::of(20000, 'USD'));
        selListing($item, $dear, Money::of(90000, 'USD'));

        $selection = selector()->select($item);

        expect($selection->reason)->toBe(SelectionReason::PreferredSupplier)
            ->and($selection->listing->id)->toBe($chosen->id)
            ->and($selection->normalizedCost)->toEqual(Money::of(10000, 'USD'))
            ->and($selection->rate)->toBeNull();
    });

    it('category_default: with no preferred supplier the category default wins over a dearer listing', function () {
        $default = selSupplier('Default');
        $dear = selSupplier('Dear');
        $item = selItem();
        selDefault('intake', $default);

        $chosen = selListing($item, $default, Money::of(20000, 'USD'));
        selListing($item, $dear, Money::of(90000, 'USD'));

        $selection = selector()->select($item);

        expect($selection->reason)->toBe(SelectionReason::CategoryDefault)
            ->and($selection->listing->id)->toBe($chosen->id);
    });

    it('category_default: a preferred supplier with no listing for the item falls to the category default', function () {
        $absent = selSupplier('Absent');
        $default = selSupplier('Default');
        $item = selItem(['preferred_supplier_id' => $absent->id]);
        selDefault('intake', $default);

        $chosen = selListing($item, $default, Money::of(20000, 'USD'));
        selListing($item, selSupplier('Dear'), Money::of(90000, 'USD'));

        expect(selector()->select($item))
            ->reason->toBe(SelectionReason::CategoryDefault)
            ->listing->id->toBe($chosen->id);
    });

    it('highest_cost: a category default with no listing for the item falls to the dearest', function () {
        $item = selItem();
        selDefault('intake', selSupplier('Absent'));
        $dear = selListing($item, selSupplier('Dear'), Money::of(90000, 'USD'));
        selListing($item, selSupplier('Cheap'), Money::of(100, 'USD'));

        expect(selector()->select($item))
            ->reason->toBe(SelectionReason::HighestCost)
            ->listing->id->toBe($dear->id);
    });

    it('highest_cost: another merchant\'s default for the same category is not this item\'s', function () {
        $item = selItem();
        $theirs = selSupplier('Theirs', 'merchant-b');
        selDefault('intake', $theirs, 'merchant-b');
        $dear = selListing($item, selSupplier('Dear'), Money::of(90000, 'USD'));

        expect(selector()->select($item)->reason)->toBe(SelectionReason::HighestCost)
            ->and(selector()->select($item)->listing->id)->toBe($dear->id);
    });

    it('highest_cost: with neither, the dearest after conversion wins, not the largest raw minor units', function () {
        $item = selItem(['category_ref' => null]);

        // 110.00 EUR is 121.00 USD at 1.10: dearer than 120.00 USD, though 11000 < 12000 minor units.
        $eur = selListing($item, selSupplier('Motorsport'), Money::of(11000, 'EUR'));
        selListing($item, selSupplier('Summit'), Money::of(12000, 'USD'));

        $selection = selector()->select($item);

        expect($selection->reason)->toBe(SelectionReason::HighestCost)
            ->and($selection->listing->id)->toBe($eur->id)
            ->and($selection->listing->cost)->toEqual(Money::of(11000, 'EUR'))
            ->and($selection->normalizedCost)->toEqual(Money::of(12100, 'USD'))
            ->and($selection->rate)->toBeInstanceOf(ExchangeRate::class)
            ->and($selection->rate->from)->toBe('EUR')
            ->and($selection->rate->rate)->toBe('1.10');
    });

    it('highest_cost: a tie goes to the latest checked_at', function () {
        $item = selItem();
        selListing($item, selSupplier('Older'), Money::of(12100, 'USD'), ['checked_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC')]);
        $latest = selListing($item, selSupplier('Latest'), Money::of(11000, 'EUR'), ['checked_at' => CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC')]);
        selListing($item, selSupplier('Middle'), Money::of(12100, 'USD'), ['checked_at' => CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC')]);

        $selection = selector()->select($item);

        expect($selection->reason)->toBe(SelectionReason::HighestCost)
            ->and($selection->listing->id)->toBe($latest->id)
            ->and($selection->checkedAt->toDateTimeString())->toBe('2026-12-30 09:00:00');
    });

    it('highest_cost: a tie on cost and checked_at goes to the lowest id', function () {
        $item = selItem();
        $ids = ['9f000000-0000-4000-8000-000000000000', '1a000000-0000-4000-8000-000000000000', '5c000000-0000-4000-8000-000000000000'];

        foreach ($ids as $i => $id) {
            selListing($item, selSupplier('S'.$i), Money::of(5000, 'USD'), ['id' => $id]);
        }

        expect(selector()->select($item))
            ->reason->toBe(SelectionReason::HighestCost)
            ->listing->id->toBe('1a000000-0000-4000-8000-000000000000');
    });

    it('a variant picks among its own listings only, and without a variant the item\'s own', function () {
        $item = selItem();
        $black = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'BLK', 'options' => ['finish' => 'black']]);
        $red = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'RED', 'options' => ['finish' => 'red']]);

        $ofItem = selListing($item, selSupplier('ItemOnly'), Money::of(99000, 'USD'));
        $ofBlack = selListing($item, selSupplier('Black'), Money::of(1000, 'USD'), ['catalog_item_variant_id' => $black->id]);
        selListing($item, selSupplier('Red'), Money::of(50000, 'USD'), ['catalog_item_variant_id' => $red->id]);

        expect(selector()->select($item, $black))
            ->reason->toBe(SelectionReason::HighestCost)
            ->listing->id->toBe($ofBlack->id)
            ->listing->catalogItemVariantId->toBe($black->id)
            ->and(selector()->select($item)->listing->id)->toBe($ofItem->id);
    });

    it('preferred_supplier: a variant\'s step falls through when the preferred supplier lists only the item', function () {
        $preferred = selSupplier('Preferred');
        $item = selItem(['preferred_supplier_id' => $preferred->id, 'category_ref' => null]);
        $black = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'BLK', 'options' => []]);

        selListing($item, $preferred, Money::of(1000, 'USD'));
        $ofBlack = selListing($item, selSupplier('Other'), Money::of(2000, 'USD'), ['catalog_item_variant_id' => $black->id]);

        expect(selector()->select($item, $black))
            ->reason->toBe(SelectionReason::HighestCost)
            ->listing->id->toBe($ofBlack->id)
            ->and(selector()->select($item)->reason)->toBe(SelectionReason::PreferredSupplier);
    });

    it('refuses a variant of another item', function () {
        $item = selItem();
        $other = selItem();
        $theirs = CatalogItemVariant::create(['catalog_item_id' => $other->id, 'sku' => 'X', 'options' => []]);

        selector()->select($item, $theirs);
    })->throws(InvalidArgumentException::class);

    it('gives null for an item with no listing, and for a variant with none', function () {
        $item = selItem();
        $black = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'BLK', 'options' => []]);

        expect(selector()->select($item))->toBeNull()
            ->and(selector()->select($item, $black))->toBeNull();
    });

    it('throws ExchangeRateUnavailable, naming the pair, when a compared listing has no rate', function () {
        $item = selItem();
        selListing($item, selSupplier('Summit'), Money::of(12000, 'USD'));
        selListing($item, selSupplier('Tokyo'), Money::of(12800, 'JPY'));

        selector()->select($item);
    })->throws(ExchangeRateUnavailable::class, 'JPY');

    it('throws when the chosen preferred listing has no rate, rather than passing it over', function () {
        $preferred = selSupplier('Tokyo');
        $item = selItem(['preferred_supplier_id' => $preferred->id]);
        selListing($item, $preferred, Money::of(12800, 'JPY'));
        selListing($item, selSupplier('Summit'), Money::of(12000, 'USD'));

        selector()->select($item);
    })->throws(ExchangeRateUnavailable::class);

    it('figures the normalised cost in the currency asked for, needing no rate for a listing already in it', function () {
        selRates(['USD' => ['EUR' => '0.90']]);
        $item = selItem();
        $eur = selListing($item, selSupplier('Motorsport'), Money::of(11000, 'EUR'));
        selListing($item, selSupplier('Summit'), Money::of(12000, 'USD')); // 108.00 EUR

        $selection = selector()->select($item, null, 'eur');

        expect($selection->listing->id)->toBe($eur->id)
            ->and($selection->normalizedCost)->toEqual(Money::of(11000, 'EUR'))
            ->and($selection->rate)->toBeNull();
    });

    it('rounds a normalised cost half up to the target\'s decimals before comparing, then ties by checked_at', function () {
        selRates(['EUR' => ['JPY' => '160.005']]);
        $item = selItem();

        // 1.00 EUR at 160.005 is 160.005 JPY, rounded half up to 160: the same as a 160 JPY listing.
        $eur = selListing($item, selSupplier('Motorsport'), Money::of(100, 'EUR'), ['checked_at' => CarbonImmutable::parse('2026-12-31 09:00:00', 'UTC')]);
        selListing($item, selSupplier('Tokyo'), Money::of(160, 'JPY'));

        expect(selector()->select($item, null, 'JPY'))
            ->normalizedCost->toEqual(Money::of(160, 'JPY'))
            ->listing->id->toBe($eur->id);
    });
});

describe('the listing\'s normalised cost', function () {
    it('converts through the bound source into commerce.currency by default, and stores nothing', function () {
        $listing = selListing(selItem(), selSupplier('Motorsport'), Money::of(11000, 'EUR'));

        $converted = $listing->normalizedCost();

        expect($converted->money)->toEqual(Money::of(12100, 'USD'))
            ->and($converted->rate->to)->toBe('USD')
            ->and(SupplierListing::findOrFail($listing->id)->cost)->toEqual(Money::of(11000, 'EUR'));
    });

    it('needs no rate for a cost already in the target currency', function () {
        selRates([]);
        $listing = selListing(selItem(), selSupplier('Summit'), Money::of(12000, 'USD'));

        expect($listing->normalizedCost('usd'))
            ->money->toEqual(Money::of(12000, 'USD'))
            ->rate->toBeNull();
    });

    it('throws for a currency with no rate', function () {
        selListing(selItem(), selSupplier('Tokyo'), Money::of(12800, 'JPY'))->normalizedCost();
    })->throws(ExchangeRateUnavailable::class);
});

describe('a category\'s default supplier', function () {
    it('keeps one default per merchant and category', function () {
        selDefault('intake', selSupplier('One'));

        selDefault('intake', selSupplier('Two'));
    })->throws(QueryException::class);

    it('lets two merchants each keep a default for the same category', function () {
        selDefault('intake', selSupplier('Ours'));
        $theirs = selDefault('intake', selSupplier('Theirs', 'merchant-b'), 'merchant-b');

        expect(SupplierDefault::query()->count())->toBe(2)
            ->and($theirs->supplier->name)->toBe('Theirs');
    });

    it('refuses a supplier of another merchant, on create and on change', function () {
        $stranger = selSupplier('Stranger', 'merchant-b');

        expect(fn () => selDefault('intake', $stranger))->toThrow(InvalidSupplierDefault::class, 'merchant');

        $default = selDefault('intake', selSupplier('Ours'));

        expect(fn () => $default->update(['supplier_id' => $stranger->id]))->toThrow(InvalidSupplierDefault::class, 'merchant');
        expect(fn () => $default->refresh()->update(['merchant_id' => 'merchant-b']))->toThrow(InvalidSupplierDefault::class, 'merchant');

        $default->refresh()->forceFill(['supplier_id' => $stranger->id]);
        expect(fn () => $default->save())->toThrow(InvalidSupplierDefault::class);
        expect(SupplierDefault::findOrFail($default->id)->supplier->name)->toBe('Ours');
    });

    it('refuses a supplier that does not exist', function () {
        SupplierDefault::create(['merchant_id' => 'merchant-a', 'category_ref' => 'intake', 'supplier_id' => '00000000-0000-4000-8000-000000000000']);
    })->throws(InvalidSupplierDefault::class, 'does not exist');

    it('refuses an empty merchant or category', function (array $columns) {
        SupplierDefault::create(array_merge(['merchant_id' => 'merchant-a', 'category_ref' => 'intake', 'supplier_id' => selSupplier('Ours')->id], $columns));
    })->with([
        'no category' => [['category_ref' => '']],
        'a blank category' => [['category_ref' => '  ']],
        'no merchant' => [['merchant_id' => '']],
    ])->throws(InvalidSupplierDefault::class);
});

describe('the selector seam', function () {
    it('binds the package default, which a host replaces by binding its own', function () {
        expect(app(SupplierListingSelector::class))->toBeInstanceOf(DefaultSupplierListingSelector::class);

        $hosts = new class implements SupplierListingSelector
        {
            public function select(CatalogItem $item, ?CatalogItemVariant $variant = null, ?string $currency = null): ?SupplierSelection
            {
                return null;
            }
        };

        app()->bind(SupplierListingSelector::class, fn () => $hosts);

        expect(app(SupplierListingSelector::class))->toBe($hosts);
    });

    it('projects a selection as data that round-trips', function () {
        $item = selItem(['category_ref' => null]);
        selListing($item, selSupplier('Motorsport'), Money::of(11000, 'EUR'));

        $data = selector()->select($item);
        $array = $data->toArray();

        expect($array['reason'])->toBe('highest_cost')
            ->and($array['normalizedCost'])->toBe(['minorUnits' => 12100, 'currency' => 'USD'])
            ->and($array['rate']['rate'])->toBe('1.10')
            ->and(SupplierSelection::from($array)->toArray())->toBe($array);
    });
});
