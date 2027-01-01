<?php

use Illuminate\Database\QueryException;
use Rushing\Commerce\Sourcing\Data\CatalogItem as CatalogItemData;
use Rushing\Commerce\Sourcing\Data\CatalogItemVariant as CatalogItemVariantData;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant;

/**
 * Sourcing 02: catalog items and their variants (ADR-0005, CONTEXT.md "Sourcing").
 */
function catalogItem(array $overrides = []): CatalogItem
{
    return CatalogItem::create(array_merge([
        'merchant_id' => 'merchant-a',
        'sku' => 'AP-INT-0001',
        'name' => 'Cold air intake',
        'brand' => 'K&N',
        'manufacturer_part_number' => '63-3070',
        'category_ref' => 'intake',
        'attributes' => ['finish' => 'black'],
    ], $overrides));
}

it('round-trips an item with a brand and part number through the model and the data class', function () {
    $item = catalogItem();

    $fresh = CatalogItem::findOrFail($item->id);
    $data = CatalogItemData::fromModel($fresh);

    expect($fresh->brand)->toBe('K&N')
        ->and($fresh->manufacturer_part_number)->toBe('63-3070')
        ->and($data->id)->toBe($item->id)
        ->and($data->merchantId)->toBe('merchant-a')
        ->and($data->sku)->toBe('AP-INT-0001')
        ->and($data->name)->toBe('Cold air intake')
        ->and($data->brand)->toBe('K&N')
        ->and($data->manufacturerPartNumber)->toBe('63-3070')
        ->and($data->categoryRef)->toBe('intake')
        ->and($data->preferredSupplierId)->toBeNull()
        ->and($data->attributes)->toBe(['finish' => 'black']);

    expect(CatalogItemData::from($data->toArray())->toArray())->toBe($data->toArray());
});

it('refuses a second item with the same SKU for the same merchant', function () {
    catalogItem();

    expect(fn () => catalogItem(['name' => 'Another']))->toThrow(QueryException::class);
});

it('accepts the same SKU for another merchant', function () {
    catalogItem();
    $other = catalogItem(['merchant_id' => 'merchant-b']);

    expect(CatalogItem::where('sku', 'AP-INT-0001')->count())->toBe(2)
        ->and($other->merchant_id)->toBe('merchant-b');
});

it('hangs variants off one item, their SKU unique within it', function () {
    $item = catalogItem();
    $other = catalogItem(['sku' => 'AP-INT-0002']);

    $small = $item->variants()->create(['sku' => 'V-30', 'name' => '30 in', 'options' => ['size' => '30in']]);
    $item->variants()->create(['sku' => 'V-33', 'options' => ['size' => '33in']]);
    $other->variants()->create(['sku' => 'V-30', 'options' => ['size' => '30in']]);

    expect($item->variants()->pluck('sku')->sort()->values()->all())->toBe(['V-30', 'V-33'])
        ->and($small->item->is($item))->toBeTrue();

    $data = CatalogItemVariantData::fromModel(CatalogItemVariant::findOrFail($small->id));
    expect($data->catalogItemId)->toBe($item->id)
        ->and($data->sku)->toBe('V-30')
        ->and($data->name)->toBe('30 in')
        ->and($data->options)->toBe(['size' => '30in']);

    expect(fn () => $item->variants()->create(['sku' => 'V-30', 'options' => ['size' => '31in']]))
        ->toThrow(QueryException::class);
});

it('reads its default tables when table_names leaves the keys unset', function () {
    $names = config('commerce.table_names');
    unset($names['catalog_items'], $names['catalog_item_variants']);
    config()->set('commerce.table_names', $names);

    expect((new CatalogItem)->getTable())->toBe('commerce_catalog_items')
        ->and((new CatalogItemVariant)->getTable())->toBe('commerce_catalog_item_variants');

    $item = catalogItem();
    expect(CatalogItem::findOrFail($item->id)->sku)->toBe('AP-INT-0001');
});
