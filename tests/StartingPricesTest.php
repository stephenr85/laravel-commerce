<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Rushing\Commerce\CommerceServiceProvider;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidStartingPrice;
use Rushing\Commerce\Sourcing\Data\CatalogItem as CatalogItemData;
use Rushing\Commerce\Sourcing\Data\CatalogItemVariant as CatalogItemVariantData;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant;

/**
 * Sourcing 12: a Starting price (CONTEXT.md), an indicative "from" figure on a CatalogItem and a
 * CatalogItemVariant, never settled and never sold at. Two nullable columns, both or neither.
 */
function spItem(array $overrides = []): CatalogItem
{
    return CatalogItem::create(array_merge([
        'merchant_id' => 'merchant-a',
        'sku' => 'AP-INT-0001',
        'name' => 'Cold air intake',
    ], $overrides));
}

function spVariant(CatalogItem $item, array $overrides = []): CatalogItemVariant
{
    return CatalogItemVariant::create(array_merge([
        'catalog_item_id' => $item->id,
        'sku' => $item->sku.'-BLK',
        'options' => ['finish' => 'black'],
    ], $overrides));
}

/** @return array{0: mixed, 1: mixed} */
function spStored(string $table, string $id): array
{
    $row = DB::table($table)->where('id', $id)->first();

    return [$row->starting_price_minor_units, $row->starting_price_currency];
}

describe('reading a starting price', function () {
    it('reads an item\'s two columns as Money', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);

        expect(CatalogItem::findOrFail($item->id)->startingPrice())->toEqual(Money::of(129900, 'USD'));
    });

    it('is null when there is none, on an item and on a variant of an item without one', function () {
        $item = spItem();

        expect(CatalogItem::findOrFail($item->id)->startingPrice())->toBeNull()
            ->and(CatalogItemVariant::findOrFail(spVariant($item)->id)->startingPrice())->toBeNull();
    });

    it('falls back from a variant without one to its item\'s', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);
        $variant = spVariant($item);

        expect(CatalogItemVariant::findOrFail($variant->id)->startingPrice())->toEqual(Money::of(129900, 'USD'))
            ->and(CatalogItemVariant::findOrFail($variant->id)->ownStartingPrice())->toBeNull();
    });

    it('takes the variant\'s own over its item\'s', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);
        $variant = spVariant($item, ['starting_price_minor_units' => 99900, 'starting_price_currency' => 'EUR']);

        expect(CatalogItemVariant::findOrFail($variant->id)->startingPrice())->toEqual(Money::of(99900, 'EUR'));
    });

    it('falls back by whole price: never the variant\'s amount in the item\'s currency', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);
        $variant = spVariant($item);

        // A row written around the model with only the amount (a query-builder update skips the check).
        DB::table('commerce_catalog_item_variants')->where('id', $variant->id)->update(['starting_price_minor_units' => 5]);

        expect(CatalogItemVariant::findOrFail($variant->id)->startingPrice())->toEqual(Money::of(129900, 'USD'));

        DB::table('commerce_catalog_item_variants')->where('id', $variant->id)
            ->update(['starting_price_minor_units' => null, 'starting_price_currency' => 'EUR']);

        expect(CatalogItemVariant::findOrFail($variant->id)->startingPrice())->toEqual(Money::of(129900, 'USD'));
    });

    it('returns a fresh Money every call, so changing one changes nothing stored', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);
        $variant = spVariant($item);

        $first = $item->startingPrice();
        $first->minorUnits = 1;
        $first->currency = 'JPY';

        $fromVariant = $variant->startingPrice();
        $fromVariant->minorUnits = 2;

        expect($item->startingPrice())->toEqual(Money::of(129900, 'USD'))
            ->and($item->startingPrice())->not->toBe($item->startingPrice())
            ->and($variant->startingPrice())->toEqual(Money::of(129900, 'USD'))
            ->and($item->isDirty())->toBeFalse()
            ->and(spStored('commerce_catalog_items', $item->id))->toBe([129900, 'USD']);
    });
});

describe('saving a starting price', function () {
    it('refuses an amount without a currency, or a currency without an amount, on either model', function (string $model, string $set) {
        $columns = $set === 'amount'
            ? ['starting_price_minor_units' => 129900]
            : ['starting_price_currency' => 'USD'];

        $save = $model === 'item'
            ? fn () => spItem($columns)
            : fn () => spVariant(spItem(), $columns);

        expect($save)->toThrow(InvalidStartingPrice::class, 'an amount and a currency together or neither');
    })->with([
        'item, amount only' => ['item', 'amount'],
        'item, currency only' => ['item', 'currency'],
        'variant, amount only' => ['variant', 'amount'],
        'variant, currency only' => ['variant', 'currency'],
    ]);

    it('refuses clearing one column of a stored pair', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);

        expect(fn () => CatalogItem::findOrFail($item->id)->update(['starting_price_currency' => null]))
            ->toThrow(InvalidStartingPrice::class)
            ->and(spStored('commerce_catalog_items', $item->id))->toBe([129900, 'USD']);
    });

    it('stores the currency upper-case however it was written', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'usd']);
        $variant = spVariant($item)->setStartingPrice(new Money(99900, 'eur'));
        $variant->save();

        expect(spStored('commerce_catalog_items', $item->id))->toBe([129900, 'USD'])
            ->and(spStored('commerce_catalog_item_variants', $variant->id))->toBe([99900, 'EUR']);
    });

    it('refuses an amount that is not whole non-negative minor units, and a currency that is not three letters', function (array $columns) {
        expect(fn () => spItem($columns))->toThrow(InvalidStartingPrice::class);
    })->with([
        'negative' => [['starting_price_minor_units' => -1, 'starting_price_currency' => 'USD']],
        'fractional' => [['starting_price_minor_units' => 12.5, 'starting_price_currency' => 'USD']],
        'decimal string' => [['starting_price_minor_units' => '12.50', 'starting_price_currency' => 'USD']],
        'two letters' => [['starting_price_minor_units' => 100, 'starting_price_currency' => 'US']],
        'digits' => [['starting_price_minor_units' => 100, 'starting_price_currency' => '840']],
        'trailing newline' => [['starting_price_minor_units' => 100, 'starting_price_currency' => "usd\n"]],
        'amount with a trailing newline' => [['starting_price_minor_units' => "100\n", 'starting_price_currency' => 'USD']],
    ]);

    it('takes a whole-number string as its integer, and zero', function () {
        $item = spItem(['starting_price_minor_units' => '129900', 'starting_price_currency' => 'USD']);
        $free = spItem(['sku' => 'AP-INT-0002', 'starting_price_minor_units' => 0, 'starting_price_currency' => 'USD']);

        expect(spStored('commerce_catalog_items', $item->id))->toBe([129900, 'USD'])
            ->and($free->startingPrice())->toEqual(Money::of(0, 'USD'));
    });

    it('sets and clears both columns at once through setStartingPrice()', function () {
        $item = spItem()->setStartingPrice(Money::of(129900, 'USD'));
        $item->save();

        expect(spStored('commerce_catalog_items', $item->id))->toBe([129900, 'USD']);

        $item->setStartingPrice(null)->save();

        expect(spStored('commerce_catalog_items', $item->id))->toBe([null, null])
            ->and(CatalogItem::findOrFail($item->id)->startingPrice())->toBeNull();
    });

    it('writes both columns when either changes, so two writers never leave a pair neither gave', function (string $model) {
        $item = spItem(['starting_price_minor_units' => 10000, 'starting_price_currency' => 'USD']);
        [$class, $table, $id] = $model === 'item'
            ? [CatalogItem::class, 'commerce_catalog_items', $item->id]
            : [CatalogItemVariant::class, 'commerce_catalog_item_variants', spVariant($item, ['starting_price_minor_units' => 10000, 'starting_price_currency' => 'USD'])->id];

        $first = $class::findOrFail($id);
        $second = $class::findOrFail($id);

        $first->update(['starting_price_minor_units' => 20000]);   // only the amount differs
        expect(spStored($table, $id))->toBe([20000, 'USD']);

        $second->update(['starting_price_currency' => 'EUR']);     // only the currency differs
        expect(spStored($table, $id))->toBe([10000, 'EUR']);

        // And the other way round: the currency writer first, then the amount writer.
        $third = $class::findOrFail($id);
        $fourth = $class::findOrFail($id);

        $third->update(['starting_price_currency' => 'GBP']);
        expect(spStored($table, $id))->toBe([10000, 'GBP']);

        $fourth->update(['starting_price_minor_units' => 30000]);
        expect(spStored($table, $id))->toBe([30000, 'EUR']);
    })->with(['item', 'variant']);

    it('leaves the columns alone when neither changed', function () {
        $item = spItem(['starting_price_minor_units' => 10000, 'starting_price_currency' => 'USD']);
        $stale = CatalogItem::findOrFail($item->id);

        CatalogItem::findOrFail($item->id)->setStartingPrice(Money::of(5, 'EUR'))->save();
        $stale->update(['name' => 'Cold air intake, long']);

        expect(spStored('commerce_catalog_items', $item->id))->toBe([5, 'EUR'])
            ->and(CatalogItem::findOrFail($item->id)->name)->toBe('Cold air intake, long');
    });
});

describe('quiet writes (codex, amend)', function () {
    /** A model of the kind asked, unsaved or saved, for the quiet paths. */
    function spQuietModel(string $model, bool $saved, array $columns = []): CatalogItem|CatalogItemVariant
    {
        $sku = 'AP-INT-'.bin2hex(random_bytes(4));
        $item = $model === 'variant' ? spItem(['sku' => $sku]) : null;
        $attributes = $model === 'item'
            ? ['merchant_id' => 'merchant-a', 'sku' => $sku, 'name' => 'Throttle body']
            : ['catalog_item_id' => $item->id, 'sku' => $sku.'-RED', 'options' => ['finish' => 'red']];
        $class = $model === 'item' ? CatalogItem::class : CatalogItemVariant::class;

        if (! $saved) {
            return new $class(array_merge($attributes, $columns));
        }

        return $class::create(array_merge($attributes, $columns));
    }

    it('refuses a half pair or a negative amount on a quiet insert and a quiet update', function (string $model, string $path, array $columns) {
        if ($path === 'insert') {
            $write = fn () => spQuietModel($model, false, $columns)->saveQuietly();
            expect($write)->toThrow(InvalidStartingPrice::class);

            return;
        }

        $saved = spQuietModel($model, true);
        $table = $saved->getTable();

        expect(fn () => $saved->updateQuietly($columns))->toThrow(InvalidStartingPrice::class)
            ->and(spStored($table, $saved->id))->toBe([null, null]);
    })->with(['item', 'variant'])->with(['insert', 'update'])->with([
        'amount only' => [['starting_price_minor_units' => 100]],
        'currency only' => [['starting_price_currency' => 'USD']],
        'negative' => [['starting_price_minor_units' => -1, 'starting_price_currency' => 'USD']],
    ]);

    it('stores a lower-case currency upper-case on a quiet insert and a quiet update', function (string $model) {
        $inserted = spQuietModel($model, false, ['starting_price_minor_units' => 100, 'starting_price_currency' => 'usd']);
        $inserted->saveQuietly();

        $updated = spQuietModel($model, true);
        $updated->updateQuietly(['starting_price_minor_units' => 200, 'starting_price_currency' => 'eur']);

        expect(spStored($inserted->getTable(), $inserted->id))->toBe([100, 'USD'])
            ->and(spStored($updated->getTable(), $updated->id))->toBe([200, 'EUR']);
    })->with(['item', 'variant']);

    it('refuses clearing one column of a stored pair quietly, and writes both columns quietly', function (string $model) {
        $saved = spQuietModel($model, true, ['starting_price_minor_units' => 10000, 'starting_price_currency' => 'USD']);
        $table = $saved->getTable();
        $stale = $saved::findOrFail($saved->id);

        expect(fn () => $saved::findOrFail($saved->id)->updateQuietly(['starting_price_currency' => null]))
            ->toThrow(InvalidStartingPrice::class);

        $saved::findOrFail($saved->id)->updateQuietly(['starting_price_currency' => 'EUR']);
        $stale->updateQuietly(['starting_price_minor_units' => 30000]);

        expect(spStored($table, $saved->id))->toBe([30000, 'USD']);
    })->with(['item', 'variant']);
});

describe('a variant moved to another item (codex, amend)', function () {
    it('shows the new item\'s price, not a loaded old one, and its Data pairs the new id with it', function (bool $save) {
        $a = spItem(['starting_price_minor_units' => 10000, 'starting_price_currency' => 'USD']);
        $b = spItem(['sku' => 'AP-INT-0002', 'starting_price_minor_units' => 20000, 'starting_price_currency' => 'EUR']);
        $variant = spVariant($a);

        expect($variant->startingPrice())->toEqual(Money::of(10000, 'USD'))
            ->and($variant->relationLoaded('item'))->toBeTrue();

        $variant->catalog_item_id = $b->id;
        if ($save) {
            $variant->save();
        }

        $data = CatalogItemVariantData::fromModel($variant);

        expect($variant->startingPrice())->toEqual(Money::of(20000, 'EUR'))
            ->and($data->catalogItemId)->toBe($b->id)
            ->and($data->startingPrice)->toEqual(Money::of(20000, 'EUR'));
    })->with(['saved' => true, 'not yet saved' => false]);

    it('shows no price after a move to an item without one', function () {
        $a = spItem(['starting_price_minor_units' => 10000, 'starting_price_currency' => 'USD']);
        $b = spItem(['sku' => 'AP-INT-0002']);
        $variant = spVariant($a);
        $variant->startingPrice();

        $variant->update(['catalog_item_id' => $b->id]);

        expect($variant->startingPrice())->toBeNull();
    });
});

describe('the Data classes', function () {
    it('carry the starting price, the variant\'s as it shows it, at schema version 2', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);
        $variant = spVariant($item);

        expect(CatalogItemData::fromModel($item)->startingPrice)->toEqual(Money::of(129900, 'USD'))
            ->and(CatalogItemVariantData::fromModel($variant)->startingPrice)->toEqual(Money::of(129900, 'USD'))
            ->and(CatalogItemData::fromModel(spItem(['sku' => 'AP-INT-0002']))->startingPrice)->toBeNull()
            ->and(CatalogItemData::schemaVersion())->toBe(2)
            ->and(CatalogItemVariantData::schemaVersion())->toBe(2);
    });

    it('round-trip the starting price through an array', function () {
        $item = spItem(['starting_price_minor_units' => 129900, 'starting_price_currency' => 'USD']);
        $data = CatalogItemData::fromModel($item);

        expect($data->toArray()['startingPrice'])->toBe(['minorUnits' => 129900, 'currency' => 'USD'])
            ->and(CatalogItemData::from($data->toArray())->toArray())->toBe($data->toArray());
    });

    it('still read a version 1 array without the field, as no starting price', function () {
        $item = CatalogItemData::from([
            'id' => 'item-1', 'merchantId' => 'merchant-a', 'sku' => 'AP-INT-0001', 'name' => 'Cold air intake',
            'brand' => null, 'manufacturerPartNumber' => null, 'categoryRef' => null, 'preferredSupplierId' => null,
            'attributes' => null,
        ]);
        $variant = CatalogItemVariantData::from([
            'id' => 'variant-1', 'catalogItemId' => 'item-1', 'sku' => 'AP-INT-0001-BLK', 'options' => ['finish' => 'black'],
            'name' => null,
        ]);

        expect($item->startingPrice)->toBeNull()
            ->and($item->sku)->toBe('AP-INT-0001')
            ->and($variant->startingPrice)->toBeNull()
            ->and($variant->options)->toBe(['finish' => 'black']);
    });
});

/**
 * The migration path. A host that published and ran every sourcing create before sourcing 12 (host (c)
 * in tests/SourcingMigrationsTagTest.php; one with only 02's two catalog creates is its host (d)) gets
 * the columns from the add stub on its next `vendor:publish --tag=commerce-sourcing-migrations` and `migrate`: package-tools'
 * generateMigrationName reuses an already-published copy's filename, so 02's copies are skipped (or
 * overwritten in place with --force) and never run again. Since sourcing 13 the sourcing stubs have that
 * tag of their own; before it they came with `commerce-migrations` (tests/SourcingMigrationsTagTest.php
 * proves the move, host (c) among them).
 */
describe('a host that ran 02 before the columns existed', function () {
    beforeEach(function () {
        $this->host = sys_get_temp_dir().'/commerce-starting-price-'.bin2hex(random_bytes(6));
        (new Filesystem)->ensureDirectoryExists($this->host.'/migrations/shared');
        $this->app->useDatabasePath($this->host);
    });

    afterEach(function () {
        (new Filesystem)->deleteDirectory($this->host);
    });

    /**
     * What the provider does at boot: stamp a destination per stub, reusing a published name, for the
     * core tag (package-tools) and the sourcing tag (sourcing 13, the same generateMigrationName).
     */
    function spRegisterPublishes(): void
    {
        $provider = new CommerceServiceProvider(app());
        $provider->register();
        (fn () => $this->bootPackageMigrations())->call($provider);
        (fn () => $this->bootSourcingMigrations())->call($provider);
    }

    /**
     * The migrations a run recorded as run, in order: the repository's rows added by $run.
     *
     * @return list<string>
     */
    function spRan(Closure $run, ?string $connection = null): array
    {
        $recorded = fn () => Schema::connection($connection)->hasTable('migrations')
            ? DB::connection($connection)->table('migrations')->orderBy('id')->pluck('migration')->all()
            : [];
        $before = $recorded();
        $run();

        return array_values(array_diff($recorded(), $before));
    }

    /** @return array<string, string> published basename without its timestamp => full path */
    function spPublished(string $host): array
    {
        $files = [];

        foreach (glob($host.'/migrations/shared/*.php') as $path) {
            $files[preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path))] = $path;
        }

        ksort($files);

        return $files;
    }

    /**
     * Put the host where a publish and migrate before sourcing 12 left it: every stub but the add
     * stub published and recorded as run, the two catalog copies in 02's shape (this ticket's
     * three lines taken out), both catalog tables built from those copies and holding rows.
     */
    function spHostBefore12(string $host): void
    {
        spRegisterPublishes();
        Artisan::call('vendor:publish', ['--tag' => 'commerce-sourcing-migrations']);

        $published = spPublished($host);
        (new Filesystem)->delete($published['add_commerce_catalog_starting_price_columns.php']);
        unset($published['add_commerce_catalog_starting_price_columns.php']);

        foreach (['catalog_items', 'catalog_item_variants'] as $table) {
            $path = $published["create_commerce_{$table}_table.php"];
            $before12 = preg_replace("/\n[^\n]*(Starting price \\(sourcing 12\\)|starting_price_)[^\n]*/", '', file_get_contents($path));
            expect($before12)->not->toContain('starting_price');
            file_put_contents($path, $before12);

            Schema::drop("commerce_{$table}");
            (include $path)->up();
        }

        $repository = app('migration.repository');
        if (! $repository->repositoryExists()) {
            $repository->createRepository();
        }
        foreach ($published as $path) {
            $repository->log(basename($path, '.php'), 1);
        }

        expect(Schema::hasColumn('commerce_catalog_items', 'starting_price_minor_units'))->toBeFalse()
            ->and(Schema::hasColumn('commerce_catalog_item_variants', 'starting_price_currency'))->toBeFalse();

        DB::table('commerce_catalog_items')->insert([
            'id' => 'item-1', 'merchant_id' => 'merchant-a', 'sku' => 'AP-INT-0001', 'name' => 'Cold air intake',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commerce_catalog_item_variants')->insert([
            'id' => 'variant-1', 'catalog_item_id' => 'item-1', 'sku' => 'AP-INT-0001-BLK', 'options' => '{"finish":"black"}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    function spAssertColumnsArrivedRowsKept(): void
    {
        foreach (['commerce_catalog_items', 'commerce_catalog_item_variants'] as $table) {
            expect(Schema::hasColumns($table, ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue();
        }

        expect(DB::table('commerce_catalog_items')->pluck('sku')->all())->toBe(['AP-INT-0001'])
            ->and(DB::table('commerce_catalog_item_variants')->pluck('sku')->all())->toBe(['AP-INT-0001-BLK'])
            ->and(CatalogItem::findOrFail('item-1')->startingPrice())->toBeNull();

        CatalogItem::findOrFail('item-1')->setStartingPrice(Money::of(129900, 'USD'))->save();

        expect(CatalogItemVariant::findOrFail('variant-1')->startingPrice())->toEqual(Money::of(129900, 'USD'));
    }

    it('gets the columns from the add stub on a plain republish and migrate, keeping its rows', function () {
        spHostBefore12($this->host);
        $copies = spPublished($this->host);
        $before = array_map(fn ($path) => [basename($path), file_get_contents($path)], $copies);

        spRegisterPublishes();
        Artisan::call('vendor:publish', ['--tag' => 'commerce-sourcing-migrations']);
        $after = spPublished($this->host);

        // Every copy it had kept its name and its bytes; the one new file is the add stub.
        expect(array_keys(array_diff_key($after, $copies)))->toBe(['add_commerce_catalog_starting_price_columns.php'])
            ->and(array_map(fn ($path) => [basename($path), file_get_contents($path)], array_intersect_key($after, $copies)))->toBe($before);

        $ran = spRan(fn () => Artisan::call('migrate', ['--path' => $this->host.'/migrations/shared', '--realpath' => true, '--force' => true]));

        expect($ran)->toBe([basename($after['add_commerce_catalog_starting_price_columns.php'], '.php')]);
        spAssertColumnsArrivedRowsKept();
    });

    it('gets them the same way on a forced republish, which rewrites 02\'s copies in place but never reruns them', function () {
        spHostBefore12($this->host);
        $copies = spPublished($this->host);

        spRegisterPublishes();
        Artisan::call('vendor:publish', ['--tag' => 'commerce-sourcing-migrations', '--force' => true]);
        $after = spPublished($this->host);

        expect(array_map('basename', array_intersect_key($after, $copies)))->toBe(array_map('basename', $copies))
            ->and(file_get_contents($after['create_commerce_catalog_items_table.php']))->toContain('starting_price_minor_units');

        // What a host that topped up only inside 02's stub would get: the rewritten copies are not run,
        // by the migrations repository, whose record is what `migrate` skips by.
        $ran = spRan(fn () => Artisan::call('migrate', ['--path' => $this->host.'/migrations/shared', '--realpath' => true, '--force' => true]));

        expect($ran)->toBe([basename($after['add_commerce_catalog_starting_price_columns.php'], '.php')]);
        spAssertColumnsArrivedRowsKept();
    });

    it('a fresh install, published and migrated, gets the columns from both creates, and the add stub then changes nothing', function () {
        config()->set('database.connections.fresh', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $fresh = Schema::connection('fresh');

        spRegisterPublishes();
        Artisan::call('vendor:publish', ['--tag' => 'commerce-sourcing-migrations']);
        $published = spPublished($this->host);
        $add = $published['add_commerce_catalog_starting_price_columns.php'];

        // The creates first, with the add stub held back, to read the shape they alone give.
        (new Filesystem)->move($add, $this->host.'/held-back.php');
        $migrate = fn () => Artisan::call('migrate', ['--database' => 'fresh', '--path' => $this->host.'/migrations/shared', '--realpath' => true, '--force' => true]);
        $creates = spRan($migrate, 'fresh');

        $tables = ['commerce_catalog_items', 'commerce_catalog_item_variants'];
        $shape = [];
        foreach ($tables as $table) {
            expect($fresh->hasColumns($table, ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue();
            $shape[$table] = $fresh->getColumns($table);
        }

        (new Filesystem)->move($this->host.'/held-back.php', $add);
        $then = spRan($migrate, 'fresh');

        $expected = array_map(fn ($path) => basename($path, '.php'), array_diff_key($published, ['add_commerce_catalog_starting_price_columns.php' => true]));
        sort($expected);

        expect($creates)->toBe($expected)
            ->and($then)->toBe([basename($add, '.php')]);

        foreach ($tables as $table) {
            expect($fresh->getColumns($table))->toBe($shape[$table]);
        }
    });

    it('the add stub adds only the column a partly upgraded table lacks', function () {
        Schema::table('commerce_catalog_items', fn (Blueprint $table) => $table->dropColumn('starting_price_currency'));

        (include __DIR__.'/../database/migrations/shared/add_commerce_catalog_starting_price_columns.php.stub')->up();

        expect(Schema::hasColumns('commerce_catalog_items', ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue()
            ->and(spItem(['starting_price_minor_units' => 100, 'starting_price_currency' => 'USD'])->startingPrice())
            ->toEqual(Money::of(100, 'USD'));
    });

    it('the add stub reaches the host\'s own table names', function () {
        config()->set('commerce.table_names.catalog_items', 'shop_items');
        config()->set('commerce.table_names.catalog_item_variants', 'shop_item_variants');
        foreach (['shop_items', 'shop_item_variants'] as $table) {
            Schema::create($table, function (Blueprint $blueprint): void {
                $blueprint->uuid('id')->primary();
                $blueprint->string('sku');
            });
        }
        DB::table('shop_items')->insert(['id' => 'item-1', 'sku' => 'AP-INT-0001']);

        (include __DIR__.'/../database/migrations/shared/add_commerce_catalog_starting_price_columns.php.stub')->up();

        expect(Schema::hasColumns('shop_items', ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue()
            ->and(Schema::hasColumns('shop_item_variants', ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue()
            ->and(DB::table('shop_items')->pluck('sku')->all())->toBe(['AP-INT-0001']);
    });

    it('the add stub creates no table a host never published', function () {
        Schema::drop('commerce_catalog_item_variants');

        (include __DIR__.'/../database/migrations/shared/add_commerce_catalog_starting_price_columns.php.stub')->up();

        expect(Schema::hasTable('commerce_catalog_item_variants'))->toBeFalse()
            ->and(Schema::hasColumn('commerce_catalog_items', 'starting_price_currency'))->toBeTrue();
    });
});
