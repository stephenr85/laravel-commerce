<?php

namespace Rushing\Commerce\Exceptions;

/** A Quote line rolls into a line with another tax code (no tax code is a tax code of its own: the provider's default). */
class RollUpTaxCodeMismatch extends InvalidRollUp
{
    public static function for(string $key, ?string $taxCode, string $target, ?string $targetTaxCode): self
    {
        return new self(sprintf(
            'Quote line [%s] has tax code %s and rolls into [%s], with tax code %s.',
            $key, $taxCode ?? '(none)', $target, $targetTaxCode ?? '(none)',
        ));
    }
}
