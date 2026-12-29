<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductLocationPrice;
use App\Models\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BulkProductPriceService
{
    public function preview(array $data): array
    {
        $org = (string) Auth::user()->organization_id;
        $products = $this->products($data, $org);
        if ($products->isEmpty()) {
            throw ValidationException::withMessages(['product_ids' => 'No se encontraron productos para actualizar.']);
        }
        if ($products->count() > 500) {
            throw ValidationException::withMessages(['product_ids' => 'La operación masiva admite hasta 500 productos por lote.']);
        }
        $rows = $products->map(fn (Product $p) => $this->row($p, $data, $org))->values()->all();
        $payload = [
            'organization_id' => $org,
            'user_id' => (string) Auth::id(),
            'criteria' => $this->criteria($data),
            'snapshot' => hash('sha256', json_encode($rows)),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ];
        $overridden = array_sum(array_map(fn ($r) => (int) $r['overrides_to_overwrite'], $rows));
        return [
            'preview_token' => Crypt::encryptString(json_encode($payload)),
            'affected_count' => count($rows),
            'overridden_count' => $overridden,
            'rows' => $rows,
        ];
    }

    public function apply(array $data): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($data['preview_token']), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['preview_token' => 'La vista previa no es válida; generá una nueva.']);
        }
        $org = (string) Auth::user()->organization_id;
        if (($payload['organization_id'] ?? null) !== $org || ($payload['user_id'] ?? null) !== (string) Auth::id() || ($payload['expires_at'] ?? 0) < now()->timestamp) {
            throw ValidationException::withMessages(['preview_token' => 'La vista previa venció; generá una nueva.']);
        }
        if (($payload['criteria'] ?? null) !== $this->criteria($data)) {
            throw ValidationException::withMessages(['preview_token' => 'Los parámetros cambiaron; generá una nueva vista previa.']);
        }
        return DB::transaction(function () use ($data, $payload, $org) {
            $products = $this->products($data, $org, true);
            $rows = $products->map(fn (Product $p) => $this->row($p, $data, $org))->values()->all();
            if (!hash_equals((string) ($payload['snapshot'] ?? ''), hash('sha256', json_encode($rows)))) {
                throw new ConflictHttpException('Los precios cambiaron después de la vista previa. Actualizá y volvé a revisar.');
            }
            $updated = 0;
            foreach ($rows as $row) {
                $product = Product::where('organization_id', $org)->whereKey($row['product_id'])->lockForUpdate()->firstOrFail();
                $before = $row['before'];
                $after = $row['after'];
                $field = $data['field'];
                $scope = $data['scope'];
                if ($scope === 'global') {
                    if ($data['operation'] === 'inherit') continue;
                    $product->forceFill([$field => $after])->save();
                    if (!empty($data['overwrite_local'])) {
                        ProductLocationPrice::where('organization_id', $org)->where('product_id', $product->id)->update([$field => $after, 'updated_by' => Auth::id()]);
                        // Older installations store a location-specific retail price in
                        // inventory_details. Only replace it after explicit confirmation.
                        if ($field === 'price') {
                            DB::table('inventory_details')->where('product_id', $product->id)->whereNotNull('price')->update(['price' => $after]);
                        }
                    }
                } else {
                    $key = ['organization_id' => $org, 'product_id' => $product->id, 'scope' => $scope,
                        'store_id' => $data['store_id'] ?? null, 'inventory_id' => $data['inventory_id'] ?? null,
                        'location_key' => ($data['store_id'] ?? '-').'|'.($data['inventory_id'] ?? '-')];
                    $record = ProductLocationPrice::where($key)->lockForUpdate()->first();
                    if ($data['operation'] === 'inherit') {
                        if ($record) {
                            $record->forceFill([$field => null, 'updated_by' => Auth::id()])->save();
                            if ($record->price === null && $record->cost === null) $record->delete();
                        }
                    } else {
                        $record = $record ?: new ProductLocationPrice();
                        $record->forceFill($key + [$field => $after, 'updated_by' => Auth::id()])->save();
                    }
                }
                DB::table('product_price_change_audits')->insert([
                    'id' => (string) \Illuminate\Support\Str::uuid(), 'organization_id' => $org,
                    'product_id' => $product->id, 'scope' => $scope, 'store_id' => $data['store_id'] ?? null,
                    'inventory_id' => $data['inventory_id'] ?? null, 'field' => $field,
                    'old_value' => $before, 'new_value' => $data['operation'] === 'inherit' ? null : $after,
                    'operation' => $data['operation'], 'overwrite_local' => (bool) ($data['overwrite_local'] ?? false),
                    'user_id' => Auth::id(), 'created_at' => now(),
                ]);
                $updated++;
            }
            return ['updated_count' => $updated, 'rejected_count' => 0];
        }, 3);
    }

    public function history(string $productId, int $limit = 50)
    {
        $org = (string) Auth::user()->organization_id;
        Product::where('organization_id', $org)->findOrFail($productId);
        return DB::table('product_price_change_audits')->where('organization_id', $org)->where('product_id', $productId)
            ->orderByDesc('created_at')->limit($limit)->get();
    }

    private function products(array $data, string $org, bool $lock = false)
    {
        $query = Product::where('organization_id', $org)->orderBy('id');
        if (!empty($data['product_ids'])) $query->whereIn('id', $data['product_ids']);
        elseif (!empty($data['search'])) $query->where(fn ($q) => $q->where('name', 'like', '%'.$data['search'].'%')->orWhere('sku', 'like', '%'.$data['search'].'%')->orWhere('barcode', 'like', '%'.$data['search'].'%'));
        else throw ValidationException::withMessages(['product_ids' => 'Indicá productos o un filtro de búsqueda.']);
        if ($lock) $query->lockForUpdate();
        return $query->limit(501)->get();
    }

    private function row(Product $product, array $data, string $org): array
    {
        $field = $data['field'];
        $scope = $data['scope'];
        $base = (float) ($product->{$field} ?? 0);
        $key = ['organization_id' => $org, 'product_id' => $product->id, 'scope' => $scope,
            'store_id' => $data['store_id'] ?? null, 'inventory_id' => $data['inventory_id'] ?? null,
            'location_key' => ($data['store_id'] ?? '-').'|'.($data['inventory_id'] ?? '-')];
        $record = $scope === 'global' ? null : ProductLocationPrice::where($key)->first();
        $override = $record && $record->{$field} !== null;
        $current = $base;
        if ($scope !== 'global') {
            $sid=$data['store_id']??null; $iid=$data['inventory_id']??null;
            $fallbackScopes=[];
            if ($sid && $iid) $fallbackScopes[]=['store_inventory',$sid,$iid];
            if ($sid) $fallbackScopes[]=['store',$sid,null];
            if ($iid) $fallbackScopes[]=['inventory',null,$iid];
            foreach ($fallbackScopes as [$fallbackScope,$fallbackStore,$fallbackInventory]) {
                if ($fallbackScope===$scope && $fallbackStore===$sid && $fallbackInventory===$iid) continue;
                $fallback=ProductLocationPrice::where('organization_id',$org)->where('product_id',$product->id)->where('scope',$fallbackScope)->where('store_id',$fallbackStore)->where('inventory_id',$fallbackInventory)->first();
                if ($fallback && $fallback->{$field}!==null) { $current=(float)$fallback->{$field}; break; }
            }
            if ($current===$base && $field==='price' && $iid) {
                $detail=DB::table('inventory_details')->where('product_id',$product->id)->where('inventory_id',$iid)->value('price');
                if ($detail!==null) $current=(float)$detail;
            }
            if ($override) $current=(float)$record->{$field};
        }
        $value = isset($data['value']) ? (float) $data['value'] : null;
        $after = match ($data['operation']) {
            'set' => $value,
            'increase_percent' => round($current * (1 + $value / 100), 2),
            'decrease_percent' => round($current * (1 - $value / 100), 2),
            'inherit' => null,
            default => $current,
        };
        $localOverrides = ($scope === 'global' && !empty($data['overwrite_local']))
            ? ProductLocationPrice::where('organization_id', $org)->where('product_id', $product->id)->whereNotNull($field)->get(['id', $field])->toArray() : [];
        $legacyOverrides = ($scope === 'global' && !empty($data['overwrite_local']) && $field === 'price')
            ? DB::table('inventory_details')->where('product_id', $product->id)->whereNotNull('price')->get(['id', 'inventory_id', 'price'])->toArray() : [];
        $overridesToOverwrite = count($localOverrides) + count($legacyOverrides);
        $overrideFingerprint = hash('sha256', json_encode([$localOverrides, $legacyOverrides]));
        return ['product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
            'location' => ['scope' => $scope, 'store_id' => $data['store_id'] ?? null, 'inventory_id' => $data['inventory_id'] ?? null],
            'before' => $current, 'after' => $after, 'is_override' => (bool) $override,
            'overrides_to_overwrite' => $overridesToOverwrite, 'override_fingerprint' => $overrideFingerprint];
    }

    private function criteria(array $data): array
    {
        return ['scope' => $data['scope'], 'product_ids' => $data['product_ids'] ?? null, 'search' => $data['search'] ?? null,
            'store_id' => $data['store_id'] ?? null, 'inventory_id' => $data['inventory_id'] ?? null,
            'field' => $data['field'], 'operation' => $data['operation'], 'value' => $data['value'] ?? null,
            'overwrite_local' => (bool) ($data['overwrite_local'] ?? false)];
    }
}
