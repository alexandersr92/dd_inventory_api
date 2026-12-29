<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\ProductLocationPrice;
use App\Models\WholesalePriceRule;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Server-authoritative pricing for registered products. Drafts may save this quote,
 * but callers must still verify the snapshot at the point an invoice is issued. */
class ProductPricingService
{
    public static function enabled(string $organizationId): bool
    {
        return Setting::where('organization_id', $organizationId)
            ->where('type', 'global')->where('key', 'enable_advanced_pricing')
            ->orderByDesc('updated_at')->value('value') === 'true';
    }

    public function apply(array $items, string $organizationId, ?string $clientId, ?string $invoiceDate = null, ?string $defaultInventoryId = null, ?string $storeId = null): array
    {
        $advanced = self::enabled($organizationId);
        $client = $clientId ? Client::where('organization_id', $organizationId)->find($clientId) : null;
        if ($clientId && !$client) throw ValidationException::withMessages(['client_id' => 'El cliente no pertenece a esta organización.']);
        if ($storeId) {
            $store = \App\Models\Store::where('organization_id',$organizationId)->find($storeId);
            if (!$store) throw ValidationException::withMessages(['store_id'=>'La tienda no pertenece a esta organización.']);
            $allowed = auth()->user()?->allowedStoreIds();
            if ($allowed !== null && !in_array($storeId,$allowed,true)) abort(403,'No autorizado para esta tienda.');
        }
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
            $inventoryId = $item['inventory_id'] ?? $defaultInventoryId;
            if ($inventoryId) {
                $inventory = Inventory::where('organization_id',$organizationId)->find($inventoryId);
                if (!$inventory || ($storeId && !$inventory->stores()->whereKey($storeId)->exists() && $inventory->store_id !== $storeId)) {
                    throw ValidationException::withMessages(['inventory_id'=>'El almacén no pertenece a esta tienda u organización.']);
                }
                $allowed=auth()->user()?->allowedStoreIds();
                if ($allowed !== null && !$storeId && !in_array($inventory->store_id,$allowed,true) && !$inventory->stores()->whereIn('stores.id',$allowed)->exists()) abort(403,'No autorizado para este almacén.');
            }
            $scopeRows = [];
            if ($storeId && $inventoryId) $scopeRows[]=['store_inventory',$storeId,$inventoryId];
            if ($storeId) $scopeRows[]=['store',$storeId,null];
            if ($inventoryId) $scopeRows[]=['inventory',null,$inventoryId];
            $location = null;
            $locationPrice=null; $locationCost=null; $priceSource='global'; $costSource='global';
            foreach ($scopeRows as [$scope,$sid,$iid]) {
                $candidate=ProductLocationPrice::where('organization_id',$organizationId)->where('product_id',$product->id)->where('scope',$scope)->where('store_id',$sid)->where('inventory_id',$iid)->first();
                if ($candidate && $candidate->price !== null && $locationPrice===null) { $locationPrice=(float)$candidate->price; $priceSource=$scope; }
                if ($candidate && $candidate->cost !== null && $locationCost===null) { $locationCost=(float)$candidate->cost; $costSource=$scope; }
                if ($location===null && $candidate) $location=$candidate;
            }
            $retailPrice = $locationPrice;
            $cost = $locationCost;
            if ($retailPrice === null && $inventoryId) {
                $inventoryPrice=InventoryDetail::where('product_id',$product->id)->where('inventory_id',$inventoryId)->value('price');
                if ($inventoryPrice !== null) { $retailPrice=(float)$inventoryPrice; $priceSource='legacy_inventory'; }
            }
            if ($retailPrice === null) $retailPrice=(float)$product->price;
            if ($cost === null) $cost=(float)$product->cost;
            $tierRequested = $advanced && ($item['price_tier'] ?? 'retail') === 'wholesale';
            $tierId=$client?->wholesale_tier_id;
            $activeTier=$tierId ? \App\Models\WholesaleTier::where('organization_id',$organizationId)->where('is_active',true)->find($tierId) : null;
            $rule=null;
            if ($tierRequested && $client && $activeTier) {
                $ruleQ=WholesalePriceRule::where('organization_id',$organizationId)->where('wholesale_tier_id',$activeTier->id)->where('product_id',$product->id);
                $ruleQ->where(function($query) use($storeId,$inventoryId) {
                    $query->where(fn($q)=>$q->where('scope','global'))
                        ->orWhere(fn($q)=>$q->where('scope','store')->where('store_id',$storeId)->whereNotNull('store_id'))
                        ->orWhere(fn($q)=>$q->where('scope','inventory')->where('inventory_id',$inventoryId)->whereNotNull('inventory_id'))
                        ->orWhere(fn($q)=>$q->where('scope','store_inventory')->where('store_id',$storeId)->where('inventory_id',$inventoryId)->whereNotNull('store_id')->whereNotNull('inventory_id'));
                });
                $rule=$ruleQ->orderByRaw("CASE scope WHEN 'store_inventory' THEN 0 WHEN 'store' THEN 1 WHEN 'inventory' THEN 2 ELSE 3 END")->first();
            }
            $tier = $tierRequested && $client && ($rule || (!$tierId && $product->wholesale_price !== null)) ? 'wholesale' : 'retail';
            // A seller authorized to issue an invoice could already edit its retail
            // price. Preserve that behavior for existing POS clients while allowing
            // upgraded clients to explicitly request the server's location price.
            $hasManualFlag = array_key_exists('manual_price', $item);
            if ($hasManualFlag && !in_array($item['manual_price'], [true, false, 0, 1, '0', '1'], true)) {
                throw ValidationException::withMessages(['manual_price' => 'El indicador de precio manual no es válido.']);
            }
            $submittedPrice = $item['price'] ?? null;
            $storedSource = data_get($item, 'pricing_snapshot.price_source');
            $explicitManual = $hasManualFlag
                ? in_array($item['manual_price'], [true, 1, '1'], true)
                : $storedSource === 'manual';
            $legacyRetail = $submittedPrice !== null && (!$advanced || (!$hasManualFlag && $storedSource === null && !$tierRequested));
            if (($explicitManual || $legacyRetail) && (!is_numeric($submittedPrice) || !is_finite((float) $submittedPrice) || (float) $submittedPrice < 0)) {
                throw ValidationException::withMessages(['price' => 'El precio manual debe ser un monto no negativo.']);
            }
            $manualPrice = $explicitManual || ($legacyRetail && abs((float) $submittedPrice - $retailPrice) >= 0.005);
            if ($manualPrice) {
                // Explicit price edits are per-line retail overrides, not changes
                // to catalog prices or to a customer's wholesale entitlement.
                $tier = 'retail';
                $priceSource = 'manual';
            }

            $unitPrice = (float) ($manualPrice ? round((float) $submittedPrice, 2) : ($tier === 'wholesale'
                ? ($rule ? match($rule->type) {
                    'fixed_price'=>(float)$rule->value,
                    'percentage'=>round($retailPrice*(1-(float)$rule->value/100),2),
                    'fixed_amount'=>max(0,round($retailPrice-(float)$rule->value,2)),
                    default=>$retailPrice,
                } : $product->wholesale_price)
                : $retailPrice));
            $baseTotal = round($unitPrice * $qty, 2);
            $quotedPromotionDiscount = (float) data_get($item, 'pricing_snapshot.promotion_discount', 0);
            $manualDiscount = max(0, (float) ($item['discount'] ?? 0) - $quotedPromotionDiscount);
            $eligiblePromotions = $advanced ? Promotion::where('organization_id', $organizationId)->where('is_active', true)
                ->where('buy_product_id', $product->id)
                ->where(fn($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $date->utc()))
                ->where(fn($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $date->utc()))
                ->orderBy('priority')->orderBy('id')->get() : collect();
            $promo = $eligiblePromotions->first(function (Promotion $candidate) use ($qty) {
                if (in_array($candidate->type, ['percentage', 'fixed_amount'], true)) return true;
                return (float) $candidate->buy_quantity > 0 && (float) $candidate->reward_quantity > 0
                    && $qty >= (float) $candidate->buy_quantity;
            });
            // A manually discounted line is not also eligible for an automatic rule.
            if ($manualPrice || $manualDiscount > 0 || $tier === 'wholesale') $promo = null;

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
                    $rewardCost=(float)$reward->cost; $rewardCostSource='global';
                    foreach ($scopeRows as [$scope,$sid,$iid]) {
                        $candidate=ProductLocationPrice::where('organization_id',$organizationId)->where('product_id',$reward->id)->where('scope',$scope)->where('store_id',$sid)->where('inventory_id',$iid)->first();
                        if ($candidate && $candidate->cost !== null) { $rewardCost=(float)$candidate->cost; $rewardCostSource=$scope; break; }
                    }
                    $giftItem = [
                        'item_type' => 'gift', 'product_id' => $reward->id,
                        'product_name' => $reward->name, 'sku' => $reward->sku,
                        'origin_product_id' => $product->id,
                        'inventory_id' => $item['inventory_id'] ?? $defaultInventoryId,
                        'quantity' => $groups * (float) $promo->reward_quantity,
                        'price' => 0, 'cost' => $rewardCost, 'total' => 0,
                        'discount' => 0, 'tax' => 0, 'grand_total' => 0,
                        'price_tier' => 'gift', 'promotion_id' => $promo->id,
                        'pricing_snapshot' => ['name' => $promo->name, 'type' => $promo->type, 'buy_quantity' => (float) $promo->buy_quantity, 'reward_quantity' => (float) $promo->reward_quantity, 'reward_product_id' => $reward->id, 'buy_product_id' => $product->id,'price_source'=>'promotion','cost_source'=>$rewardCostSource,'location_scope'=>$scopeRows[0][0]??'global'],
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
                'price' => $unitPrice, 'cost' => $cost,
                'total' => $lineTotal, 'discount' => $lineDiscount,
                'tax' => $lineTax, 'grand_total' => max(0, round($lineTotal - $lineDiscount + $lineTax, 2)),
                'price_tier' => $tier, 'promotion_id' => $promo?->id,
                'wholesale_tier_id' => $tier === 'wholesale' ? ($rule?->wholesale_tier_id ?? null) : null,
                'pricing_snapshot' => array_filter(['name' => $promo?->name, 'type' => $promo?->type, 'value' => $promo?->value, 'buy_quantity' => $promo?->buy_quantity, 'reward_quantity' => $promo?->reward_quantity, 'reward_product_id' => $promo?->reward_product_id, 'promotion_discount' => $discount ?: null,
                    'price_source'=>$tier==='wholesale'?'wholesale_tier':$priceSource,'cost_source'=>$costSource,'location_scope'=>$location?->scope,
                    'wholesale_tier_id'=>$tier==='wholesale'?$tierId:null,'wholesale_tier_name'=>$tier==='wholesale'?$activeTier?->name:null],fn($v)=>$v!==null),
            ]);
            if ($giftItem) $result[] = $giftItem;
        }
        return $result;
    }
}
