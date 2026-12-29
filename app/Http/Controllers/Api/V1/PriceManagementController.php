<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\Product;
use App\Models\ProductLocationPrice;
use App\Models\Store;
use App\Models\WholesalePriceRule;
use App\Models\WholesaleTier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PriceManagementController extends Controller
{
    use \Illuminate\Foundation\Auth\Access\AuthorizesRequests;
    private function org(): string { return (string) Auth::user()->organization_id; }

    private function resolve(Product $product, ?string $storeId, ?string $inventoryId): array
    {
        $org=$this->org();
        $scopes=[];
        if ($storeId && $inventoryId) $scopes[]=['store_inventory',$storeId,$inventoryId];
        if ($storeId) $scopes[]=['store',$storeId,null];
        if ($inventoryId) $scopes[]=['inventory',null,$inventoryId];
        $price=null; $cost=null; $priceSource='global'; $costSource='global';
        foreach ($scopes as [$scope,$store,$inventory]) {
            $row=ProductLocationPrice::where('organization_id',$org)->where('product_id',$product->id)->where('scope',$scope)
                ->where('store_id',$store)->where('inventory_id',$inventory)->first();
            if ($row?->price !== null && $price === null) { $price=(float)$row->price; $priceSource=$scope; }
            if ($row?->cost !== null && $cost === null) { $cost=(float)$row->cost; $costSource=$scope; }
        }
        if ($price === null && $inventoryId) {
            $detail=InventoryDetail::where('product_id',$product->id)->where('inventory_id',$inventoryId)->first();
            if ($detail && $detail->price !== null) { $price=(float)$detail->price; $priceSource='legacy_inventory'; }
        }
        return ['price'=>$price ?? (float)$product->price,'cost'=>$cost ?? (float)$product->cost,'price_source'=>$priceSource,'cost_source'=>$costSource];
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Product::class);
        $data=$request->validate(['q'=>'nullable|string|max:160','search'=>'nullable|string|max:160','store_id'=>'nullable|uuid','inventory_id'=>'nullable|uuid','category_id'=>'nullable|uuid','wholesale_tier_id'=>'nullable|uuid','per_page'=>'nullable|integer|min:1|max:100']);
        $org=$this->org();
        if (!empty($data['store_id'])) Store::where('organization_id',$org)->findOrFail($data['store_id']);
        if (!empty($data['inventory_id'])) Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']);
        $allowed=Auth::user()->allowedStoreIds();
        if ($allowed!==null) {
            if (!empty($data['store_id']) && !in_array($data['store_id'],$allowed,true)) abort(403,'No autorizado para esta tienda.');
            if (!empty($data['inventory_id'])) {
                $inventory=Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']);
                if (!in_array($inventory->store_id,$allowed,true) && !$inventory->stores()->whereIn('stores.id',$allowed)->exists()) abort(403,'No autorizado para este almacén.');
            }
        }
        $q=Product::where('organization_id',$org)->with(['category'])->orderBy('name');
        if (!empty($data['category_id'])) $q->where('category_id',$data['category_id']);
        $search=$data['q']??$data['search']??null;
        if ($search) $q->where(fn($w)=>$w->where('name','like','%'.$search.'%')->orWhere('sku','like','%'.$search.'%')->orWhere('barcode','like','%'.$search.'%'));
        $page=$q->paginate($data['per_page']??25);
        $tiers=WholesaleTier::where('organization_id',$org)->where('is_active',true)->when(!empty($data['wholesale_tier_id']),fn($t)=>$t->whereKey($data['wholesale_tier_id']))->get();
        $page->getCollection()->transform(function(Product $product) use($data,$tiers) {
            $base=$this->resolve($product,$data['store_id']??null,$data['inventory_id']??null);
            $wholesale=$tiers->map(function($tier) use($product,$data,$base) {
                $rule=WholesalePriceRule::where('organization_id',$this->org())->where('wholesale_tier_id',$tier->id)->where('product_id',$product->id)
                    ->where(function($q) use($data) {
                        $q->where('scope','global');
                        if (!empty($data['store_id'])) $q->orWhere(fn($s)=>$s->where('scope','store')->where('store_id',$data['store_id']));
                        if (!empty($data['inventory_id'])) $q->orWhere(fn($s)=>$s->where('scope','inventory')->where('inventory_id',$data['inventory_id']));
                        if (!empty($data['store_id']) && !empty($data['inventory_id'])) $q->orWhere(fn($s)=>$s->where('scope','store_inventory')->where('store_id',$data['store_id'])->where('inventory_id',$data['inventory_id']));
                    });
                $rule=$rule->orderByRaw("CASE scope WHEN 'store_inventory' THEN 0 WHEN 'store' THEN 1 WHEN 'inventory' THEN 2 ELSE 3 END")->first();
                if (!$rule) return ['id'=>$tier->id,'name'=>$tier->name,'code'=>$tier->code,'type'=>null,'value'=>null,'effective_price'=>null];
                $value=(float)$rule->value;
                $price=match($rule->type){'fixed_price'=>$value,'percentage'=>round($base['price']*(1-$value/100),2),'fixed_amount'=>max(0,round($base['price']-$value,2)),default=>$base['price']};
                return ['id'=>$tier->id,'name'=>$tier->name,'code'=>$tier->code,'type'=>$rule->type,'value'=>$value,'effective_price'=>$price];
            })->values();
            $mayViewCost=Auth::user()->hasPermissionTo('product.cost.view') || Auth::user()->hasPermissionTo('product.cost.update');
            $scope=!empty($data['store_id'])&&!empty($data['inventory_id'])?'store_inventory':(!empty($data['store_id'])?'store':(!empty($data['inventory_id'])?'inventory':'global'));
            return ['id'=>$product->id,'product_id'=>$product->id,'name'=>$product->name,'sku'=>$product->sku,'barcode'=>$product->barcode,'category_id'=>$product->category_id,'scope'=>$scope,'store_id'=>$data['store_id']??null,'inventory_id'=>$data['inventory_id']??null,'price'=>$base['price'],'cost'=>$mayViewCost?$base['cost']:null,'price_source'=>$base['price_source'],'cost_source'=>$mayViewCost?$base['cost_source']:null,'wholesale_price'=>$product->wholesale_price,'wholesale_tiers'=>$wholesale];
        });
        return $page;
    }

    public function updateLocation(Request $request, string $productId)
    {
        $this->authorize('update', Product::class);
        $org=$this->org(); $product=Product::where('organization_id',$org)->findOrFail($productId);
        $data=$request->validate(['scope'=>['required',Rule::in(['global','store','inventory','store_inventory'])],'store_id'=>'nullable|uuid','inventory_id'=>'nullable|uuid','price'=>'nullable|numeric|min:0','cost'=>'nullable|numeric|min:0','wholesale_price'=>'nullable|numeric|min:0']);
        if (array_key_exists('cost',$data) && !Auth::user()->hasPermissionTo('product.cost.update')) abort(403,'No autorizado para modificar costos.');
        if (in_array($data['scope'],['store','store_inventory'])) Store::where('organization_id',$org)->findOrFail($data['store_id']??'');
        if (in_array($data['scope'],['inventory','store_inventory'])) Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']??'');
        if ($data['scope']==='store_inventory' && !Inventory::where('organization_id',$org)->whereKey($data['inventory_id'])->where(function($q)use($data){$q->where('store_id',$data['store_id'])->orWhereHas('stores',fn($s)=>$s->where('stores.id',$data['store_id']));})->exists()) abort(422,'El almacén no pertenece a la tienda seleccionada.');
        $allowed=Auth::user()->allowedStoreIds();
        if ($allowed!==null && !empty($data['store_id']) && !in_array($data['store_id'],$allowed,true)) abort(403,'No autorizado para esta tienda.');
        if ($allowed!==null && $data['scope']==='global') abort(403,'No autorizado para modificar precios globales.');
        if ($allowed!==null && !empty($data['inventory_id'])) {
            $inventory=Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']);
            if (!in_array($inventory->store_id,$allowed,true) && !$inventory->stores()->whereIn('stores.id',$allowed)->exists()) abort(403,'No autorizado para este almacén.');
        }
        if ($data['scope']!=='global' && array_key_exists('wholesale_price',$data)) abort(422,'El precio mayorista general se configura en alcance global.');
        if (!in_array($data['scope'],['store','store_inventory'],true)) $data['store_id']=null;
        if (!in_array($data['scope'],['inventory','store_inventory'],true)) $data['inventory_id']=null;
        if ($data['scope']==='global') {
            $changes=array_filter(['price'=>$data['price']??null,'cost'=>$data['cost']??null],fn($v)=>$v!==null);
            if (array_key_exists('wholesale_price',$data)) $changes['wholesale_price']=$data['wholesale_price'];
            $product->update($changes);
            $response=['product_id'=>$product->id,'scope'=>'global','price'=>$product->price,'wholesale_price'=>$product->wholesale_price];
            if (Auth::user()->hasPermissionTo('product.cost.view') || Auth::user()->hasPermissionTo('product.cost.update')) $response['cost']=$product->cost;
            return response()->json(['data'=>$response]);
        }
        $key=($data['store_id']??'-').'|'.($data['inventory_id']??'-');
        $changes=['scope'=>$data['scope'],'store_id'=>$data['store_id']??null,'inventory_id'=>$data['inventory_id']??null,'updated_by'=>Auth::id()];
        foreach (['price','cost'] as $field) if (array_key_exists($field,$data)) $changes[$field]=$data[$field];
        $row=ProductLocationPrice::updateOrCreate(['organization_id'=>$org,'product_id'=>$product->id,'location_key'=>$key],$changes);
        if (!Auth::user()->hasPermissionTo('product.cost.view') && !Auth::user()->hasPermissionTo('product.cost.update')) $row->makeHidden(['cost']);
        return response()->json(['data'=>$row]);
    }

    public function saveRule(Request $request, string $tier, string $product)
    {
        return app(WholesaleTierController::class)->saveRule($request,$tier,$product);
    }
}
