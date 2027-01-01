<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A Quote or a Quote line that cannot be built as given: a line in another currency than its quote, two lines with
 * one key, a line whose amount is not its quantity x unit amount, or a source that does not say what it names.
 */
class InvalidQuote extends InvalidArgumentException
{
    public static function currency(string $key, string $lineCurrency, string $quoteCurrency): self
    {
        return new self("Quote line [{$key}] is in {$lineCurrency}, on a quote in {$quoteCurrency}.");
    }

    public static function duplicateKey(string $key): self
    {
        return new self("Two lines of one quote have the key [{$key}]; a key is unique in its quote.");
    }

    public static function snapshot(string $key, string $why): self
    {
        return new self("Quote line [{$key}] carries a snapshot, but {$why}; a snapshot records the supplier listing its source names.");
    }

    public static function unsnapshotted(string $key): self
    {
        return new self("Quote line [{$key}] is figured from a supplier listing but keeps no snapshot of it; a sourced line is sent with its snapshot.");
    }

    public static function flag(string $key, string $type): self
    {
        return new self("Quote line [{$key}] gives showSourceUrl as {$type}; it takes only true or false.");
    }

    public static function blankKey(): self
    {
        return new self('A quote line needs a key.');
    }

    public static function lineCurrencies(string $key, string $unit, string $amount): self
    {
        return new self("Quote line [{$key}] has its unit amount in {$unit} and its amount in {$amount}.");
    }

    public static function amount(string $key, int $given, int $extended): self
    {
        return new self("Quote line [{$key}] says {$given}, and its quantity x unit amount is {$extended}.");
    }

    public static function currencyCode(string $currency): self
    {
        return new self("A quote's currency is a three-letter code; got [{$currency}].");
    }

    public static function source(string $kind, bool $hasId): self
    {
        return new self($hasId
            ? "A quote line source of kind [{$kind}] names nothing, so it takes no id."
            : "A quote line source of kind [{$kind}] needs the id of what it names.");
    }
}
