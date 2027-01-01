<?php

namespace Rushing\Commerce\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Rushing\Commerce\Quoting\Models\Quote;

/** A kept Quote was declined: the Customer turned it down (ADR-0007). Delivery, reminders and the acceptance page stay the host's. */
class QuoteDeclined
{
    use Dispatchable;

    public function __construct(public Quote $quote, public int $revision) {}
}
