<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A kept Quote or revision that would be saved in a shape ADR-0007 does not allow: a blank Merchant or customer
 * reference, a currency that is not three upper-case letters, a new Quote that does not start as draft revision 1, a
 * lifecycle column written by save rather than by a transition, or a sent revision changed. Checked when the model is
 * saved, so a direct write to a column is caught as well.
 */
class InvalidQuoteRecord extends InvalidArgumentException
{
    public static function blank(string $column): self
    {
        return new self("A quote's {$column} cannot be blank.");
    }

    public static function currency(string $currency): self
    {
        return new self("A quote's currency must be three upper-case letters, not [{$currency}].");
    }

    public static function start(): self
    {
        return new self('A new quote starts as a draft at revision 1, with nothing accepted or converted.');
    }

    public static function lifecycle(string $column): self
    {
        return new self("A quote's {$column} changes only through its transitions (send, accept, decline, expire, revise, convert), not by save.");
    }

    public static function frozen(int $number): self
    {
        return new self("Revision {$number} was sent and is frozen.");
    }

    public static function revision(string $why): self
    {
        return new self("A quote revision {$why}.");
    }
}
