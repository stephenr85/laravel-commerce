<?php

namespace Rushing\Commerce\Quoting\Data;

use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidQuote;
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
 * kept upper-cased.
 */
class QuoteLine extends Data implements SchemaIdentity
{
    public function __construct(
        public string $key,
        public string $description,
        public float $quantity,
        public Money $unitAmount,
        public Money $amount,
        public ?string $taxCode = null,
        public QuoteLineSource $source = new QuoteLineSource,
    ) {
        if (trim($key) === '') {
            throw InvalidQuote::blankKey();
        }

        if (strtoupper($unitAmount->currency) !== strtoupper($amount->currency)) {
            throw InvalidQuote::lineCurrencies($key, $unitAmount->currency, $amount->currency);
        }

        // The codes upper-cased, as Money::of writes them, so the line adds to its quote's total and its Invoice's.
        $this->unitAmount = new Money($unitAmount->minorUnits, strtoupper($unitAmount->currency));
        $this->amount = new Money($amount->minorUnits, strtoupper($amount->currency));

        $extended = InvoiceLine::extend($unitAmount, $quantity)->minorUnits;

        if ($amount->minorUnits !== $extended) {
            throw InvalidQuote::amount($key, $amount->minorUnits, $extended);
        }
    }

    public static function for(
        string $key,
        string $description,
        Money $unitAmount,
        float $quantity = 1,
        ?string $taxCode = null,
        ?QuoteLineSource $source = null,
    ): self {
        return new self(
            key: $key,
            description: $description,
            quantity: $quantity,
            unitAmount: $unitAmount,
            amount: InvoiceLine::extend($unitAmount, $quantity),
            taxCode: $taxCode,
            source: $source ?? QuoteLineSource::none(),
        );
    }

    /** The InvoiceLine this line becomes: the same description, quantity, unit amount, amount and tax code. */
    public function toInvoiceLine(): InvoiceLine
    {
        return new InvoiceLine(
            description: $this->description,
            quantity: $this->quantity,
            unitPrice: $this->unitAmount,
            amount: $this->amount,
            taxCode: $this->taxCode,
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/quote-line';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
