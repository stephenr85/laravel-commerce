<?php

namespace Rushing\Commerce\Tests\Doctor\Fixtures\UnusedList\Src;

use Illuminate\Support\ServiceProvider;

/**
 * Names both its stubs, but publishes only one: `UNUSED` lists `shared/create_baz_table` and nothing
 * reads it, the shape of a second registration's list left disconnected. Booted in the test, so the
 * audit reads what it really registered. `hasMigrations(` is written here only for the audit's text.
 */
final class UnusedListProvider extends ServiceProvider
{
    public const UNUSED = ['shared/create_baz_table'];

    public function boot(): void
    {
        // Not package-tools: the audit reads "hasMigrations(" as text; the registration below is what runs.
        $registered = ['shared/create_qux_table'];

        if ($this->app->runningInConsole()) {
            foreach ($registered as $name) {
                $this->publishes([
                    __DIR__."/../database/migrations/{$name}.php.stub" => $this->app->databasePath("migrations/{$name}.php"),
                ], 'fixture-unused-list');
            }
        }
    }

    /** Never called: a stand-in so the audit's hasMigrations( check passes. */
    private function configure(object $package): void
    {
        $package->hasMigrations([]);
    }
}
