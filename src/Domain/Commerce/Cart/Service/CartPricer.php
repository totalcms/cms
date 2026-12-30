<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Cart\Service;

use TotalCMS\Domain\Commerce\Cart\Data\CartItem;
use TotalCMS\Domain\Commerce\Cart\Data\CartLineView;
use TotalCMS\Domain\Commerce\Cart\Data\CustomAmount;
use TotalCMS\Domain\Commerce\Catalog\Data\ProductView;
use TotalCMS\Domain\Commerce\Catalog\Data\VariantView;
use TotalCMS\Domain\Commerce\Catalog\Service\ProductCatalog;
use TotalCMS\Domain\Commerce\Discount\Data\DiscountLine;
use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Commerce\Payment\Data\Recurrence;
use TotalCMS\Domain\Commerce\Pricing\Data\PricedUnit;
use TotalCMS\Domain\Commerce\Pricing\Data\PricingContext;
use TotalCMS\Domain\Commerce\Pricing\Service\PricingService;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\CommerceText;
use TotalCMS\Domain\Money\Money;

/**
 * Prices a cart's lines from the catalog, now. A cart holds ids and
 * quantities, never a price, so this runs every time a cart is shown.
 *
 * A line whose product can no longer be bought is left out, with a notice
 * for the buyer. So is a line whose named amount no longer stands: one the
 * product's rules now refuse, one with none on a product that needs it, or
 * one on a product that no longer lets the buyer choose. Nothing here writes: the caller decides what to keep.
 */
final readonly class CartPricer
{
	public function __construct(
		private ProductCatalog $catalog,
		private PricingService $pricing,
		private CommerceSettings $settings,
		private CommerceText $text,
	) {
	}

	/**
	 * @param array<string,CartItem> $items the cart's lines, by line key
	 *
	 * @return array{lines: list<CartLineView>, discountLines: list<DiscountLine>, items: array<string,CartItem>, subtotal: Money, count: int, notices: list<string>}
	 *                                                                                                                                                           `items` is what was given, less what can no longer be bought
	 */
	public function price(array $items, PricingContext $ctx): array
	{
		$lines         = [];
		$discountLines = [];
		$notices       = [];
		$subtotal      = Money::zero($ctx->currency);
		$count         = 0;

		foreach ($items as $key => $item) {
			$product = $this->catalog->product($item->productId);
			$variant = $product?->variants[$item->variantId] ?? null;
			if (!$product instanceof ProductView || !$this->sellable($product, $item->variantId) || !CustomAmount::stands($item, $product, $product->isRecurring($variant), $this->settings)) {
				$notices[] = $this->goneNotice($product);
				unset($items[$key]);

				continue;
			}

			$unit    = $this->pricing->unitPrice($product, $variant, $item->qty, $ctx, $item->amount);
			$total   = $unit->unitPrice->multiply($item->qty);

			$every           = $this->recurrence($product, $variant);
			$lines[]         = new CartLineView($key, $product->id, $item->variantId, $product->title, $variant->title ?? '', $product->image, $item->qty, $unit->unitPrice, $total, $unit->source, 0, $product->isRecurring($variant) ? ProductView::BILLING_RECURRING : ProductView::BILLING_ONCE, $every->interval ?? '', $every->intervalCount ?? 0, $every->trialDays ?? 0, $product->requiresShipping);
			// A price the buyer named is not discounted, so no code sees the line.
			if ($unit->source !== PricedUnit::CUSTOM) {
				$discountLines[] = new DiscountLine($key, $product->id, $product->category, $total->amount(), false, false);
			}
			$subtotal        = $subtotal->add($total);
			$count += $item->qty;
		}

		return ['lines' => $lines, 'discountLines' => $discountLines, 'items' => $items, 'subtotal' => $subtotal, 'count' => $count, 'notices' => $notices];
	}

	/** How often a line is billed; null for one paid for once, or a plan whose period cannot be billed. */
	private function recurrence(ProductView $product, ?VariantView $variant): ?Recurrence
	{
		try {
			return $product->recurrence($variant);
		} catch (CommerceException) {
			return null;
		}
	}

	private function sellable(ProductView $product, string $variantId): bool
	{
		if (!$product->isActive()) {
			return false;
		}
		if (!$product->hasVariants) {
			return $variantId === '';
		}

		return isset($product->variants[$variantId]) && $product->variants[$variantId]->active;
	}

	private function goneNotice(?ProductView $product): string
	{
		return $product instanceof ProductView && $product->title !== ''
			? $this->text->say('cart.item_gone_named', ['title' => $product->title])
			: $this->text->say('cart.item_gone');
	}
}
