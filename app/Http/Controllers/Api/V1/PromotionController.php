<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class PromotionController extends Controller
{
    use \Illuminate\Foundation\Auth\Access\AuthorizesRequests;
    private function orgId(): string { return (string) Auth::user()->organization_id; }

    public function index()
    {
        $this->authorize('viewAny', Product::class);
        return Promotion::where('organization_id', $this->orgId())->orderBy('priority')->orderBy('id')->paginate(50);
    }

    public function store(Request $request)
    {
        $this->authorize('create', Product::class);
        $data = $this->validated($request);
        $data['organization_id'] = $this->orgId();
        $data['created_by'] = Auth::id();
        return response()->json(['data' => Promotion::create($data)], 201);
    }

    public function show(string $id)
    {
        $this->authorize('viewAny', Product::class);
        return Promotion::where('organization_id', $this->orgId())->findOrFail($id);
    }

    public function update(Request $request, string $id)
    {
        $this->authorize('update', Product::class);
        $promotion = Promotion::where('organization_id', $this->orgId())->findOrFail($id);
        $request->merge(array_merge($promotion->only(['name', 'type', 'is_active', 'priority', 'value', 'buy_quantity', 'buy_product_id', 'reward_quantity', 'reward_product_id']), $request->all()));
        $promotion->fill($this->validated($request))->save();
        return response()->json(['data' => $promotion->fresh()]);
    }

    public function destroy(string $id)
    {
        $this->authorize('delete', Product::class);
        $promotion = Promotion::where('organization_id', $this->orgId())->findOrFail($id);
        $promotion->delete();
        return response()->noContent();
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $org = $this->orgId();
        $data = $request->validate([
            'name' => [$required, 'string', 'max:150'],
            'type' => [$required, Rule::in(['percentage', 'fixed_amount', 'buy_x_get_x', 'buy_x_get_y'])],
            'is_active' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'value' => ['nullable', 'numeric', 'gt:0'],
            'buy_quantity' => ['nullable', 'numeric', 'gt:0'],
            'buy_product_id' => ['required', 'uuid'],
            'reward_quantity' => ['nullable', 'numeric', 'gt:0'],
            'reward_product_id' => ['nullable', 'uuid'],
        ]);
        $businessTimezone = config('app.business_timezone', 'America/Managua');
        if (!empty($data['starts_at'])) {
            $data['starts_at'] = \Illuminate\Support\Carbon::parse($data['starts_at'], $businessTimezone)->utc();
        }
        if (!empty($data['ends_at'])) {
            $end = \Illuminate\Support\Carbon::parse($data['ends_at'], $businessTimezone);
            if (strlen((string) $data['ends_at']) === 10) $end = $end->endOfDay();
            $data['ends_at'] = $end->utc();
        }
        $type = $data['type'] ?? $request->input('type');
        if (in_array($type, ['percentage', 'fixed_amount'], true)) {
            if (!isset($data['value']) && !$partial) abort(422, 'El valor del descuento es obligatorio.');
            if ($type === 'percentage' && isset($data['value']) && (float)$data['value'] > 100) abort(422, 'El porcentaje no puede superar 100.');
        } elseif (in_array($type, ['buy_x_get_x', 'buy_x_get_y'], true)) {
            foreach (['buy_product_id', 'buy_quantity', 'reward_quantity'] as $field) {
                if (empty($data[$field]) && !$partial) abort(422, "{$field} es obligatorio para esta promoción.");
            }
            if ($type === 'buy_x_get_y' && empty($data['reward_product_id']) && !$partial) abort(422, 'Seleccione el producto de regalo.');
            if ($type === 'buy_x_get_x') $data['reward_product_id'] = $data['buy_product_id'] ?? $request->input('buy_product_id');
        }
        foreach (['buy_product_id', 'reward_product_id'] as $field) {
            if (!empty($data[$field]) && !Product::where('organization_id', $org)->whereKey($data[$field])->exists()) {
                abort(422, 'El producto indicado no pertenece a esta organización.');
            }
        }
        return $data;
    }

    public function quote(Request $request)
    {
        $this->authorize('create', Invoice::class);
        $data = $request->validate([
            'client_id' => ['nullable', 'uuid'],
            'store_id' => ['nullable', 'uuid'],
            'inventory_id' => ['nullable', 'uuid'],
            'invoice_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price_tier' => ['nullable', Rule::in(['retail', 'wholesale'])],
            'items.*.inventory_id' => ['nullable', 'uuid'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.manual_price' => ['sometimes', 'boolean'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax' => ['nullable', 'numeric', 'min:0'],
        ]);
        $org = $this->orgId();
        $client = null;
        if (!empty($data['client_id'])) $client = Client::where('organization_id', $org)->findOrFail($data['client_id']);
        $pricedItems = app(\App\Services\ProductPricingService::class)->apply(
            $data['items'], $org, $client?->id, $data['invoice_date'] ?? null, $data['inventory_id'] ?? null, $data['store_id'] ?? null
        );
        $mayViewCost=auth()->user()->hasPermissionTo('product.cost.view') || auth()->user()->hasPermissionTo('product.cost.update');
        return response()->json(['data' => ['items' => array_map(function($item) use($client,$mayViewCost) {
                $item['price_source'] = data_get($item,'pricing_snapshot.price_source','manual');
                $item['wholesale_tier_id'] = $item['wholesale_tier_id'] ?? null;
                $item['wholesale_tier_name'] = ($item['price_tier'] ?? 'retail') === 'wholesale' ? $client?->wholesaleTier?->name : null;
                if ($mayViewCost) $item['cost_source'] = data_get($item,'pricing_snapshot.cost_source','global');
                else { unset($item['cost']); }
                return $item;
            }, $pricedItems),
            'total' => round(array_sum(array_map(fn($item) => (float)($item['grand_total'] ?? 0), $pricedItems)), 2),
            'discount' => round(array_sum(array_map(fn($item) => (float)($item['discount'] ?? 0), $pricedItems)), 2),
        ]]);
    }
}
