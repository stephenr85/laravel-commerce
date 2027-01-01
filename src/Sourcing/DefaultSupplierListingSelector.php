<?php

namespace Rushing\Commerce\Sourcing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Rushing\Commerce\Contracts\SupplierListingSelector;
use Rushing\Commerce\Exceptions\ExchangeRateUnavailable;
use Rushing\Commerce\Exchange\Data\ConvertedMoney;
use Rushing\Commerce\Sourcing\Data\SupplierListing as SupplierListingData;
use Rushing\Commerce\Sourcing\Data\SupplierSelection;
use Rushing\Commerce\Sourcing\Enums\SelectionReason;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant;
use Rushing\Commerce\Sourcing\Models\SupplierDefault;
use Rushing\Commerce\Sourcing\Models\SupplierListing;

/**
 * The package's selection, in the PRD's order (CONTEXT.md, Sourcing, "Selection"):
 *
 * 1. the listing of the item's preferred Supplier (`preferred_supplier_id`), if that Supplier lists it;
 * 2. else the listing of the Merchant's default Supplier for the item's `category_ref`, if it lists it;
 * 3. else the listing with the highest normalised cost.
 *
 * The candidates are the chosen variant's listings, or with no variant the item's own (those naming no
 * variant); a variant with no key yet has none. Null when there is no eligible listing. Every
 * candidate is converted once, at one instant for the whole selection, before any step is tried, so a
 * candidate in a currency with no rate throws {@see ExchangeRateUnavailable} whichever step would
 * have won: a quote figured on the wrong basis is worse than none.
 *
 * A step whose Supplier has no candidate listing falls through. Should one Supplier have more than
 * one candidate listing, steps 1 and 2 choose among that Supplier's listings the way step 3 does.
 * Every ordering is by normalised cost (rounded half up to the target's decimals), highest first; a
 * tie goes to the latest `checked_at`, then the lowest id.
 */
class DefaultSupplierListingSelector implements SupplierListingSelector
{
    public function select(CatalogItem $item, ?CatalogItemVariant $variant = null, ?string $currency = null): ?SupplierSelection
    {
        if ($variant !== null && $variant->catalog_item_id !== $item->getKey()) {
            throw new InvalidArgumentException("Variant {$variant->getKey()} is not a variant of catalog item {$item->getKey()}.");
        }

        if ($variant !== null && $variant->getKey() === null) {
            return null; // an unsaved variant has no listing, and the item's own are not its
        }

        $currency = strtoupper($currency ?? (string) config('commerce.currency', 'USD'));
        $at = CarbonImmutable::now();

        $candidates = SupplierListing::query()
            ->where('catalog_item_id', $item->getKey())
            ->when(
                $variant === null,
                fn ($query) => $query->whereNull('catalog_item_variant_id'),
                fn ($query) => $query->where('catalog_item_variant_id', $variant->getKey()),
            )
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        /** @var list<array{SupplierListing, ConvertedMoney}> $figured */
        $figured = $candidates->map(fn (SupplierListing $listing): array => [
            $listing,
            $listing->normalizedCost($currency, $at),
        ])->values()->all();

        $steps = [
            [SelectionReason::PreferredSupplier, $item->preferred_supplier_id],
            [SelectionReason::CategoryDefault, $this->categoryDefaultSupplierId($item)],
        ];

        foreach ($steps as [$reason, $supplierId]) {
            if ($supplierId === null) {
                continue;
            }

            $theirs = array_values(array_filter($figured, fn (array $pair): bool => $pair[0]->supplier_id === $supplierId));

            if ($theirs !== []) {
                return $this->dearest($theirs, $reason);
            }
        }

        return $this->dearest($figured, SelectionReason::HighestCost);
    }

    private function categoryDefaultSupplierId(CatalogItem $item): ?string
    {
        if ($item->category_ref === null || $item->category_ref === '') {
            return null;
        }

        return SupplierDefault::query()
            ->where('merchant_id', $item->merchant_id)
            ->where('category_ref', $item->category_ref)
            ->value('supplier_id');
    }

    /** @param  list<array{SupplierListing, ConvertedMoney}>  $figured */
    private function dearest(array $figured, SelectionReason $reason): SupplierSelection
    {
        usort($figured, function (array $a, array $b): int {
            [$listingA, $costA] = $a;
            [$listingB, $costB] = $b;

            return [$costB->money->minorUnits, $listingB->checked_at->getTimestamp(), $listingA->getKey()]
                <=> [$costA->money->minorUnits, $listingA->checked_at->getTimestamp(), $listingB->getKey()];
        });

        [$listing, $cost] = $figured[0];

        return new SupplierSelection(
            listing: SupplierListingData::fromModel($listing),
            reason: $reason,
            normalizedCost: $cost->money,
            checkedAt: $listing->checked_at,
            rate: $cost->rate,
        );
    }
}
