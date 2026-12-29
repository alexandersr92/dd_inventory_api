<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Store;
use App\Services\BulkProductPriceService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class BulkProductPriceController extends Controller
{
    use AuthorizesRequests;

    private function validateRequest(Request $request, bool $apply = false): array
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['global', 'store', 'inventory', 'store_inventory'])],
            'product_ids' => 'nullable|array|min:1|max:500',
            'product_ids.*' => 'required|uuid',
            'search' => 'nullable|string|max:160',
            'store_id' => 'nullable|uuid',
            'inventory_id' => 'nullable|uuid',
            'field' => ['required', Rule::in(['price', 'cost'])],
            'operation' => ['required', Rule::in(['set', 'increase_percent', 'decrease_percent', 'inherit'])],
            'value' => 'nullable|numeric|min:0|max:1000000000',
            'overwrite_local' => 'sometimes|boolean',
            'preview_token' => $apply ? 'required|string|max:8000' : 'prohibited',
        ]);
        if (empty($data['product_ids']) && empty($data['search'])) abort(422, 'Seleccioná productos o usá un filtro.');
        if (($data['scope'] === 'global') && (!empty($data['store_id']) || !empty($data['inventory_id']))) abort(422, 'El alcance global no lleva tienda ni almacén.');
        if (in_array($data['scope'], ['store', 'store_inventory'], true) && empty($data['store_id'])) abort(422, 'Seleccioná una tienda.');
        if (in_array($data['scope'], ['inventory', 'store_inventory'], true) && empty($data['inventory_id'])) abort(422, 'Seleccioná un almacén.');
        if (!in_array($data['operation'], ['inherit'], true) && !array_key_exists('value', $data)) abort(422, 'Indicá el valor del cambio.');
        if (in_array($data['operation'], ['increase_percent', 'decrease_percent'], true) && (float) ($data['value'] ?? 0) > 100) abort(422, 'El porcentaje debe estar entre 0 y 100.');
        if ($data['field'] === 'cost' && !Auth::user()->hasPermissionTo('product.cost.update')) abort(403, 'No autorizado para modificar costos.');
        $org = (string) Auth::user()->organization_id;
        if (!empty($data['store_id'])) Store::where('organization_id', $org)->findOrFail($data['store_id']);
        if (!empty($data['inventory_id'])) Inventory::where('organization_id', $org)->findOrFail($data['inventory_id']);
        $allowed=Auth::user()->allowedStoreIds();
        if ($allowed!==null && $data['scope']==='global') abort(403,'No autorizado para modificar precios globales.');
        if ($allowed!==null && !empty($data['store_id']) && !in_array($data['store_id'],$allowed,true)) abort(403,'No autorizado para esta tienda.');
        if ($allowed!==null && !empty($data['inventory_id'])) {
            $inventory=Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']);
            if (!in_array($inventory->store_id,$allowed,true) && !$inventory->stores()->whereIn('stores.id',$allowed)->exists()) abort(403,'No autorizado para este almacén.');
        }
        if ($data['scope'] === 'store_inventory' && !Inventory::where('organization_id', $org)->whereKey($data['inventory_id'])->where(function ($q) use ($data) {
            $q->where('store_id', $data['store_id'])->orWhereHas('stores', fn ($s) => $s->where('stores.id', $data['store_id']));
        })->exists()) abort(422, 'El almacén no pertenece a la tienda seleccionada.');
        return $data;
    }

    public function preview(Request $request, BulkProductPriceService $service)
    {
        $this->authorize('update', Product::class);
        return response()->json(['data' => $service->preview($this->validateRequest($request))]);
    }

    public function apply(Request $request, BulkProductPriceService $service)
    {
        $this->authorize('update', Product::class);
        return response()->json(['data' => $service->apply($this->validateRequest($request, true))]);
    }

    public function history(Request $request, string $product, BulkProductPriceService $service)
    {
        $this->authorize('viewAny', Product::class);
        $data = $request->validate(['limit' => 'nullable|integer|min:1|max:100']);
        $rows=$service->history($product, $data['limit'] ?? 50);
        if (!Auth::user()->hasPermissionTo('product.cost.view') && !Auth::user()->hasPermissionTo('product.cost.update')) $rows=$rows->reject(fn($row)=>$row->field==='cost')->values();
        return response()->json(['data' => $rows]);
    }
}
