<?php

namespace Rushing\Commerce\Exceptions;

use RuntimeException;

/**
 * A kept Quote asked to move in a way its lifecycle does not allow (ADR-0007): accepting a superseded, unsent or
 * expired revision, accepting twice, sending or editing a Quote that is past it, or converting one that is not
 * accepted. Also thrown when another writer moved the Quote first, so of two racing transitions only one wins.
 */
class InvalidQuoteTransition extends RuntimeException
{
    public static function status(string $action, string $status): self
    {
        return new self("A quote that is {$status} cannot be {$action}.");
    }

    public static function superseded(int $revision, int $current): self
    {
        return new self("Revision {$revision} was superseded by revision {$current}; only the current revision can be accepted.");
    }

    public static function unsent(int $revision): self
    {
        return new self("Revision {$revision} was never sent; only a sent revision can be accepted.");
    }

    public static function expired(int $revision): self
    {
        return new self("Revision {$revision} has expired and cannot be accepted.");
    }

    public static function expiry(): self
    {
        return new self('A quote cannot be sent with an expiry that has already passed.');
    }

    public static function mismatch(string $what): self
    {
        return new self("A revision must keep the quote's {$what}.");
    }

    public static function raced(string $action): self
    {
        return new self("The quote changed while it was being {$action}; read it again and retry.");
    }
}
