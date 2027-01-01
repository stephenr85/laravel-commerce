<?php

namespace Rushing\Commerce\Tests\Doctor\Fixtures\Unregistered\Src;

/**
 * Registers one of its two stubs: `shared/create_baz_table` sits in `../database/migrations` under no
 * tag, so no publish ever brings it (the shape sourcing 13 guards against, where a second tag's list
 * could lose a stub). Never booted; the audit reads only this file's text.
 */
final class UnregisteredProvider
{
    public function configurePackage(object $package): void
    {
        $package->hasMigrations(['shared/create_qux_table']);
    }
}
