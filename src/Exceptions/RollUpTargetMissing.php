<?php

namespace Rushing\Commerce\Exceptions;

/** A Quote line rolls into a key no line of its quote has. */
class RollUpTargetMissing extends InvalidRollUp
{
    public static function for(string $key, string $target): self
    {
        return new self("Quote line [{$key}] rolls into [{$target}], and no line of the quote has that key.");
    }

    public static function named(string $template, string $description): self
    {
        return new self("Fee template [{$template}] rolls into the line [{$description}], and the quote has no line so described.");
    }
}
