<?php

namespace Rushing\Commerce\Exceptions;

/**
 * A Fee template rolls into the line its roll-into name describes, and more than one line of the quote that does not
 * itself roll in is so described. Line order never picks one: the host names the target key itself.
 */
class RollUpTargetAmbiguous extends InvalidRollUp
{
    /** @param  list<string>  $keys */
    public static function named(string $template, string $description, array $keys): self
    {
        return new self(sprintf(
            'Fee template [%s] rolls into the line [%s], and %d lines are so described (%s); name the target key instead.',
            $template, $description, count($keys), implode(', ', $keys),
        ));
    }
}
