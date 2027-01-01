<?php

namespace Rushing\Commerce\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Rushing\Commerce\CommerceServiceProvider;
use Rushing\Popcorn\Laravel\PopcornServiceProvider;
use Spatie\LaravelData\LaravelDataServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            // Spine step 9 of the registry-kernel sweep: `RegistryIndex` is auto-resolvable, so a
            // harness that omits this provider gets a FRESH index on every make() — every describe()
            // lands on a throwaway and the suite stays green over an empty index (27 D3 / 37 finding 2).
            PopcornServiceProvider::class,
            CommerceServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('commerce.driver', 'fake');
    }

    /**
     * The package now ships publish-only .stub migrations (never auto-loaded at runtime —
     * see {@see CommerceServiceProvider::configurePackage()}), so the test harness builds its
     * own copy of the schema directly, mirroring exactly what each `database/migrations/*.stub`
     * file creates. Same pattern the beam family's own test harnesses use post-conversion
     * (`Splicewire\Beam\Accounts\Tests\TestCase::createTeamsSchema()` et al.).
     */
    protected function defineDatabaseMigrations(): void
    {
        Schema::create('commerce_redemptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('status')->index();
            $table->uuid('purchase_id');
            $table->string('payer_id');
            $table->string('beneficiary_party_id')->nullable();
            $table->string('deliver_to')->nullable();
            $table->string('redeemed_by')->nullable();
            $table->json('purchase_snapshot');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('commerce_credit_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('party_id')->index();
            $table->string('unit');
            $table->decimal('amount', 20, 6);
            $table->uuid('purchase_id')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->index(['party_id', 'unit']);
        });

        Schema::create('commerce_auto_reload_configs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('party_id')->index();
            $table->string('unit');
            $table->boolean('enabled')->default(false);
            $table->decimal('threshold_usd', 20, 6);
            $table->string('amount_mode')->default('fixed');
            $table->decimal('reload_amount_usd', 20, 6)->nullable();
            $table->decimal('target_usd', 20, 6)->nullable();
            $table->integer('cooldown_seconds')->nullable();
            $table->integer('max_reloads_per_period')->nullable();
            $table->decimal('max_spend_per_period_usd', 20, 6)->nullable();
            $table->decimal('max_per_reload_usd', 20, 6)->nullable();
            $table->integer('period_days')->default(30);
            $table->integer('consecutive_failures')->default(0);
            $table->string('disabled_reason')->nullable();
            $table->string('payment_method_source')->nullable();
            $table->timestamps();

            $table->unique(['party_id', 'unit']);
        });

        Schema::create('commerce_auto_reload_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('party_id')->index();
            $table->string('unit');
            $table->string('reason')->index();
            $table->string('outcome');
            $table->string('stripe_error_code')->nullable();
            $table->decimal('amount_usd', 20, 6)->nullable();
            $table->string('provider_ref')->nullable();
            $table->integer('consecutive_failures_after')->default(0);
            $table->boolean('caused_disable')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->index(['party_id', 'unit', 'created_at']);
        });

        Schema::create('commerce_acp_checkout_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('status')->index();
            $table->json('payload');
            $table->timestamps();
        });

        Schema::create('commerce_acp_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('checkout_session_id')->index();
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->json('item_refs');
            $table->string('payment_id');
            $table->string('provider_ref')->nullable();
            $table->string('driver');
            $table->string('receipt_id')->nullable();
            $table->json('provenance')->nullable();
            $table->timestamps();
        });

        Schema::create('commerce_exchange_rates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('base', 3);
            $table->char('quote', 3);
            // Mirrors the stub on SQLite: the rate as decimal text, as_of to the microsecond.
            $table->string('rate', 32);
            $table->timestamp('as_of', 6);
            $table->string('source');
            $table->timestamps();

            $table->unique(['base', 'quote', 'as_of', 'source']);
        });

        Schema::create('commerce_catalog_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('merchant_id')->index();
            $table->string('sku');
            $table->string('name');
            $table->string('brand')->nullable();
            $table->string('manufacturer_part_number')->nullable();
            $table->string('category_ref')->nullable()->index();
            $table->uuid('preferred_supplier_id')->nullable();
            $table->json('attributes')->nullable();
            // Starting price (sourcing 12): an indicative "from" figure, both columns or neither.
            $table->bigInteger('starting_price_minor_units')->nullable();
            $table->char('starting_price_currency', 3)->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'sku']);
        });

        Schema::create('commerce_catalog_item_variants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('catalog_item_id')->index();
            $table->string('sku');
            $table->string('name')->nullable();
            $table->json('options');
            // Starting price (sourcing 12): an indicative "from" figure, both columns or neither.
            $table->bigInteger('starting_price_minor_units')->nullable();
            $table->char('starting_price_currency', 3)->nullable();
            $table->timestamps();

            $table->unique(['catalog_item_id', 'sku']);
        });

        Schema::create('commerce_catalog_item_alternatives', function (Blueprint $table): void {
            $table->uuid('catalog_item_id');
            $table->uuid('alternative_id')->index();
            $table->timestamp('created_at')->nullable();

            $table->primary(['catalog_item_id', 'alternative_id']);
        });

        Schema::create('commerce_suppliers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('merchant_id')->index();
            $table->string('name');
            $table->string('url')->nullable();
            $table->timestamps();
        });

        Schema::create('commerce_supplier_listings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('catalog_item_id')->index();
            $table->uuid('catalog_item_variant_id')->nullable()->index();
            $table->uuid('supplier_id')->index();
            $table->string('supplier_part_number')->nullable();
            $table->string('url')->nullable();
            $table->bigInteger('cost_minor_units');
            $table->char('cost_currency', 3);
            $table->timestamp('checked_at');
            $table->timestamps();
        });

        Schema::create('commerce_supplier_defaults', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('merchant_id');
            $table->string('category_ref');
            $table->uuid('supplier_id')->index();
            $table->timestamps();

            $table->unique(['merchant_id', 'category_ref']);
        });

        Schema::create('commerce_fee_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('merchant_id');
            $table->string('name');
            $table->text('description');
            $table->bigInteger('amount_minor_units');
            $table->char('currency', 3);
            $table->string('tax_code')->nullable();
            $table->string('rolls_into_name')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'name']);
        });

        Schema::create('commerce_quotes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('merchant_id')->index();
            $table->string('customer_ref');
            $table->char('currency', 3);
            $table->string('status');
            $table->unsignedInteger('current_revision');
            $table->unsignedInteger('accepted_revision')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->json('attributes');
            $table->timestamps();
        });

        Schema::create('commerce_quote_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('quote_id');
            $table->unsignedInteger('number');
            $table->json('lines');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['quote_id', 'number']);
        });
    }
}
