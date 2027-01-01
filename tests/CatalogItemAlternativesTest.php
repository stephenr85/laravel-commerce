<?php

use Illuminate\Support\Facades\DB;
use Rushing\Commerce\Exceptions\InvalidCatalogItemAlternative;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemAlternative;

/**
 * Sourcing 04: different brands are separate CatalogItems, linked as alternatives (ADR-0005).
 */
function altItem(string $sku, string $merchant = 'merchant-a'): CatalogItem
{
    return CatalogItem::create(['merchant_id' => $merchant, 'sku' => $sku, 'name' => "Intake {$sku}"]);
}

function altRows(): int
{
    return DB::table('commerce_catalog_item_alternatives')->count();
}

it('shows a link from both sides', function () {
    [$a, $b, $c] = [altItem('A'), altItem('B'), altItem('C')];

    $a->linkAlternative($b);

    expect($a->alternatives()->modelKeys())->toBe([$b->id])
        ->and($b->alternatives()->modelKeys())->toBe([$a->id])
        ->and($c->alternatives())->toBeEmpty();
});

it('stores one row per pair, lower id first, whichever side links', function () {
    [$a, $b] = [altItem('A'), altItem('B')];

    $b->linkAlternative($a);
    $row = DB::table('commerce_catalog_item_alternatives')->first();

    expect(altRows())->toBe(1)
        ->and([$row->catalog_item_id, $row->alternative_id])->toBe(CatalogItemAlternative::ordered($a->id, $b->id))
        ->and(strcmp($row->catalog_item_id, $row->alternative_id))->toBeLessThan(0)
        ->and($row->created_at)->not->toBeNull();
});

it('treats a second link of either order as a no-op', function () {
    [$a, $b] = [altItem('A'), altItem('B')];

    $a->linkAlternative($b);
    $a->linkAlternative($b);
    $b->linkAlternative($a);

    expect(altRows())->toBe(1)
        ->and($a->alternatives()->modelKeys())->toBe([$b->id]);
});

it('treats a link lost to a concurrent one as a no-op, leaving an outer transaction usable', function () {
    [$a, $b] = [altItem('A'), altItem('B')];
    [$first, $second] = CatalogItemAlternative::ordered($a->id, $b->id);
    // The other writer's row lands after linkAlternative's check found none, before its insert.
    $raced = false;
    DB::listen(function ($query) use (&$raced, $first, $second) {
        if (! $raced && str_contains($query->sql, 'exists') && str_contains($query->sql, 'commerce_catalog_item_alternatives')) {
            $raced = true;
            DB::table('commerce_catalog_item_alternatives')->insert(['catalog_item_id' => $first, 'alternative_id' => $second]);
        }
    });

    DB::transaction(function () use ($a, $b) {
        $a->linkAlternative($b);
        expect(altRows())->toBe(1);
        altItem('C');
    });

    expect($raced)->toBeTrue()
        ->and(altRows())->toBe(1)
        ->and(CatalogItem::where('sku', 'C')->exists())->toBeTrue();
});

it('unlinks from either side', function () {
    [$a, $b, $c] = [altItem('A'), altItem('B'), altItem('C')];
    $a->linkAlternative($b);
    $a->linkAlternative($c);

    $b->unlinkAlternative($a);
    expect($a->alternatives()->modelKeys())->toBe([$c->id])
        ->and($b->alternatives())->toBeEmpty();

    $a->unlinkAlternative($c);
    $a->unlinkAlternative($c);
    expect(altRows())->toBe(0);
});

it('refuses a self link', function () {
    $a = altItem('A');

    expect(fn () => $a->linkAlternative($a))->toThrow(InvalidCatalogItemAlternative::class, 'its own alternative')
        ->and(altRows())->toBe(0);
});

it('refuses a link across merchants', function () {
    [$a, $b] = [altItem('A'), altItem('B', 'merchant-b')];

    expect(fn () => $a->linkAlternative($b))->toThrow(InvalidCatalogItemAlternative::class, 'merchant')
        ->and(fn () => $b->linkAlternative($a))->toThrow(InvalidCatalogItemAlternative::class, 'merchant')
        ->and(altRows())->toBe(0);
});

it('checks the pair at its own save boundary, not only in linkAlternative', function () {
    [$a, $b, $x] = [altItem('A'), altItem('B'), altItem('X', 'merchant-b')];
    [$low, $high] = CatalogItemAlternative::ordered($a->id, $b->id);
    [$lowX, $highX] = CatalogItemAlternative::ordered($a->id, $x->id);

    expect(fn () => CatalogItemAlternative::create(['catalog_item_id' => $a->id, 'alternative_id' => $a->id]))
        ->toThrow(InvalidCatalogItemAlternative::class, 'its own alternative')
        ->and(fn () => CatalogItemAlternative::create(['catalog_item_id' => $lowX, 'alternative_id' => $highX]))
        ->toThrow(InvalidCatalogItemAlternative::class, 'merchant')
        ->and(fn () => CatalogItemAlternative::create(['catalog_item_id' => $high, 'alternative_id' => $low]))
        ->toThrow(InvalidCatalogItemAlternative::class, 'lower id first')
        ->and(fn () => CatalogItemAlternative::create(['catalog_item_id' => $low, 'alternative_id' => 'ffffffff-ffff-ffff-ffff-ffffffffffff']))
        ->toThrow(InvalidCatalogItemAlternative::class, 'does not exist')
        ->and(fn () => CatalogItemAlternative::create(['catalog_item_id' => $low]))
        ->toThrow(InvalidCatalogItemAlternative::class, 'does not exist')
        ->and(altRows())->toBe(0);
});

it('never changes a stored pair, and deletes only its own pair', function () {
    [$a, $b, $c] = [altItem('A'), altItem('B'), altItem('C')];
    $a->linkAlternative($b);
    $a->linkAlternative($c);
    [$low, $high] = CatalogItemAlternative::ordered($a->id, $b->id);
    $pair = CatalogItemAlternative::query()->where('catalog_item_id', $low)->where('alternative_id', $high)->firstOrFail();

    $pair->alternative_id = $c->id;
    expect(fn () => $pair->save())->toThrow(InvalidCatalogItemAlternative::class, 'never changed');

    $pair->refresh()->delete();
    expect(altRows())->toBe(1)
        ->and($a->alternatives()->modelKeys())->toBe([$c->id]);
});
