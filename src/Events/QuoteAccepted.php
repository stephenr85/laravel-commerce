<?php

namespace Rushing\Commerce\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Rushing\Commerce\Quoting\Models\Quote;

/** A kept Quote was accepted: the Customer took the revision it names (ADR-0007). Delivery, reminders and the acceptance page stay the host's. */
class QuoteAccepted
{
    use Dispatchable;

    public function __construct(public Quote $quote, public int $revision) {}
}
