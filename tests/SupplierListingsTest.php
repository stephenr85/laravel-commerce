<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Sourcing\Data\Supplier as SupplierData;
use Rushing\Commerce\Sourcing\Data\SupplierListing as SupplierListingData;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant;
use Rushing\Commerce\Sourcing\Models\Supplier;
use Rushing\Commerce\Sourcing\Models\SupplierListing;

/**
 * Sourcing 03: suppliers and their listings (ADR-0005, CONTEXT.md "Sourcing"). A listing's Cost is
 * Money: integer minor units and an ISO code, kept in the Supplier's own currency. Nothing converts
 * it on the way in or out, and no normalised cost is stored.
 */
function listedItem(): CatalogItem
{
    return CatalogItem::create([
        'merchant_id' => 'merchant-a',
        'sku' => 'AP-INT-0001',
        'name' => 'Cold air intake',
    ]);
}

function supplierNamed(string $name): Supplier
{
    return Supplier::create(['merchant_id' => 'merchant-a', 'name' => $name, 'url' => 'https://'.strtolower($name).'.example']);
}

function listing(CatalogItem $item, Supplier $supplier, Money $cost, array $overrides = []): SupplierListing
{
    return SupplierListing::create(array_merge([
        'catalog_item_id' => $item->id,
        'supplier_id' => $supplier->id,
        'supplier_part_number' => 'PN-'.$supplier->name,
        'url' => 'https://'.strtolower($supplier->name).'.example/p/1',
        'cost' => $cost,
        'checked_at' => CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC'),
    ], $overrides));
}

it('keeps one item\'s listings from three suppliers in two currencies, each cost as the Money it was saved as', function () {
    $item = listedItem();
    $costs = [
        'Summit' => Money::of(18999, 'USD'),
        'Jegs' => Money::of(17450, 'USD'),
        'Motorsport' => Money::of(16200, 'EUR'),
    ];

    foreach ($costs as $name => $cost) {
        listing($item, supplierNamed($name), $cost);
    }

    $listings = CatalogItem::findOrFail($item->id)->listings()->with('supplier')->get()->keyBy(fn ($l) => $l->supplier->name);

    expect($listings)->toHaveCount(3)
        ->and($listings->map(fn ($l) => $l->cost_currency)->unique()->sort()->values()->all())->toBe(['EUR', 'USD']);

    foreach ($costs as $name => $cost) {
        expect($listings[$name]->cost)->toEqual($cost)
            ->and($listings[$name]->cost_minor_units)->toBe($cost->minorUnits);
    }
});

it('stores a cost in zero- and three-decimal currencies as the same minor units, unscaled', function (Money $cost) {
    $saved = listing(listedItem(), supplierNamed('Tokyo'), $cost);

    $fresh = SupplierListing::findOrFail($saved->id);

    expect($fresh->cost)->toEqual($cost)
        ->and($fresh->cost_minor_units)->toBe($cost->minorUnits)
        ->and($fresh->cost->decimals())->toBe($cost->decimals());
})->with([
    'JPY, no decimals' => [Money::of(12800, 'JPY')],
    'KWD, three decimals' => [Money::of(57125, 'KWD')],
    'USD, a cost past the 32-bit range' => [Money::of(3_000_000_000_00, 'USD')],
]);

it('stores the currency upper case, as Money::of holds it', function () {
    $saved = listing(listedItem(), supplierNamed('Summit'), new Money(1250, 'eur'));

    expect(SupplierListing::findOrFail($saved->id)->cost_currency)->toBe('EUR')
        ->and(SupplierListing::findOrFail($saved->id)->cost)->toEqual(Money::of(1250, 'EUR'));
});

it('takes a cost only as Money, never a bare number', function (mixed $cost) {
    listing(listedItem(), supplierNamed('Summit'), Money::of(1, 'USD'), ['cost' => $cost]);
})->with([
    'a float' => [189.99],
    'an int' => [18999],
    'a decimal string' => ['189.99'],
])->throws(InvalidArgumentException::class, 'Money');

it('never combines two listings\' costs across currencies: that needs a normalised cost', function () {
    $item = listedItem();
    $usd = listing($item, supplierNamed('Summit'), Money::of(18999, 'USD'));
    $eur = listing($item, supplierNamed('Motorsport'), Money::of(16200, 'EUR'));

    $usd->cost->plus($eur->cost);
})->throws(InvalidArgumentException::class);

it('stores no normalised cost: the listing table holds the cost in its own currency only', function () {
    expect(Schema::getColumnListing('commerce_supplier_listings'))->toEqualCanonicalizing([
        'id', 'catalog_item_id', 'catalog_item_variant_id', 'supplier_id', 'supplier_part_number', 'url',
        'cost_minor_units', 'cost_currency', 'checked_at', 'created_at', 'updated_at',
    ]);
});

it('lets a listing name a variant of its item, and the relations find it', function () {
    $item = listedItem();
    $variant = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'AP-INT-0001-BLK', 'options' => ['finish' => 'black']]);
    $supplier = supplierNamed('Summit');

    $saved = listing($item, $supplier, Money::of(18999, 'USD'), ['catalog_item_variant_id' => $variant->id]);
    $fresh = SupplierListing::findOrFail($saved->id);

    expect($fresh->variant->is($variant))->toBeTrue()
        ->and($fresh->variant->item->is($item))->toBeTrue()
        ->and($fresh->item->is($item))->toBeTrue()
        ->and($fresh->supplier->is($supplier))->toBeTrue()
        ->and($supplier->listings()->sole()->is($fresh))->toBeTrue();
});

it('leaves the variant empty for a listing of the item itself', function () {
    $saved = listing(listedItem(), supplierNamed('Summit'), Money::of(18999, 'USD'));

    expect(SupplierListing::findOrFail($saved->id)->variant)->toBeNull();
});

it('requires checked_at: a cost without the date it was checked is refused', function () {
    $item = listedItem();
    $supplier = supplierNamed('Summit');

    SupplierListing::create([
        'catalog_item_id' => $item->id,
        'supplier_id' => $supplier->id,
        'cost' => Money::of(18999, 'USD'),
    ]);
})->throws(QueryException::class);

it('reads checked_at back as the time it was saved', function () {
    $saved = listing(listedItem(), supplierNamed('Summit'), Money::of(18999, 'USD'));

    expect(SupplierListing::findOrFail($saved->id)->checked_at)
        ->toBeInstanceOf(CarbonImmutable::class)
        ->and(SupplierListing::findOrFail($saved->id)->checked_at->toDateTimeString())->toBe('2026-12-30 09:00:00');
});

it('projects a listing and its supplier as data, the cost as Money and the check as a CarbonImmutable', function () {
    $item = listedItem();
    $supplier = supplierNamed('Motorsport');
    $saved = listing($item, $supplier, Money::of(16200, 'EUR'));

    $data = SupplierListingData::fromModel(SupplierListing::findOrFail($saved->id));
    $supplierData = SupplierData::fromModel(Supplier::findOrFail($supplier->id));

    expect($data->cost)->toEqual(Money::of(16200, 'EUR'))
        ->and($data->checkedAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($data->catalogItemId)->toBe($item->id)
        ->and($data->supplierId)->toBe($supplier->id)
        ->and($data->catalogItemVariantId)->toBeNull()
        ->and($data->supplierPartNumber)->toBe('PN-Motorsport')
        ->and(SupplierListingData::from($data->toArray())->toArray())->toBe($data->toArray())
        ->and($data->toArray()['cost'])->toBe(['minorUnits' => 16200, 'currency' => 'EUR'])
        ->and($supplierData->merchantId)->toBe('merchant-a')
        ->and($supplierData->url)->toBe('https://motorsport.example')
        ->and(SupplierData::from($supplierData->toArray())->toArray())->toBe($supplierData->toArray());
});
