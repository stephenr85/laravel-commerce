<?php

namespace Rushing\Commerce\Exceptions;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * No exchange rate for a pair, in either direction, as of the time asked. A figure on the wrong basis
 * is worse than none (ADR-0005), so a conversion never guesses: it throws, naming both currencies.
 */
class ExchangeRateUnavailable extends RuntimeException
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly ?CarbonImmutable $at = null,
    ) {
        $when = $at === null ? 'now' : 'as of '.$at->toIso8601String();

        parent::__construct("No exchange rate from {$from} to {$to}, or from {$to} to {$from}, {$when}.");
    }

    public static function between(string $from, string $to, ?CarbonImmutable $at = null): self
    {
        return new self($from, $to, $at);
    }
}
