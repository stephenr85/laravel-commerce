<?php

namespace Rushing\Commerce\Quoting\Data;

use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A Quote as a value (ADR-0006, CONTEXT.md, Quoting): a Merchant, a currency, its lines in order, and `attributes`,
 * the host's own (the package reads nothing in it). Building one throws {@see InvalidQuote} for a line in another
 * currency or two lines with one key, so a Quote that exists can always be invoiced: its customer view,
 * {@see toInvoiceLines()}, passes the Invoice's check, and {@see total()} is what that Invoice totals.
 *
 * Nothing here is stored, drafted or issued: keeping a Quote and sending it are a later step (ADR-0007), and an
 * invoice draft stays the host's.
 */
class Quote extends Data implements SchemaIdentity
{
    /**
     * @param  array<int, QuoteLine>  $lines
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $merchantId,
        public string $currency,
        #[DataCollectionOf(QuoteLine::class)]
        public array $lines = [],
        public array $attributes = [],
    ) {
        $this->currency = strtoupper($currency);

        if (preg_match('/^[A-Z]{3}$/', $this->currency) !== 1) {
            throw InvalidQuote::currencyCode($currency);
        }

        $this->lines = array_values($lines);
        $keys = [];

        foreach ($this->lines as $line) {
            if ($line->unitAmount->currency !== $this->currency) {
                throw InvalidQuote::currency($line->key, $line->unitAmount->currency, $this->currency);
            }

            if (isset($keys[$line->key])) {
                throw InvalidQuote::duplicateKey($line->key);
            }

            $keys[$line->key] = true;
        }
    }

    /** The sum of the lines' amounts, in the quote's currency; zero for a quote with no lines. */
    public function total(): Money
    {
        return array_reduce(
            $this->lines,
            fn (Money $sum, QuoteLine $line): Money => $sum->plus($line->amount),
            Money::zero($this->currency),
        );
    }

    /**
     * The customer view as InvoiceLines, in line order: one for each line, with its amount as it stands. An Invoice of
     * them ({@see \Rushing\Commerce\Data\Invoice::forLines()}, in the quote's currency) totals {@see total()}.
     *
     * @return list<InvoiceLine>
     */
    public function toInvoiceLines(): array
    {
        return array_map(fn (QuoteLine $line): InvoiceLine => $line->toInvoiceLine(), $this->lines);
    }

    public static function schemaName(): string
    {
        return 'commerce/quote';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
