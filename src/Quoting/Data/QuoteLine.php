<?php

namespace Rushing\Commerce\Quoting\Data;

use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Quoting\Enums\QuoteLineSourceKind;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * One line of a Quote (CONTEXT.md, Quoting): a key unique in its quote, a description, a quantity (fractional for
 * hours, read to four decimal places as an InvoiceLine reads it), a unit amount, and the amount, which is always
 * {@see InvoiceLine::extend()} of the two, so a line rounds exactly as the InvoiceLine it becomes. An optional tax code
 * travels to that InvoiceLine; the source says what the line was figured from, for the Merchant's eyes.
 *
 * Build one with {@see for()}. The constructor takes an amount only so a line can be read back from its array, and
 * refuses one that is not the extended figure or is in another currency than the unit amount. Currency codes are
 * kept upper-cased. Its properties are readonly and {@see toInvoiceLine()} hands out Money of its own; Money's own
 * fields are writable, though, which is why a Quote rebuilds every line it is given ({@see rebuilt()}).
 */
class QuoteLine extends Data implements SchemaIdentity
{
    public readonly Money $unitAmount;

    public readonly Money $amount;

    /**
     * The key of another line of the same quote this line rolls into in the customer view; null to show it. Added in
     * version 2 with a property default, so the schema does not require it and a version 1 payload reads in with null.
     * Not readonly, because a readonly property takes no default; a Quote rebuilds and re-checks it when it is built
     * ({@see Quote::__construct()}), as it does the Money.
     */
    public ?string $rollsInto = null;

    /**
     * What figured the line, for the Merchant only (version 3): allowed only on a supplier-listing source, naming that
     * listing. Never in the customer view ({@see Quote::customerLines()}). Defaulted and not readonly, as `rollsInto`.
     */
    public ?QuoteLineSnapshot $snapshot = null;

    /** Whether the Customer sees the snapshot's supplier link (version 3): true or false only, never coerced. Nothing else of the snapshot ever reaches them. */
    public bool $showSourceUrl = false;

    /**
     * Output only (version 3): the supplier link as the Customer sees it, set by {@see Quote::customerLines()} when
     * `showSourceUrl` is true and the snapshot has a URL. A Quote clears it on every line it is given
     * ({@see forShop()}), so a shop-side line never carries a link the flag did not allow.
     */
    public ?string $sourceUrl = null;

    public function __construct(
        public readonly string $key,
        public readonly string $description,
        public readonly float $quantity,
        Money $unitAmount,
        Money $amount,
        public readonly ?string $taxCode = null,
        public readonly QuoteLineSource $source = new QuoteLineSource,
        // See the property; an empty key is no key. The quote checks the target.
        ?string $rollsInto = null,
        ?QuoteLineSnapshot $snapshot = null,
        // Read strictly: a payload's "false", "0" or 1 is refused, not coerced, since a coerced "false" would show the link.
        mixed $showSourceUrl = false,
        ?string $sourceUrl = null,
    ) {
        if (trim($key) === '') {
            throw InvalidQuote::blankKey();
        }

        if ($snapshot !== null) {
            if ($source->kind !== QuoteLineSourceKind::SupplierListing) {
                throw InvalidQuote::snapshot($key, "its source is {$source->kind->value}");
            }

            if ($snapshot->listingId !== $source->id) {
                throw InvalidQuote::snapshot($key, "it records listing {$snapshot->listingId} and the source names {$source->id}");
            }
        }

        $this->snapshot = $snapshot?->copy();
        if (! is_bool($showSourceUrl)) {
            throw InvalidQuote::flag($key, get_debug_type($showSourceUrl));
        }

        $this->showSourceUrl = $showSourceUrl;
        $this->sourceUrl = $sourceUrl === '' ? null : $sourceUrl;

        $this->rollsInto = $rollsInto === '' ? null : $rollsInto;

        if (strtoupper($unitAmount->currency) !== strtoupper($amount->currency)) {
            throw InvalidQuote::lineCurrencies($key, $unitAmount->currency, $amount->currency);
        }

        // The codes upper-cased, as Money::of writes them, so the line adds to its quote's total and its Invoice's.
        $this->unitAmount = new Money($unitAmount->minorUnits, strtoupper($unitAmount->currency));
        $this->amount = new Money($amount->minorUnits, strtoupper($amount->currency));

        $extended = InvoiceLine::extend($this->unitAmount, $quantity)->minorUnits;

        if ($this->amount->minorUnits !== $extended) {
            throw InvalidQuote::amount($key, $this->amount->minorUnits, $extended);
        }
    }

    public static function for(
        string $key,
        string $description,
        Money $unitAmount,
        float $quantity = 1,
        ?string $taxCode = null,
        ?QuoteLineSource $source = null,
        ?string $rollsInto = null,
        ?QuoteLineSnapshot $snapshot = null,
        bool $showSourceUrl = false,
    ): self {
        return new self(
            key: $key,
            description: $description,
            quantity: $quantity,
            unitAmount: $unitAmount,
            amount: InvoiceLine::extend($unitAmount, $quantity),
            taxCode: $taxCode,
            source: $source ?? QuoteLineSource::none(),
            rollsInto: $rollsInto,
            snapshot: $snapshot,
            showSourceUrl: $showSourceUrl,
        );
    }

    /**
     * This line rebuilt from fresh copies of its values, through the constructor, so it is checked again: how a Quote
     * takes a line, since the Money it holds can have been written to since the line was built.
     */
    public function rebuilt(): self
    {
        return new self(
            key: $this->key,
            description: $this->description,
            quantity: $this->quantity,
            unitAmount: new Money($this->unitAmount->minorUnits, $this->unitAmount->currency),
            amount: new Money($this->amount->minorUnits, $this->amount->currency),
            taxCode: $this->taxCode,
            source: new QuoteLineSource($this->source->kind, $this->source->id),
            rollsInto: $this->rollsInto,
            snapshot: $this->snapshot,
            showSourceUrl: $this->showSourceUrl,
            sourceUrl: $this->sourceUrl,
        );
    }

    /** This line rebuilt as {@see rebuilt()} does, with no `sourceUrl`: how a Quote takes a line, since that is output only. */
    public function forShop(): self
    {
        $line = $this->rebuilt();
        $line->sourceUrl = null;

        return $line;
    }

    /**
     * The InvoiceLine this line becomes: the same description, quantity, unit amount, amount and tax code, in Money
     * of its own, so changing the InvoiceLine changes nothing here.
     */
    public function toInvoiceLine(): InvoiceLine
    {
        return new InvoiceLine(
            description: $this->description,
            quantity: $this->quantity,
            unitPrice: new Money($this->unitAmount->minorUnits, $this->unitAmount->currency),
            amount: new Money($this->amount->minorUnits, $this->amount->currency),
            taxCode: $this->taxCode,
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/quote-line';
    }

    /**
     * Version 3 (sourcing 11): gained `snapshot`, `showSourceUrl` and `sourceUrl`, additive and defaulted, so the v2 -> v3
     * step is the identity on a stored payload: a v2 line reads in with no snapshot and no link shown.
     *
     * Version 2 (sourcing 10): gained `rollsInto`, additive, nullable and defaulted, so the v1 -> v2 step is the identity
     * on a stored payload: a v1 line reads in showing on its own. v1 stays frozen as written.
     */
    public static function schemaVersion(): int
    {
        return 3;
    }
}
