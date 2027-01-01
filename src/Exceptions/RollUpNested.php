<?php

namespace Rushing\Commerce\Exceptions;

/**
 * A roll-up more than one level deep: a Quote line rolls into a line that itself rolls in (itself included). A line
 * that rolls in takes no roll-ups, so there are no cycles and nothing counts twice.
 */
class RollUpNested extends InvalidRollUp
{
    public static function for(string $key, string $target): self
    {
        return $key === $target
            ? new self("Quote line [{$key}] rolls into itself.")
            : new self("Quote line [{$key}] rolls into [{$target}], which rolls in itself; a roll-up is one level deep.");
    }
}
