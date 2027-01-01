<?php

namespace Rushing\Commerce\Quoting\Enums;

/**
 * Where a kept Quote stands (ADR-0007, CONTEXT.md "Revision", "Sent", "Accepted"). A Quote starts as a draft; sending
 * freezes its current revision; a sent Quote is accepted, declined or expired, and an edit after sending makes a new
 * draft revision. Accepted, declined and expired are final.
 */
enum QuoteStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
}
