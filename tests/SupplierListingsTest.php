<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidSupplierListing;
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

/*
 * The save boundary (codex review of sourcing 03). Whatever way the columns were written, a listing
 * is saved only with whole minor units, a three-letter upper-case code, a variant of its own item,
 * and a Supplier and item of one Merchant; and a cost change writes both columns.
 */
function storedCost(string $id): array
{
    $row = DB::table('commerce_supplier_listings')->where('id', $id)->first(['cost_minor_units', 'cost_currency']);

    return [$row->cost_minor_units, $row->cost_currency];
}

function rawListing(array $columns): SupplierListing
{
    $item = listedItem();
    $supplier = supplierNamed('Summit');

    return SupplierListing::create(array_merge([
        'catalog_item_id' => $item->id,
        'supplier_id' => $supplier->id,
        'checked_at' => CarbonImmutable::parse('2026-12-30 09:00:00', 'UTC'),
    ], $columns));
}

it('refuses raw cost columns on create that are not whole minor units and an upper-case code', function (array $columns) {
    expect(fn () => rawListing($columns))->toThrow(InvalidSupplierListing::class);
    expect(DB::table('commerce_supplier_listings')->count())->toBe(0);
})->with([
    'a decimal string and a lower-case code' => [['cost_minor_units' => '189.99', 'cost_currency' => 'eur']],
    'a float' => [['cost_minor_units' => 189.99, 'cost_currency' => 'EUR']],
    'a whole float' => [['cost_minor_units' => 18999.0, 'cost_currency' => 'EUR']],
    'a decimal string' => [['cost_minor_units' => '189.99', 'cost_currency' => 'EUR']],
    'an integer past PHP_INT_MAX, as a string' => [['cost_minor_units' => '9223372036854775808', 'cost_currency' => 'EUR']],
    'a lower-case code' => [['cost_minor_units' => 18999, 'cost_currency' => 'eur']],
    'a two-letter code' => [['cost_minor_units' => 18999, 'cost_currency' => 'EU']],
    'a four-letter code' => [['cost_minor_units' => 18999, 'cost_currency' => 'EURO']],
    'no amount' => [['cost_currency' => 'EUR']],
    'no currency' => [['cost_minor_units' => 18999]],
]);

it('takes raw cost columns on create when they are whole minor units and an upper-case code', function () {
    $listing = rawListing(['cost_minor_units' => '18999', 'cost_currency' => 'EUR']);

    expect(storedCost($listing->id))->toBe([18999, 'EUR'])
        ->and($listing->cost)->toEqual(Money::of(18999, 'EUR'));
});

it('refuses a raw cost column written directly on update, and leaves the stored cost as it was', function (string $column, mixed $value) {
    $listing = listing(listedItem(), supplierNamed('Summit'), Money::of(18999, 'USD'));

    $listing->{$column} = $value;

    expect(fn () => $listing->save())->toThrow(InvalidSupplierListing::class)
        ->and(storedCost($listing->id))->toBe([18999, 'USD']);
})->with([
    'a float amount' => ['cost_minor_units', 189.99],
    'a decimal-string amount' => ['cost_minor_units', '189.99'],
    'a lower-case code' => ['cost_currency', 'eur'],
]);

it('refuses raw cost columns given to update() and forceFill()', function () {
    $listing = listing(listedItem(), supplierNamed('Summit'), Money::of(18999, 'USD'));

    expect(fn () => $listing->update(['cost_minor_units' => '189.99']))->toThrow(InvalidSupplierListing::class);
    expect(fn () => $listing->refresh()->forceFill(['cost_minor_units' => 189.99, 'cost_currency' => 'eur'])->save())
        ->toThrow(InvalidSupplierListing::class);
    expect(storedCost($listing->id))->toBe([18999, 'USD']);
});

it('reads a cost set from new Money(…, \'eur\') as EUR at once, before any reload', function () {
    $listing = listing(listedItem(), supplierNamed('Summit'), new Money(1250, 'eur'));

    expect($listing->cost)->toEqual(Money::of(1250, 'EUR'))
        ->and($listing->cost->plus(Money::of(50, 'EUR')))->toEqual(Money::of(1300, 'EUR'))
        ->and(SupplierListingData::fromModel($listing)->cost)->toEqual(Money::of(1250, 'EUR'));

    $listing->cost = new Money(700, 'jpy');

    expect($listing->cost)->toEqual(Money::of(700, 'JPY'));

    $listing->save();

    expect($listing->cost)->toEqual(Money::of(700, 'JPY'))
        ->and(SupplierListing::findOrFail($listing->id)->cost)->toEqual(Money::of(700, 'JPY'))
        ->and(storedCost($listing->id))->toBe([700, 'JPY']);
});

it('round-trips the largest cost a 64-bit integer holds, exactly', function () {
    $listing = listing(listedItem(), supplierNamed('Summit'), Money::of(PHP_INT_MAX, 'USD'));

    expect(SupplierListing::findOrFail($listing->id)->cost->minorUnits)->toBe(PHP_INT_MAX)
        ->and(storedCost($listing->id)[0])->toBe(PHP_INT_MAX);
});

it('writes both cost columns when either changes, so two writers never leave a pair neither gave', function () {
    $saved = listing(listedItem(), supplierNamed('Summit'), Money::of(10000, 'USD'));

    $first = SupplierListing::findOrFail($saved->id);
    $second = SupplierListing::findOrFail($saved->id);

    $first->cost = Money::of(20000, 'USD');   // only the amount differs
    $second->cost = Money::of(10000, 'EUR');  // only the currency differs

    $first->save();
    expect(storedCost($saved->id))->toBe([20000, 'USD']);

    $second->save();
    expect(storedCost($saved->id))->toBe([10000, 'EUR'])
        ->and(SupplierListing::findOrFail($saved->id)->cost)->toEqual(Money::of(10000, 'EUR'));
});

it('leaves the cost columns alone when neither changed', function () {
    $saved = listing(listedItem(), supplierNamed('Summit'), Money::of(10000, 'USD'));
    $stale = SupplierListing::findOrFail($saved->id);

    SupplierListing::findOrFail($saved->id)->fill(['cost' => Money::of(5, 'EUR')])->save();
    $stale->update(['supplier_part_number' => 'PN-NEW']);

    expect(storedCost($saved->id))->toBe([5, 'EUR'])
        ->and(SupplierListing::findOrFail($saved->id)->supplier_part_number)->toBe('PN-NEW');
});

it('takes a variant only when it is one of the listing\'s item', function (string $case) {
    $item = listedItem();
    $other = CatalogItem::create(['merchant_id' => 'merchant-a', 'sku' => 'AP-INT-0002', 'name' => 'Throttle body']);
    $own = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'AP-INT-0001-BLK', 'options' => ['finish' => 'black']]);
    $foreign = CatalogItemVariant::create(['catalog_item_id' => $other->id, 'sku' => 'AP-INT-0002-RED', 'options' => ['finish' => 'red']]);

    $variantId = match ($case) {
        'matching' => $own->id,
        'null' => null,
        'of another item' => $foreign->id,
        'missing' => '00000000-0000-4000-8000-000000000000',
    };

    $make = fn () => listing($item, supplierNamed('Summit'), Money::of(18999, 'USD'), ['catalog_item_variant_id' => $variantId]);

    if (in_array($case, ['matching', 'null'], true)) {
        expect(SupplierListing::findOrFail($make()->id)->catalog_item_variant_id)->toBe($variantId);
    } else {
        expect($make)->toThrow(InvalidSupplierListing::class)
            ->and(SupplierListing::query()->count())->toBe(0);
    }
})->with(['matching', 'null', 'of another item', 'missing']);

it('checks the variant again when either the variant or the item changes', function () {
    $item = listedItem();
    $other = CatalogItem::create(['merchant_id' => 'merchant-a', 'sku' => 'AP-INT-0002', 'name' => 'Throttle body']);
    $own = CatalogItemVariant::create(['catalog_item_id' => $item->id, 'sku' => 'AP-INT-0001-BLK', 'options' => []]);
    $foreign = CatalogItemVariant::create(['catalog_item_id' => $other->id, 'sku' => 'AP-INT-0002-RED', 'options' => []]);

    $listing = listing($item, supplierNamed('Summit'), Money::of(18999, 'USD'), ['catalog_item_variant_id' => $own->id]);

    expect(fn () => $listing->update(['catalog_item_variant_id' => $foreign->id]))->toThrow(InvalidSupplierListing::class);
    expect(fn () => $listing->refresh()->update(['catalog_item_id' => $other->id]))->toThrow(InvalidSupplierListing::class);

    $listing->refresh()->update(['catalog_item_id' => $other->id, 'catalog_item_variant_id' => $foreign->id]);

    expect(SupplierListing::findOrFail($listing->id)->variant->is($foreign))->toBeTrue();
});

it('refuses a supplier and item of different merchants, on create and when either changes', function () {
    $item = listedItem();
    $stranger = Supplier::create(['merchant_id' => 'merchant-b', 'name' => 'Elsewhere']);

    expect(fn () => listing($item, $stranger, Money::of(18999, 'USD')))->toThrow(InvalidSupplierListing::class, 'merchant');

    $listing = listing($item, supplierNamed('Summit'), Money::of(18999, 'USD'));
    $foreignItem = CatalogItem::create(['merchant_id' => 'merchant-b', 'sku' => 'B-1', 'name' => 'Theirs']);

    expect(fn () => $listing->update(['supplier_id' => $stranger->id]))->toThrow(InvalidSupplierListing::class, 'merchant');
    expect(fn () => $listing->refresh()->update(['catalog_item_id' => $foreignItem->id]))->toThrow(InvalidSupplierListing::class, 'merchant');
    expect(SupplierListing::query()->count())->toBe(1);
});

it('refuses a listing whose item or supplier does not exist', function (string $missing) {
    $item = listedItem();
    $supplier = supplierNamed('Summit');
    $nobody = '00000000-0000-4000-8000-000000000000';

    SupplierListing::create([
        'catalog_item_id' => $missing === 'item' ? $nobody : $item->id,
        'supplier_id' => $missing === 'supplier' ? $nobody : $supplier->id,
        'cost' => Money::of(18999, 'USD'),
        'checked_at' => CarbonImmutable::now(),
    ]);
})->with(['item', 'supplier'])->throws(InvalidSupplierListing::class, 'does not exist');
