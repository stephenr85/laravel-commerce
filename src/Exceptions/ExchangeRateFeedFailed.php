<?php

namespace Rushing\Commerce\Exceptions;

use RuntimeException;
use Throwable;

/**
 * An exchange-rate feed that could not answer (ADR-0005), as distinct from one that has no rate for
 * the pair, which is null. The `swap` driver throws it when florianv/swap is not installed, when every
 * provider it asked failed for a reason other than not supporting the pair or date, and when a
 * provider gives a rate that is not a finite positive number.
 */
class ExchangeRateFeedFailed extends RuntimeException
{
    public static function swapNotInstalled(): self
    {
        return new self(
            'The `swap` exchange-rate driver needs the florianv/swap package, which is not installed. '
            .'Run `composer require florianv/swap` (with a PSR-18 HTTP client, such as php-http/guzzle7-adapter), '
            .'or select another driver in commerce.exchange.driver.'
        );
    }

    public static function providers(): self
    {
        return new self('The `swap` exchange-rate driver names no provider: set commerce.exchange.swap.providers, such as [\'european_central_bank\' => []].');
    }

    public static function fetch(string $from, string $to, Throwable $previous): self
    {
        return new self("The swap feed failed to fetch {$from} to {$to}: {$previous->getMessage()}", 0, $previous);
    }

    public static function value(string $from, string $to, float $value, string $provider): self
    {
        return new self("Swap provider {$provider} gave {$from} to {$to} as {$value}, which is not a finite positive rate.");
    }
}
