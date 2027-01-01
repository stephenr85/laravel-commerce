<?php

namespace Rushing\Commerce\Tests\Doctor\Fixtures\Commented\Src;

/**
 * Its second stub's registration is commented out, so the name appears only in a comment. Never
 * booted: the audit falls back to its missing-literal check, which strips comments first.
 */
final class CommentedProvider
{
    public function configurePackage(object $package): void
    {
        $package->hasMigrations(['shared/create_qux_table']);
        // $this->publishes(['shared/create_baz_table' => 'x'], 'fixture-commented');
        /* $package->hasMigrations(["shared/create_baz_table"]); */
    }
}
