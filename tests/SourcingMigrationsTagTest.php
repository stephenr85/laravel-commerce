<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Rushing\Commerce\CommerceServiceProvider;

/**
 * Sourcing 13: the sourcing and quoting stubs publish under a tag of their own,
 * `commerce-sourcing-migrations`, apart from the five core stubs in `commerce-migrations`.
 *
 * Each proof runs the provider's real register() and boot() after pointing the app at a temporary
 * host's database folder (package-tools reads a host's published names at boot), then the real
 * `vendor:publish`, then `migrate` of `migrations/shared` by its explicit path (the migrator reads a
 * folder non-recursively) on `host`, a database of its own that starts empty, not the suite's, which
 * TestCase has already given the sourcing tables. What ran is read from the host's migrations
 * ledger; what was published is read as raw files, so two copies of one name can't hide.
 *
 * Hosts (b) to (d) start from files an earlier publish left, written here under 2026-12-01 stamps:
 * what the one old tag stamped, whatever stamps this code would give now. After every migrate the
 * host's whole schema is compared, table for table, with what its ledger says ran.
 */
const SMT_CORE = [
    'shared/create_commerce_redemptions_table',
    'shared/create_commerce_credit_entries_table',
    'shared/create_commerce_auto_reload_configs_table',
    'shared/create_commerce_auto_reload_attempts_table',
    'shared/create_commerce_acp_tables',
];

const SMT_SOURCING = [
    'shared/create_commerce_catalog_items_table',
    'shared/create_commerce_catalog_item_variants_table',
    'shared/create_commerce_catalog_item_alternatives_table',
    'shared/create_commerce_exchange_rates_table',
    'shared/create_commerce_suppliers_table',
    'shared/create_commerce_supplier_listings_table',
    'shared/create_commerce_supplier_defaults_table',
    'shared/create_commerce_fee_templates_table',
    'shared/create_commerce_quotes_table',
    'shared/create_commerce_quote_revisions_table',
    'shared/add_commerce_catalog_starting_price_columns',
];

/** The six tables the five core stubs create (the ACP stub makes two). */
const SMT_CORE_TABLES = [
    'commerce_redemptions',
    'commerce_credit_entries',
    'commerce_auto_reload_configs',
    'commerce_auto_reload_attempts',
    'commerce_acp_checkout_sessions',
    'commerce_acp_orders',
];

const SMT_SOURCING_TABLES = [
    'commerce_catalog_items',
    'commerce_catalog_item_variants',
    'commerce_catalog_item_alternatives',
    'commerce_exchange_rates',
    'commerce_suppliers',
    'commerce_supplier_listings',
    'commerce_supplier_defaults',
    'commerce_fee_templates',
    'commerce_quotes',
    'commerce_quote_revisions',
];

const SMT_ADD = 'shared/add_commerce_catalog_starting_price_columns';

beforeEach(function () {
    $this->host = sys_get_temp_dir().'/commerce-sourcing-tag-'.bin2hex(random_bytes(6));
    (new Filesystem)->ensureDirectoryExists($this->host.'/migrations/shared');
    $this->app->useDatabasePath($this->host);
    $this->app->useConfigPath($this->host.'/config');

    config()->set('database.connections.host', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::purge('host');
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->host);
});

/** The provider's real register() and boot(), as the host's next artisan run would do them. */
function smtBoot(): void
{
    $provider = new CommerceServiceProvider(app());
    $provider->register();
    $provider->boot();
}

function smtPublish(string $tag, bool $force = false): void
{
    smtBoot();
    Artisan::call('vendor:publish', ['--tag' => $tag] + ($force ? ['--force' => true] : []));
}

/** @return list<string> the host's published files, raw basenames, sorted */
function smtFiles(string $host): array
{
    $files = array_map('basename', glob($host.'/migrations/shared/*') ?: []);
    sort($files);

    return $files;
}

/** @return array<string, string> a published name (shared/<stub>) => its file's bytes */
function smtCopies(string $host): array
{
    $copies = [];

    foreach (glob($host.'/migrations/shared/*.php') ?: [] as $path) {
        $copies['shared/'.preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_|\.php$/', '', basename($path))] = file_get_contents($path);
    }

    ksort($copies);

    return $copies;
}

/** @return list<string> the names (shared/<stub>) the host's ledger holds, in the order they ran */
function smtLedger(): array
{
    if (! Schema::connection('host')->hasTable('migrations')) {
        return [];
    }

    return DB::connection('host')->table('migrations')->orderBy('id')->pluck('migration')
        ->map(fn (string $migration): string => 'shared/'.preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $migration))
        ->all();
}

/** @return list<string> what one `migrate` of the host's shared folder ran, in order */
function smtMigrate(string $host): array
{
    $before = smtLedger();

    Artisan::call('migrate', [
        '--database' => 'host', '--path' => $host.'/migrations/shared', '--realpath' => true, '--force' => true,
    ]);

    return array_values(array_slice(smtLedger(), count($before)));
}

/** @return list<string> the host database's tables, sorted */
function smtTables(): array
{
    $tables = array_column(Schema::connection('host')->getTables(), 'name');
    sort($tables);

    return $tables;
}

/**
 * Write $names as an earlier publish left them: each stub's bytes under a 2026-12-01 stamp, in order.
 *
 * @param  list<string>  $names
 * @return array<string, string> name => path
 */
function smtSeed(string $host, array $names): array
{
    $paths = [];

    foreach (array_values($names) as $i => $name) {
        $path = sprintf('%s/migrations/shared/2026_12_01_%06d_%s.php', $host, $i + 1, basename($name));
        copy(dirname(__DIR__)."/database/migrations/{$name}.php.stub", $path);
        $paths[$name] = $path;
    }

    return $paths;
}

/** The two catalog copies as 02 published them, before sourcing 12's columns. */
function smtBefore12(array $paths): void
{
    foreach (['shared/create_commerce_catalog_items_table', 'shared/create_commerce_catalog_item_variants_table'] as $name) {
        $before12 = preg_replace("/\n[^\n]*(Starting price \\(sourcing 12\\)|starting_price_)[^\n]*/", '', file_get_contents($paths[$name]));
        expect($before12)->not->toContain('starting_price');
        file_put_contents($paths[$name], $before12);
    }
}

/**
 * The host's schema is exactly the ledger plus $tables, nothing more or less.
 *
 * @param  list<string>  $tables
 */
function smtAssertSchema(array $tables): void
{
    $expected = [...$tables, 'migrations'];
    sort($expected);

    expect(smtTables())->toBe($expected);
}

function smtAssertNoDuplicates(string $host): void
{
    $stripped = array_map(fn (string $file): string => preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $file), smtFiles($host));

    expect(count(array_unique($stripped)))->toBe(count($stripped));
}

describe('the two tags', function () {
    it('publish exactly the core five and the sourcing eleven, in order, the sourcing stamped after the core', function () {
        smtBoot();

        $core = ServiceProvider::pathsToPublish(CommerceServiceProvider::class, 'commerce-migrations');
        $sourcing = ServiceProvider::pathsToPublish(CommerceServiceProvider::class, CommerceServiceProvider::SOURCING_MIGRATIONS_TAG);
        $name = fn (string $source): string => 'shared/'.basename($source, '.php.stub');

        expect(CommerceServiceProvider::SOURCING_MIGRATIONS_TAG)->toBe('commerce-sourcing-migrations')
            ->and(array_map($name, array_keys($core)))->toBe(SMT_CORE)
            ->and(array_map($name, array_keys($sourcing)))->toBe(SMT_SOURCING)
            ->and(CommerceServiceProvider::SOURCING_MIGRATIONS)->toBe(SMT_SOURCING);

        // Stamps ascend through the core, then through the sourcing stubs, the add stub last, so a
        // provider-wide publish (--provider, which brings both tags) runs them in that order.
        $stamps = array_map(fn (string $to): string => substr(basename($to), 0, 17), [...array_values($core), ...array_values($sourcing)]);
        $sorted = $stamps;
        sort($sorted);

        expect($stamps)->toBe($sorted)
            ->and(count(array_unique($stamps)))->toBe(16);

        $provider = ServiceProvider::pathsToPublish(CommerceServiceProvider::class);
        expect(array_intersect_key($core + $sourcing, $provider))->toBe($core + $sourcing);

        // Published, both tags make their tables and nothing else.
        Artisan::call('vendor:publish', ['--tag' => 'commerce-migrations']);
        Artisan::call('vendor:publish', ['--tag' => 'commerce-sourcing-migrations']);

        expect(smtMigrate($this->host))->toBe([...SMT_CORE, ...SMT_SOURCING]);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);
    });

    it('come together from a provider-wide publish, the sixteen stamped core first and the add stub last', function () {
        smtBoot();
        Artisan::call('vendor:publish', ['--provider' => CommerceServiceProvider::class]);

        $stripped = array_map(fn (string $file): string => 'shared/'.preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_|\.php$/', '', $file), smtFiles($this->host));

        // smtFiles sorts by name, which is by stamp: the published order.
        expect($stripped)->toBe([...SMT_CORE, ...SMT_SOURCING])
            ->and(file_exists($this->host.'/config/commerce.php'))->toBeTrue()
            ->and(smtMigrate($this->host))->toBe([...SMT_CORE, ...SMT_SOURCING]);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);
    });
});

describe('host (a): never published a sourcing stub', function () {
    it('gets no sourcing file or table from commerce-migrations, and all of them from the new tag', function () {
        smtPublish('commerce-migrations');

        expect(smtFiles($this->host))->toHaveCount(5)
            ->and(array_keys(smtCopies($this->host)))->toBe(collect(SMT_CORE)->sort()->values()->all())
            ->and(smtMigrate($this->host))->toBe(SMT_CORE);
        smtAssertSchema(SMT_CORE_TABLES);

        smtPublish('commerce-sourcing-migrations');

        expect(smtFiles($this->host))->toHaveCount(16);
        smtAssertNoDuplicates($this->host);

        expect(smtMigrate($this->host))->toBe(SMT_SOURCING);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);

        foreach (['commerce_catalog_items', 'commerce_catalog_item_variants'] as $table) {
            expect(Schema::connection('host')->hasColumns($table, ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue();
        }
    });

    it('gets the sourcing stubs alone from the new tag, without the core', function () {
        smtPublish('commerce-sourcing-migrations');

        expect(array_keys(smtCopies($this->host)))->toBe(collect(SMT_SOURCING)->sort()->values()->all())
            ->and(smtFiles($this->host))->toHaveCount(11)
            ->and(smtMigrate($this->host))->toBe(SMT_SOURCING);
        smtAssertSchema(SMT_SOURCING_TABLES);
    });
});

describe('host (b): published all eleven under the old tag and ran them', function () {
    it('gets no new file and reruns nothing from either tag, plain or forced, with update_date_on_publish on', function (string $tag, bool $force) {
        config()->set('database.migrations.update_date_on_publish', true);
        smtSeed($this->host, [...SMT_CORE, ...SMT_SOURCING]);
        expect(smtMigrate($this->host))->toBe([...SMT_CORE, ...SMT_SOURCING]);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);
        $files = smtFiles($this->host);
        $copies = smtCopies($this->host);

        smtPublish($tag, $force);

        expect(smtFiles($this->host))->toBe($files)
            ->and(smtCopies($this->host))->toBe($copies)
            ->and(smtMigrate($this->host))->toBe([]);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);
    })->with([
        'commerce-migrations, plain' => ['commerce-migrations', false],
        'commerce-migrations, --force' => ['commerce-migrations', true],
        'commerce-sourcing-migrations, plain' => ['commerce-sourcing-migrations', false],
        'commerce-sourcing-migrations, --force' => ['commerce-sourcing-migrations', true],
    ]);
});

/**
 * Host (c) published every sourcing create before sourcing 12 added the add stub (between 12's
 * starting-price columns being wanted and 13): all ten creates, the two catalog ones in their pre-12
 * shape. A host that published only 02's catalog stubs is a host (d), below.
 */
describe('host (c): published all ten sourcing creates before sourcing 12', function () {
    beforeEach(function () {
        config()->set('database.migrations.update_date_on_publish', true);
        $this->seeded = smtSeed($this->host, [...SMT_CORE, ...array_diff(SMT_SOURCING, [SMT_ADD])]);
        smtBefore12($this->seeded);
        expect(smtMigrate($this->host))->toHaveCount(15)
            ->and(Schema::connection('host')->hasColumn('commerce_catalog_items', 'starting_price_minor_units'))->toBeFalse();
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);

        DB::connection('host')->table('commerce_catalog_items')->insert([
            'id' => 'item-1', 'merchant_id' => 'merchant-a', 'sku' => 'AP-INT-0001', 'name' => 'Cold air intake',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('host')->table('commerce_catalog_item_variants')->insert([
            'id' => 'variant-1', 'catalog_item_id' => 'item-1', 'sku' => 'AP-INT-0001-BLK', 'options' => '{"finish":"black"}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    it('gets nothing from commerce-migrations any more: the old upgrade line is superseded', function (bool $force) {
        $files = smtFiles($this->host);

        smtPublish('commerce-migrations', $force);

        expect(smtFiles($this->host))->toBe($files)
            ->and(smtMigrate($this->host))->toBe([])
            ->and(Schema::connection('host')->hasColumn('commerce_catalog_items', 'starting_price_minor_units'))->toBeFalse();
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);
    })->with(['plain' => false, '--force' => true]);

    it('gets one new file from the new tag, the add stub, which runs once and keeps every row', function (bool $force) {
        $files = smtFiles($this->host);

        smtPublish('commerce-sourcing-migrations', $force);
        $new = array_values(array_diff(smtFiles($this->host), $files));

        expect($new)->toHaveCount(1)
            ->and($new[0])->toEndWith('_add_commerce_catalog_starting_price_columns.php')
            ->and(smtFiles($this->host))->toHaveCount(16)
            ->and(array_values(array_intersect(smtFiles($this->host), $files)))->toBe($files);
        smtAssertNoDuplicates($this->host);

        expect(smtMigrate($this->host))->toBe([SMT_ADD])
            ->and(smtMigrate($this->host))->toBe([]);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);

        foreach (['commerce_catalog_items', 'commerce_catalog_item_variants'] as $table) {
            expect(Schema::connection('host')->hasColumns($table, ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue();
        }

        expect(DB::connection('host')->table('commerce_catalog_items')->pluck('sku')->all())->toBe(['AP-INT-0001'])
            ->and(DB::connection('host')->table('commerce_catalog_item_variants')->pluck('sku')->all())->toBe(['AP-INT-0001-BLK'])
            ->and(DB::connection('host')->table('commerce_catalog_items')->value('starting_price_minor_units'))->toBeNull();
    })->with(['plain' => false, '--force' => true]);
});

describe('host (d): published some of the sourcing stubs', function () {
    it('gets only the missing files, and the ones it had keep their names', function (bool $force) {
        config()->set('database.migrations.update_date_on_publish', true);
        $had = ['shared/create_commerce_catalog_items_table', 'shared/create_commerce_catalog_item_variants_table', 'shared/create_commerce_suppliers_table'];
        $seeded = smtSeed($this->host, [...SMT_CORE, ...$had]);
        expect(smtMigrate($this->host))->toBe([...SMT_CORE, ...$had]);
        $files = smtFiles($this->host);

        smtPublish('commerce-sourcing-migrations', $force);

        $missing = array_values(array_diff(SMT_SOURCING, $had));
        expect(smtFiles($this->host))->toHaveCount(16)
            ->and(array_values(array_intersect(smtFiles($this->host), $files)))->toBe($files)
            ->and(array_map('basename', $seeded))->each->toBeIn(smtFiles($this->host));
        smtAssertNoDuplicates($this->host);

        expect(smtMigrate($this->host))->toBe($missing);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);
    })->with(['plain' => false, '--force' => true]);

    /**
     * What sourcing 02 registered (fe3ebb8): the core five and the two catalog creates, nothing more.
     * Such a host, in 02's shape with rows, gets nine files from the new tag: the eight other creates
     * and the add stub, which gives the two catalog tables their columns and keeps their rows.
     */
    it('that published only 02\'s two catalog stubs gets the nine others, the add stub last, keeping its rows', function (bool $force) {
        config()->set('database.migrations.update_date_on_publish', true);
        $catalog = ['shared/create_commerce_catalog_items_table', 'shared/create_commerce_catalog_item_variants_table'];
        $seeded = smtSeed($this->host, [...SMT_CORE, ...$catalog]);
        smtBefore12($seeded);
        expect(smtMigrate($this->host))->toBe([...SMT_CORE, ...$catalog]);
        smtAssertSchema([...SMT_CORE_TABLES, 'commerce_catalog_items', 'commerce_catalog_item_variants']);
        expect(Schema::connection('host')->hasColumn('commerce_catalog_items', 'starting_price_minor_units'))->toBeFalse();

        DB::connection('host')->table('commerce_catalog_items')->insert([
            'id' => 'item-1', 'merchant_id' => 'merchant-a', 'sku' => 'AP-INT-0001', 'name' => 'Cold air intake',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('host')->table('commerce_catalog_item_variants')->insert([
            'id' => 'variant-1', 'catalog_item_id' => 'item-1', 'sku' => 'AP-INT-0001-BLK', 'options' => '{"finish":"black"}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $files = smtFiles($this->host);
        $copies = smtCopies($this->host);

        smtPublish('commerce-sourcing-migrations', $force);

        $missing = array_values(array_diff(SMT_SOURCING, $catalog));
        expect($missing)->toHaveCount(9)
            ->and(end($missing))->toBe(SMT_ADD)
            ->and(smtFiles($this->host))->toHaveCount(16)
            ->and(array_values(array_intersect(smtFiles($this->host), $files)))->toBe($files);
        smtAssertNoDuplicates($this->host);

        if (! $force) {
            // A plain publish leaves 02's copies as they were; --force rewrites them in place, never reruns them.
            expect(array_intersect_key(smtCopies($this->host), $copies))->toBe($copies);
        }

        expect(smtMigrate($this->host))->toBe($missing)
            ->and(smtMigrate($this->host))->toBe([]);
        smtAssertSchema([...SMT_CORE_TABLES, ...SMT_SOURCING_TABLES]);

        foreach (['commerce_catalog_items', 'commerce_catalog_item_variants'] as $table) {
            expect(Schema::connection('host')->hasColumns($table, ['starting_price_minor_units', 'starting_price_currency']))->toBeTrue();
        }

        expect(DB::connection('host')->table('commerce_catalog_items')->pluck('sku')->all())->toBe(['AP-INT-0001'])
            ->and(DB::connection('host')->table('commerce_catalog_item_variants')->pluck('sku')->all())->toBe(['AP-INT-0001-BLK'])
            ->and(DB::connection('host')->table('commerce_catalog_items')->value('starting_price_minor_units'))->toBeNull();
    })->with(['plain' => false, '--force' => true]);
});
