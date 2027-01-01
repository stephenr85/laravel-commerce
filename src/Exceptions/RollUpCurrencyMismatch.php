<?php

namespace Rushing\Commerce\Exceptions;

/** A Quote line rolls into a line in another currency. */
class RollUpCurrencyMismatch extends InvalidRollUp
{
    public static function for(string $key, string $currency, string $target, string $targetCurrency): self
    {
        return new self("Quote line [{$key}] is in {$currency} and rolls into [{$target}], in {$targetCurrency}.");
    }
}
