<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Rushing\Commerce\Exceptions\InvalidCatalogItemAlternative;

/**
 * Two CatalogItems of one Merchant linked as alternatives (ADR-0005), such as the same part from two
 * brands. The link has no direction: it is one row, `catalog_item_id` the lower id (by string order)
 * and `alternative_id` the higher. Its primary key is the pair. The save boundary refuses a self
 * link, items of different Merchants or an item that does not exist, a pair in the wrong order, and
 * any update of a stored pair. Use `CatalogItem::linkAlternative()`, which orders the pair for you.
 *
 * @property string $catalog_item_id
 * @property string $alternative_id
 */
class CatalogItemAlternative extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'catalog_item_id';

    protected $keyType = 'string';

    protected $guarded = [];

    public function getTable(): string
    {
        return config('commerce.table_names.catalog_item_alternatives', 'commerce_catalog_item_alternatives');
    }

    /** @return array{0: string, 1: string} the two ids, lower first */
    public static function ordered(string $a, string $b): array
    {
        return strcmp($a, $b) <= 0 ? [$a, $b] : [$b, $a];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw InvalidCatalogItemAlternative::frozen();
        });

        static::creating(function (self $pair): void {
            $pair->assertPair();
        });
    }

    /** The pair is its key: a delete names both columns, never only the first. */
    protected function setKeysForSaveQuery($query): Builder
    {
        return $query->where('catalog_item_id', $this->getOriginal('catalog_item_id', $this->getAttribute('catalog_item_id')))
            ->where('alternative_id', $this->getOriginal('alternative_id', $this->getAttribute('alternative_id')));
    }

    private function assertPair(): void
    {
        $first = $this->getAttribute('catalog_item_id');
        $second = $this->getAttribute('alternative_id');

        if (! is_string($first) || ! is_string($second)) {
            throw InvalidCatalogItemAlternative::missing(is_string($first) ? $second : $first);
        }

        if ($first === $second) {
            throw InvalidCatalogItemAlternative::self($first);
        }

        if (strcmp($first, $second) > 0) {
            throw InvalidCatalogItemAlternative::order($first, $second);
        }

        $items = CatalogItem::query()->whereKey([$first, $second])->get()->keyBy('id');

        foreach ([$first, $second] as $id) {
            if (! $items->has($id)) {
                throw InvalidCatalogItemAlternative::missing($id);
            }
        }

        if ($items[$first]->merchant_id !== $items[$second]->merchant_id) {
            throw InvalidCatalogItemAlternative::merchantsDiffer($items[$first]->merchant_id, $items[$second]->merchant_id);
        }
    }
}
