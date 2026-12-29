<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Product;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Server-authoritative pricing for registered products. Drafts may save this quote,
 * but callers must still verify the snapshot at the point an invoice is issued. */
class ProductPricingService
{
    public function apply(array $items, string $organizationId, ?string $clientId, ?string $invoiceDate = null, ?string $defaultInventoryId = null): array
    {
        $client = $clientId ? Client::where('organization_id', $organizationId)->find($clientId) : null;
        if ($clientId && !$client) throw ValidationException::withMessages(['client_id' => 'El cliente no pertenece a esta organización.']);
        $tz = config('app.business_timezone', 'America/Managua');
        // Promotions apply at the moment of sale/quote, not a user-supplied backdate.
        $date = CarbonImmutable::now($tz);
        $result = [];

        foreach ($items as $item) {
            // Gifts are always derived from the current rule on the server. Never trust a
            // client-supplied zero-price gift row as proof of eligibility.
            if (($item['item_type'] ?? 'product') === 'gift') continue;
            if (($item['item_type'] ?? 'product') === 'free') {
                $result[] = $item;
                continue;
            }
            $productId = $item['product_id'] ?? null;
            if (!$productId && !empty($item['sku'])) {
                $productId = Product::where('organization_id', $organizationId)->where('sku', $item['sku'])->value('id');
            }
            $product = $productId ? Product::where('organization_id', $organizationId)->find($productId) : null;
            if (!$product) {
                if ($productId) throw ValidationException::withMessages(['product_id' => 'El producto no pertenece a esta organización.']);
                // Preserve the existing SKU-import fallback for integrations; only registered
                // products can receive server-derived wholesale/promotional prices.
                $result[] = $item;
                continue;
            }

            $qty = (float) ($item['quantity'] ?? 0);
            if ($qty <= 0) { $result[] = $item; continue; } // Preserve existing return-line behavior.
            $tierRequested = ($item['price_tier'] ?? 'retail') === 'wholesale';
            $tier = $tierRequested && $client && $product->wholesale_price !== null ? 'wholesale' : 'retail';
            // Keep the existing POS retail/inventory price for regular sales. Only
            // replace it with a server-stored value when the explicit wholesale tier is
            // selected by a registered client.
            $unitPrice = (float) ($tier === 'wholesale' ? $product->wholesale_price : ($tierRequested ? $product->price : ($item['price'] ?? $product->price)));
            $baseTotal = round($unitPrice * $qty, 2);
            $quotedPromotionDiscount = (float) data_get($item, 'pricing_snapshot.promotion_discount', 0);
            $manualDiscount = max(0, (float) ($item['discount'] ?? 0) - $quotedPromotionDiscount);
            $eligiblePromotions = Promotion::where('organization_id', $organizationId)->where('is_active', true)
                ->where('buy_product_id', $product->id)
                ->where(fn($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $date->utc()))
                ->where(fn($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $date->utc()))
                ->orderBy('priority')->orderBy('id')->get();
            $promo = $eligiblePromotions->first(function (Promotion $candidate) use ($qty) {
                if (in_array($candidate->type, ['percentage', 'fixed_amount'], true)) return true;
                return (float) $candidate->buy_quantity > 0 && (float) $candidate->reward_quantity > 0
                    && $qty >= (float) $candidate->buy_quantity;
            });
            // A manually discounted line is not also eligible for an automatic rule.
            if ($manualDiscount > 0 || $tier === 'wholesale') $promo = null;

            $discount = 0.0;
            $giftItem = null;
            if ($promo && in_array($promo->type, ['percentage', 'fixed_amount'], true)) {
                $discount = $promo->type === 'percentage'
                    ? round($baseTotal * (float) $promo->value / 100, 2)
                    : min($baseTotal, (float) $promo->value);
            } elseif ($promo && $promo->buy_quantity > 0 && $promo->reward_quantity > 0 && $qty >= (float) $promo->buy_quantity) {
                $groups = (int) floor($qty / (float) $promo->buy_quantity);
                $reward = Product::where('organization_id', $organizationId)->find($promo->reward_product_id);
                if ($reward && $groups > 0) {
                    $giftItem = [
                        'item_type' => 'gift', 'product_id' => $reward->id,
                        'product_name' => $reward->name, 'sku' => $reward->sku,
                        'origin_product_id' => $product->id,
                        'inventory_id' => $item['inventory_id'] ?? $defaultInventoryId,
                        'quantity' => $groups * (float) $promo->reward_quantity,
                        'price' => 0, 'cost' => (float) $reward->cost, 'total' => 0,
                        'discount' => 0, 'tax' => 0, 'grand_total' => 0,
                        'price_tier' => 'gift', 'promotion_id' => $promo->id,
                        'pricing_snapshot' => ['name' => $promo->name, 'type' => $promo->type, 'buy_quantity' => (float) $promo->buy_quantity, 'reward_quantity' => (float) $promo->reward_quantity, 'reward_product_id' => $reward->id, 'buy_product_id' => $product->id],
                    ];
                }
            }

            // Preserve existing manually entered line discounts; promotion discount is an
            // additional line discount but total discount can never exceed the gross total.
            $lineDiscount = min($baseTotal, $manualDiscount + $discount);
            $lineTotal = $baseTotal;
            $lineTax = max(0, (float) ($item['tax'] ?? 0));
            $result[] = array_merge($item, [
                'item_type' => 'product', 'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
                'inventory_id' => $item['inventory_id'] ?? $defaultInventoryId,
                'price' => $unitPrice, 'cost' => (float) $product->cost,
                'total' => $lineTotal, 'discount' => $lineDiscount,
                'tax' => $lineTax, 'grand_total' => max(0, round($lineTotal - $lineDiscount + $lineTax, 2)),
                'price_tier' => $tier, 'promotion_id' => $promo?->id,
                'pricing_snapshot' => $promo ? ['name' => $promo->name, 'type' => $promo->type, 'value' => $promo->value, 'buy_quantity' => $promo->buy_quantity, 'reward_quantity' => $promo->reward_quantity, 'reward_product_id' => $promo->reward_product_id, 'promotion_discount' => $discount] : null,
            ]);
            if ($giftItem) $result[] = $giftItem;
        }
        return $result;
    }
}
