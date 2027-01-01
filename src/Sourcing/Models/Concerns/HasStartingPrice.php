<?php

namespace Rushing\Commerce\Sourcing\Models\Concerns;

use Illuminate\Support\Str;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidStartingPrice;

/**
 * A model's own Starting price (CONTEXT.md, Sourcing): `starting_price_minor_units` and
 * `starting_price_currency`, an indicative "from" figure that is never settled and never sold at.
 * It is not an Offer (ADR-0005).
 *
 * Every save checks the pair however it was written (mass assignment, the columns one by one, or
 * setStartingPrice()): both or neither, the amount whole non-negative minor units, the currency three
 * letters, stored upper-case. When either column changes, both are written, so two writers cannot
 * leave one's amount beside the other's currency. A query-builder `update()` skips model events and
 * is not checked; a row read back with one column and not the other has no starting price.
 */
trait HasStartingPrice
{
    protected static function bootHasStartingPrice(): void
    {
        static::saving(function (self $model): void {
            $model->assertStartingPrice();
        });
    }

    /**
     * This model's own Starting price, a fresh Money on every call: changing the one returned
     * changes nothing stored.
     */
    public function ownStartingPrice(): ?Money
    {
        $minor = $this->attributes['starting_price_minor_units'] ?? null;
        $currency = $this->attributes['starting_price_currency'] ?? null;

        if ($minor === null || $currency === null) {
            return null;
        }

        return Money::of((int) $minor, (string) $currency);
    }

    /** Set or clear the Starting price, both columns at once. */
    public function setStartingPrice(?Money $price): static
    {
        $this->setAttribute('starting_price_minor_units', $price?->minorUnits);
        $this->setAttribute('starting_price_currency', $price === null ? null : strtoupper($price->currency));

        return $this;
    }

    /**
     * When either starting-price column changed, write both: the amount and its currency are one
     * Money, so an update never sends one without the other.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate()
    {
        $dirty = parent::getDirtyForUpdate();

        if (array_key_exists('starting_price_minor_units', $dirty) || array_key_exists('starting_price_currency', $dirty)) {
            $dirty['starting_price_minor_units'] = $this->attributes['starting_price_minor_units'] ?? null;
            $dirty['starting_price_currency'] = $this->attributes['starting_price_currency'] ?? null;
        }

        return $dirty;
    }

    private function assertStartingPrice(): void
    {
        $subject = Str::lower(Str::headline(class_basename($this)));
        $minor = $this->attributes['starting_price_minor_units'] ?? null;
        $currency = $this->attributes['starting_price_currency'] ?? null;

        if ($minor === null && $currency === null) {
            return;
        }

        if ($currency === null) {
            throw InvalidStartingPrice::half($subject, 'the amount', 'a currency');
        }

        if ($minor === null) {
            throw InvalidStartingPrice::half($subject, 'the currency', 'an amount');
        }

        if (is_string($minor) && preg_match('/^[0-9]+$/', $minor) === 1 && (string) (int) $minor === $minor) {
            $minor = (int) $minor;
        }

        if (! is_int($minor) || $minor < 0) {
            throw InvalidStartingPrice::amount($subject, $minor);
        }

        if (! is_string($currency) || preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
            throw InvalidStartingPrice::currency($subject, $currency);
        }

        $this->attributes['starting_price_minor_units'] = $minor;
        $this->attributes['starting_price_currency'] = strtoupper($currency);
    }
}
