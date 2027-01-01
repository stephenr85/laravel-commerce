<?php

namespace Rushing\Commerce\Quoting\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidFeeTemplate;
use Rushing\Commerce\Exceptions\RollUpTargetAmbiguous;
use Rushing\Commerce\Exceptions\RollUpTargetMissing;
use Rushing\Commerce\Quoting\Data\QuoteLine;

/**
 * A Merchant's Fee template (ADR-0006, CONTEXT.md "Fee template"): a fixed amount, with its description and tax code,
 * that becomes a Quote line. `rolls_into_name` is the description of the line it rolls into by default, or null to
 * show it as a line of its own. Fixed amounts only: a percentage waits for a shop that asks (PRD, "Quotes").
 *
 * @property string $id
 * @property string $merchant_id
 * @property string $name
 * @property string $description
 * @property int $amount_minor_units
 * @property string $currency
 * @property string|null $tax_code
 * @property string|null $rolls_into_name
 * @property Money $amount
 */
class FeeTemplate extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'amount_minor_units' => 'integer',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.fee_templates', 'commerce_fee_templates');
    }

    protected static function booted(): void
    {
        static::saving(function (FeeTemplate $template): void {
            $template->assertAmount();
            $template->assertNotBlank();
        });
    }

    /**
     * When either amount column changed, write both: the amount and its currency are one Money, so an update never
     * sends one without the other.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate()
    {
        $dirty = parent::getDirtyForUpdate();

        if (array_key_exists('amount_minor_units', $dirty) || array_key_exists('currency', $dirty)) {
            $dirty['amount_minor_units'] = $this->attributes['amount_minor_units'];
            $dirty['currency'] = $this->attributes['currency'];
        }

        return $dirty;
    }

    /**
     * This template as a Quote line keyed `$key`, at quantity 1. With no `rolls_into_name` it shows as a line of its
     * own. With one, it rolls into the one line of `$lines` (the quote's other lines) that is so described and does not
     * itself roll in; when none is it throws {@see RollUpTargetMissing}, and when more than one is,
     * {@see RollUpTargetAmbiguous}: line order never picks a target. The quote checks the rest when it is built.
     *
     * @param  iterable<QuoteLine>  $lines
     */
    public function toQuoteLine(string $key, iterable $lines = []): QuoteLine
    {
        $target = null;

        if ($this->rolls_into_name !== null) {
            $keys = [];

            foreach ($lines as $line) {
                if ($line->rollsInto === null && $line->description === $this->rolls_into_name) {
                    $keys[] = $line->key;
                }
            }

            $target = match (count($keys)) {
                0 => throw RollUpTargetMissing::named($this->name, $this->rolls_into_name),
                1 => $keys[0],
                default => throw RollUpTargetAmbiguous::named($this->name, $this->rolls_into_name, $keys),
            };
        }

        return QuoteLine::for(
            key: $key,
            description: $this->description,
            unitAmount: $this->amount,
            quantity: 1,
            taxCode: $this->tax_code,
            rollsInto: $target,
        );
    }

    /**
     * The amount as Money. Only Money is taken, so no float or decimal ever reaches the columns; the currency is
     * stored upper case, as `Money::of` holds it. Not object-cached: every read builds the Money from the columns.
     *
     * @return Attribute<Money, Money>
     */
    protected function amount(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): Money => Money::of(
                (int) $attributes['amount_minor_units'],
                (string) $attributes['currency'],
            ),
            set: function (mixed $value): array {
                if (! $value instanceof Money) {
                    throw new InvalidArgumentException(sprintf(
                        'A fee template\'s amount is Money (minor units and a currency); got %s.',
                        get_debug_type($value),
                    ));
                }

                return [
                    'amount_minor_units' => $value->minorUnits,
                    'currency' => strtoupper($value->currency),
                ];
            },
        )->withoutObjectCaching();
    }

    private function assertAmount(): void
    {
        $minor = $this->attributes['amount_minor_units'] ?? null;

        if (is_string($minor) && preg_match('/^-?[0-9]+$/', $minor) === 1 && (string) (int) $minor === $minor) {
            $minor = (int) $minor;
        }

        if (! is_int($minor)) {
            throw InvalidFeeTemplate::amount(sprintf(
                'is whole minor units (an integer); got %s',
                is_scalar($minor) ? get_debug_type($minor).' '.var_export($minor, true) : get_debug_type($minor),
            ));
        }

        $currency = $this->attributes['currency'] ?? null;

        if (! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            throw InvalidFeeTemplate::amount(sprintf(
                'currency is three upper-case letters; got %s',
                is_scalar($currency) ? var_export($currency, true) : get_debug_type($currency),
            ));
        }

        $this->attributes['amount_minor_units'] = $minor;
    }

    private function assertNotBlank(): void
    {
        foreach (['merchant_id', 'name', 'description'] as $column) {
            $value = $this->attributes[$column] ?? null;

            if (! is_string($value) || trim($value) === '') {
                throw InvalidFeeTemplate::blank($column);
            }
        }

        foreach (['tax_code', 'rolls_into_name'] as $column) {
            if (($this->attributes[$column] ?? null) === '') {
                $this->attributes[$column] = null;
            }
        }
    }
}
