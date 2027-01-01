<?php

namespace Rushing\Commerce\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Rushing\Commerce\Quoting\Models\Quote;

/** A kept Quote was sent: its current revision is frozen (ADR-0007). Delivery, reminders and the acceptance page stay the host's. */
class QuoteSent
{
    use Dispatchable;

    public function __construct(public Quote $quote, public int $revision) {}
}
