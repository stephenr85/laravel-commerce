# A kept Quote has revisions; sending freezes one and acceptance names one

**Status:** Accepted

ADR-0006 made a Quote a value and left keeping it to a later step. This is that step. A host that
keeps quotes in the package uses the model `Quoting\Models\Quote` (table `quotes`) with numbered
**revisions** (`Quoting\Models\QuoteRevision`, table `quote_revisions`). Each revision holds its lines
in QuoteLine form. The Data Quote (ADR-0006) stays the value every revision is read back through.
Hosts with a proposal workflow of their own (modelcity-clients keeps its own) need not use it.

- **Revisions.** `Quote::draft()` keeps a Data Quote as a draft at revision 1. `revise()` edits the
  draft revision in place. Once the quote is sent, `revise()` writes revision n+1 as a draft and
  makes it current, so the sent revision is superseded. A revision keeps the quote's Merchant and
  currency. An accepted, declined or expired quote is final and cannot be revised.
- **Sending freezes, after a full check.** In one transaction, `send()` freezes the current
  revision first (stamping `sent_at`, and `expires_at` when given), so nothing can change it. It then
  reads the revision back through the Data Quote. A draft saved directly that the Data Quote refuses
  (two lines with one key, a line in another currency, a bad roll-up) throws. So does a
  supplier-listing line with no snapshot. Either way the freeze is rolled back and nothing is sent.
  Only then does the quote move to `sent` and `QuoteSent` fire.
- **The freeze is held in the database.** A sent revision's lines never change. Every update and
  delete of a revision is `where sent_at is null`, with its row count checked, so a revision loaded
  before it was sent, or saved quietly, cannot write over it. A later change to a SupplierListing
  leaves the revision alone, because the revision holds a copy of what the line was figured from, not
  a reference to it.
- **Expiry is one instant.** `expires_at` is normalised to the application's timezone and to the
  second before it is checked or stored. Eloquent writes a date without its offset and reads it back
  in that zone, so an expiry given as 17:00+05:00 is kept as 12:00 UTC, not as 17:00.
- **Acceptance names one revision.** `accept(n)` takes only the current revision, only once it is
  sent and not past `expires_at`, and only while the quote is `sent`. So a superseded, unsent,
  expired, declined or already-accepted revision throws. `decline()` and `expire()` close a sent
  quote.
- **Conversion happens once.** `toInvoiceLines()` gives the accepted revision's customer view as
  InvoiceLines, which pass `Invoice::forLines` as ADR-0006 promises. The first call stamps
  `converted_at` in a guarded write (accepted, at that revision, not yet converted) and checks the
  row count. When nothing is stamped, it reads the quote again. If the same accepted revision is
  already stamped, the call is a repeat and gets the same lines; otherwise it throws. The Invoice
  stays the host's to draft and issue.
- **Transitions hold under concurrency.** Every transition is one conditional update
  (`where status = … and current_revision = …`, plus `accepted_revision is null` for an accept, or
  `converted_at is null` for the stamp), and its affected row count is checked. So of two racing
  transitions only one wins. Two accepts, or an accept and an edit, cannot both succeed. The loser
  throws `InvalidQuoteTransition` and can read the quote again. An accept's write also carries the
  expiry (`expires_at is null or > now`, with now read at the write), so a deadline crossed between
  the check and the write refuses it. An edit of a sent quote claims its transition before it writes
  revision n+1, so of two edits the loser throws `InvalidQuoteTransition`. Revision numbers are also
  unique per quote.
- **The save boundary.** The lifecycle columns (`status`, `current_revision`, `accepted_revision`,
  `converted_at`) and the Merchant and currency change only through those transitions. Saving the
  model with any of them changed throws `InvalidQuoteRecord`. So does creating a quote that does not
  start as draft revision 1, or one with a blank Merchant or customer reference, or a currency that
  is not three upper-case letters. Only the customer reference and the host's `attributes` may be
  saved freely.
- **Lines are checked again on read.** A revision's lines are rebuilt through the Data Quote, so
  every one of its checks runs on what was stored: amounts, currencies, keys, roll-ups and
  snapshots. A line stored out of step is refused when it is read, not trusted.

## The snapshot is the shop's; the customer sees at most a link

A line figured from a SupplierListing keeps a **snapshot** (`QuoteLineSnapshot`, from the
selector's `SupplierSelection`), as the PRD asks of every sourced line. `send()` refuses a
supplier-listing line without one. Older Data payloads, written before snapshots existed, still read
in with none. It holds the listing's id, its cost and currency, its URL and
`checkedAt` as they stood, the SelectionReason, and the ExchangeRate its cost was normalised at. It
lives on the line (QuoteLine v3), so it is kept in the revision with the line and frozen with it. A
snapshot is allowed only on a supplier-listing source, and only naming that listing.

ADR-0006 says a line's source never reaches the customer view, and since sourcing 10 the
customer's QuoteLines (`customerLines()`) carry no source either: a source names the Merchant's
suppliers and catalog. This keeps that rule, with one narrow exception the Merchant
opts into line by line:

- **Only the URL passes, and only when asked.** `customerLines()` clears the source to none and
  drops the snapshot on every line. The one fact that may reach the Customer is the snapshot's
  supplier link, as `sourceUrl`, and only on a line whose `showSourceUrl` is true. The source kind
  and id, the cost, the rate, the reason and `checkedAt` never pass, whatever the flag.
  `toInvoiceLines()` carries no link at all. A roll-up target shows its own link, never a link of a
  line rolled into it.
- **`sourceUrl` is output only.** Building a Quote clears any `sourceUrl` a line was given, so a
  shop-side line never carries a link the flag did not allow. The customer view then fills it from
  the snapshot.
- **The Data Quote's own array and JSON are the shop's view.** `Quote::toArray()` and `toJson()`
  include every line's source and snapshot. Never hand them to a Customer.
- **The flag is read strictly.** `showSourceUrl` takes only true or false. A payload's `"false"`,
  `"1"` or `0` is refused, not coerced, since PHP would read the string `"false"` as true and show
  the link. What a Customer may see is
  `customerLines()`, serialized or not, and `toInvoiceLines()`.

Showing the link is the Merchant's choice because some shops send customers to the part they quote,
and others guard their suppliers. The default hides it.

## What stays the host's

Delivering the quote, reminders, the acceptance page and who may accept all stay with the host.
`QuoteSent`, `QuoteAccepted` and `QuoteDeclined` (each with the quote and the revision number) tell
the host when to act. Expiry is not run on a clock: `expire()` is the host's call, and `accept()`
refuses a revision past `expires_at` either way. No existing event, enum or Data class changes.
QuoteLine and the Data Quote move to version 3 by additive, defaulted fields. A v2 payload reads in
with no snapshot and no link shown.
