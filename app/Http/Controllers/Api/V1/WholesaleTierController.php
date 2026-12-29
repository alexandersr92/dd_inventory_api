<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Product;
use App\Models\Store;
use App\Models\Inventory;
use App\Models\WholesaleTier;
use App\Models\WholesalePriceRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class WholesaleTierController extends Controller
{
    use \Illuminate\Foundation\Auth\Access\AuthorizesRequests;

    private function org(): string { return (string) Auth::user()->organization_id; }

    public function index()
    {
        $this->authorize('index', Client::class);
        return response()->json(['data' => WholesaleTier::where('organization_id', $this->org())->withCount('rules')->orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', Client::class);
        $data = $request->validate(['name'=>'required|string|max:120','code'=>['required','string','max:40',Rule::unique('wholesale_tiers','code')->where('organization_id',$this->org())],'is_active'=>'sometimes|boolean']);
        $data['organization_id'] = $this->org();
        $tier = WholesaleTier::create($data);
        return response()->json(['data'=>$tier], 201);
    }

    public function update(Request $request, string $id)
    {
        $this->authorize('update', Client::class);
        $tier = WholesaleTier::where('organization_id',$this->org())->findOrFail($id);
        $data = $request->validate(['name'=>'sometimes|required|string|max:120','code'=>['sometimes','required','string','max:40',Rule::unique('wholesale_tiers','code')->where('organization_id',$this->org())->ignore($tier->id)],'is_active'=>'sometimes|boolean']);
        $tier->update($data);
        return response()->json(['data'=>$tier->fresh('rules')]);
    }

    public function destroy(string $id)
    {
        $this->authorize('delete', Client::class);
        $tier = WholesaleTier::where('organization_id',$this->org())->findOrFail($id);
        $tier->update(['is_active'=>false]);
        return response()->noContent();
    }

    public function assign(Request $request, string $clientId)
    {
        $this->authorize('update', Client::class);
        $data = $request->validate(['wholesale_tier_id'=>'nullable|uuid']);
        $client = Client::where('organization_id',$this->org())->findOrFail($clientId);
        $tier = empty($data['wholesale_tier_id']) ? null : WholesaleTier::where('organization_id',$this->org())->where('is_active',true)->findOrFail($data['wholesale_tier_id']);
        $client->wholesale_tier_id = $tier?->id;
        $client->save();
        return response()->json(['data'=>['client_id'=>$client->id,'wholesale_tier_id'=>$tier?->id,'wholesale_tier_name'=>$tier?->name]]);
    }

    public function saveRule(Request $request, string $tierId, string $productId)
    {
        $this->authorize('update', Product::class);
        $org=$this->org();
        $tier=WholesaleTier::where('organization_id',$org)->where('is_active',true)->findOrFail($tierId);
        Product::where('organization_id',$org)->findOrFail($productId);
        $data=$request->validate([
            'type'=>['required',Rule::in(['fixed_price','percentage','fixed_amount'])],
            'value'=>'required|numeric|min:0',
            'scope'=>['required',Rule::in(['global','store','inventory','store_inventory'])],
            'store_id'=>'nullable|uuid','inventory_id'=>'nullable|uuid',
        ]);
        if ($data['type']==='percentage' && (float)$data['value']>100) abort(422,'El porcentaje no puede superar 100.');
        if (in_array($data['scope'],['store','store_inventory'],true)) Store::where('organization_id',$org)->findOrFail($data['store_id']??'');
        if (in_array($data['scope'],['inventory','store_inventory'],true)) Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']??'');
        if ($data['scope']==='store_inventory' && !Inventory::where('organization_id',$org)->whereKey($data['inventory_id'])->where(function($q)use($data){$q->where('store_id',$data['store_id'])->orWhereHas('stores',fn($s)=>$s->where('stores.id',$data['store_id']));})->exists()) abort(422,'El almacén no pertenece a la tienda seleccionada.');
        $allowed=Auth::user()->allowedStoreIds();
        if ($allowed!==null && !empty($data['store_id']) && !in_array($data['store_id'],$allowed,true)) abort(403,'No autorizado para esta tienda.');
        if ($allowed!==null && $data['scope']==='global') abort(403,'No autorizado para modificar precios globales.');
        if ($allowed!==null && !empty($data['inventory_id'])) {
            $inventory=Inventory::where('organization_id',$org)->findOrFail($data['inventory_id']);
            if (!in_array($inventory->store_id,$allowed,true) && !$inventory->stores()->whereIn('stores.id',$allowed)->exists()) abort(403,'No autorizado para este almacén.');
        }
        if (!in_array($data['scope'],['store','store_inventory'],true)) $data['store_id']=null;
        if (!in_array($data['scope'],['inventory','store_inventory'],true)) $data['inventory_id']=null;
        $key=($data['store_id']??'-').'|'.($data['inventory_id']??'-');
        $rule=WholesalePriceRule::updateOrCreate([
            'organization_id'=>$org,'wholesale_tier_id'=>$tier->id,'product_id'=>$productId,'location_key'=>$key,
        ],['scope'=>$data['scope'],'store_id'=>$data['store_id']??null,'inventory_id'=>$data['inventory_id']??null,'type'=>$data['type'],'value'=>$data['value']]);
        return response()->json(['data'=>$rule]);
    }

    public function rules(string $id)
    {
        $this->authorize('viewAny', Product::class);
        $tier=WholesaleTier::where('organization_id',$this->org())->findOrFail($id);
        return response()->json(['data'=>$tier->rules()->with('product:id,name,sku,barcode')->get()]);
    }
}
