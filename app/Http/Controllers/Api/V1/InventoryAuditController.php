<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductLocationPrice;
use App\Models\Seller;
use App\Models\Store;
use App\Services\InventoryMovementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class InventoryAuditController extends Controller
{
    private function org(): string { return (string) Auth::user()->organization_id; }
    private function tokenId(): string { return (string) data_get(Auth::user()->currentAccessToken(),'id',''); }
    private function storeAllowed(string $id): bool
    {
        $ids=Auth::user()->allowedStoreIds();
        return ($ids===null||in_array($id,$ids,true)) && Store::where('organization_id',$this->org())->whereKey($id)->exists();
    }
    private function adminRole(): bool
    {
        $user=Auth::user();
        return $user->organization && ($user->id===$user->organization->owner_id ||
            (($user->hasRole('Owner')||$user->hasRole('Manager')) && $user->hasPermissionTo('inventory.update') && $user->hasPermissionTo('product.update')));
    }
    private function grant(string $kind,array $extra=[],int $minutes=30): string
    {
        return Crypt::encryptString(json_encode($extra+['kind'=>$kind,'organization_id'=>$this->org(),'user_id'=>Auth::id(),'token_id'=>$this->tokenId(),'expires'=>now()->addMinutes($minutes)->timestamp]));
    }
    private function readGrant(Request $request,string $kind): array
    {
        try { $grant=json_decode(Crypt::decryptString((string)$request->header('X-Inventory-Audit-Token')),true,512,JSON_THROW_ON_ERROR); }
        catch (\Throwable) { abort(403,'Volvé a autenticarte para realizar esta operación.'); }
        abort_unless(($grant['kind']??null)===$kind && ($grant['organization_id']??null)===$this->org() &&
            ($grant['user_id']??null)===Auth::id() && ($grant['token_id']??null)===$this->tokenId() &&
            ($grant['expires']??0)>now()->timestamp,403,'La autorización de inventario venció o no es válida.');
        return $grant;
    }
    private function requireAdmin(Request $request): void
    {
        abort_unless($this->adminRole(),403,'Solo un administrador puede revisar o aplicar inventarios.');
        $this->readGrant($request,'admin');
    }
    private function sellerFor(string $storeId,string $sellerId): ?Seller
    {
        if (!$this->storeAllowed($storeId)) return null;
        return Seller::where('organization_id',$this->org())->where('status','active')->whereKey($sellerId)
            ->whereHas('stores',fn($q)=>$q->where('stores.id',$storeId)->where('seller_store.status','active'))->first();
    }
    private function requireSeller(Request $request): array
    {
        $grant=$this->readGrant($request,'seller');
        abort_unless($this->sellerFor($grant['store_id'],$grant['seller_id']),403,'El vendedor ya no está autorizado en esta tienda.');
        return $grant;
    }
    public function authorizeAdmin(Request $request)
    {
        abort_unless($this->adminRole(),403);
        $data=$request->validate(['password'=>'required|string|max:255']);
        abort_unless(Hash::check($data['password'],Auth::user()->password),403,'Contraseña incorrecta.');
        return response()->json(['token'=>$this->grant('admin')]);
    }
    public function authorizeSeller(Request $request)
    {
        $data=$request->validate(['store_id'=>'required|uuid','seller_id'=>'required|uuid','pin'=>'required|string|min:4|max:10']);
        $seller=$this->sellerFor($data['store_id'],$data['seller_id']);
        abort_unless($seller && Hash::check($data['pin'],$seller->pin_hash),403,'PIN o vendedor incorrecto.');
        return response()->json(['token'=>$this->grant('seller',['store_id'=>$data['store_id'],'seller_id'=>$seller->id],480)]);
    }
    public function available(Request $request)
    {
        $data=$request->validate(['store_id'=>'required|uuid','seller_id'=>'required|uuid']);
        $available=$this->sellerFor($data['store_id'],$data['seller_id']) && DB::table('inventory_audits')->where('organization_id',$this->org())->where('store_id',$data['store_id'])->where('seller_id',$data['seller_id'])->where('status','active')->exists();
        return response()->json(['available'=>(bool)$available]);
    }
    private function auditQuery()
    { return DB::table('inventory_audits')->where('organization_id',$this->org()); }
    private function adminAudit(string $id,bool $lock=false)
    {
        $q=$this->auditQuery()->where('id',$id);
        if($lock) $q->lockForUpdate();
        $audit=$q->first();
        abort_unless($audit && $this->storeAllowed($audit->store_id),404);
        return $audit;
    }
    private function sellerAudit(array $grant,?string $id=null,bool $lock=false)
    {
        $q=$this->auditQuery()->where('store_id',$grant['store_id'])->where('seller_id',$grant['seller_id'])->where('status','active');
        if($id) $q->where('id',$id);
        if($lock) $q->lockForUpdate();
        $audit=$q->orderBy('created_at')->first();
        abort_unless($audit,404,'No hay inventario habilitado para este vendedor.');
        return $audit;
    }
    private function scopeQuery($audit)
    { return DB::table('inventory_audit_scope')->where('audit_id',$audit->id); }
    private function recordsQuery($audit)
    {
        return DB::table('inventory_audit_records as r')->join('inventory_audit_scope as s','s.id','=','r.scope_id')
            ->where('r.audit_id',$audit->id)->where('s.audit_id',$audit->id)
            ->select('r.*','s.product_id','s.inventory_detail_id','s.product_name','s.sku','s.barcode');
    }
    private function numericRow($row): array
    {
        $values=(array)$row;
        foreach(['expected_quantity','actual_quantity','applied_quantity_value'] as $key) {
            if(isset($values[$key]))$values[$key]=(int)$values[$key];
        }
        return $values;
    }
    private function summary($audit): array
    {
        $expected=$this->scopeQuery($audit)->count();
        $row=DB::table('inventory_audit_records')->where('audit_id',$audit->id)->selectRaw(
            'COUNT(*) AS counted, SUM(CASE WHEN expected_quantity <> actual_quantity OR expected_price <> actual_price THEN 1 ELSE 0 END) AS incorrect, SUM(CASE WHEN expected_quantity <> actual_quantity THEN 1 ELSE 0 END) AS quantity_differences, SUM(CASE WHEN expected_price <> actual_price THEN 1 ELSE 0 END) AS price_differences'
        )->first();
        $counted=(int)$row->counted;$mismatch=(int)$row->incorrect;
        return ['expected'=>$expected,'counted'=>$counted,'pending'=>max(0,$expected-$counted),'correct'=>$counted-$mismatch,'incorrect'=>$mismatch,
            'quantity_differences'=>(int)$row->quantity_differences,'price_differences'=>(int)$row->price_differences];
    }
    private function snapshot($audit,$scope,bool $lock=false): ?array
    {
        if(!Inventory::where('organization_id',$this->org())->whereKey($audit->inventory_id)->where(fn($q)=>$q->where('store_id',$audit->store_id)->orWhereHas('stores',fn($s)=>$s->where('stores.id',$audit->store_id)))->exists()) return null;
        $detailQuery=InventoryDetail::where('inventory_id',$audit->inventory_id)->whereKey($scope->inventory_detail_id)->where('product_id',$scope->product_id);
        if($lock) $detailQuery->lockForUpdate();
        $detail=$detailQuery->first();
        $productQuery=Product::where('organization_id',$this->org())->whereKey($scope->product_id);
        if($lock) $productQuery->lockForUpdate();
        $product=$productQuery->first();
        if(!$detail||!$product) return null;
        $price=null; $source='global';
        foreach([['store_inventory',$audit->store_id,$audit->inventory_id],['store',$audit->store_id,null],['inventory',null,$audit->inventory_id]] as [$kind,$store,$inventory]){
            $query=ProductLocationPrice::where('organization_id',$this->org())->where('product_id',$product->id)->where('scope',$kind)->where('store_id',$store)->where('inventory_id',$inventory);
            if($lock) $query->lockForUpdate();
            $row=$query->first();
            if($row && $row->price!==null){$price=(float)$row->price;$source=$kind;break;}
        }
        if($price===null&&$detail->price!==null&&is_numeric($detail->price)){$price=(float)$detail->price;$source='legacy_inventory';}
        return ['quantity'=>(int)$detail->quantity,'price'=>round($price??(float)$product->price,2),'price_source'=>$source];
    }
    private function adjustedCount($row,?array $snapshot,bool $lock=false): array
    {
        if($row->quantity_applied??false) return ['movement_delta'=>(float)$row->applied_movement_delta,'sold_after_count'=>(float)$row->applied_sold_after_count,'adjusted_quantity'=>(int)$row->applied_quantity_value,'quantity_conflict'=>false];
        if(!$snapshot) return ['movement_delta'=>0,'sold_after_count'=>0,'adjusted_quantity'=>null,'quantity_conflict'=>true];
        // Movement IDs already present in the boundary second are recorded under
        // the same stock-row lock. Later sales in that second are not lost.
        $second=Carbon::parse($row->counted_at)->format('Y-m-d H:i:s');
        $already=json_decode($row->movements_at_count??'[]',true)?:[];
        $query=InventoryMovement::where('organization_id',$this->org())
            ->where('inventory_detail_id',$row->inventory_detail_id)->where('created_at','>=',$second);
        if($already) $query->whereNotIn('id',$already);
        if($lock) $query->lockForUpdate();
        $movements=$query->get(['type','direction','quantity','reference_id','reference_type']);
        // A delayed offline invoice may already have been reflected in the physical count.
        // Legacy POS does not transmit a reliable physical issue timestamp. Fail closed.
        $offlineInvoiceIds=Invoice::where('organization_id',$this->org())->where('is_offline',true)
            ->whereIn('id',$movements->where('type','sale')->where('reference_type',Invoice::class)->pluck('reference_id')->filter()->all())->pluck('id')->all();
        $delta=0;$sold=0;$unsafe=!empty($offlineInvoiceIds);
        $normal=['sale','sale_cancel','purchase','return','transfer_in','transfer_out','gift_in','gift_out'];
        foreach($movements as $movement){
            $change=($movement->direction==='in'?1:-1)*(float)$movement->quantity;
            $delta+=$change;
            if($movement->type==='sale')$sold+=(float)$movement->quantity;
            if($movement->type==='sale_cancel')$sold-=(float)$movement->quantity;
            if(!in_array($movement->type,$normal,true))$unsafe=true;
        }
        $delta=round($delta,6);$sold=round($sold,6);$adjusted=round((float)$row->actual_quantity+$delta,6);
        // Unexpected changes or a previous manual adjustment may already have
        // corrected the discrepancy. Never silently apply it twice.
        $conflict=$unsafe||abs((float)$row->expected_quantity+$delta-$snapshot['quantity'])>0.000001||$adjusted<0||abs($adjusted-round($adjusted))>0.000001;
        return ['movement_delta'=>$delta,'sold_after_count'=>$sold,'adjusted_quantity'=>$conflict?null:$adjusted,'quantity_conflict'=>$conflict,'offline_conflict'=>!empty($offlineInvoiceIds)];
    }
    public function index(Request $request)
    {
        $this->requireAdmin($request);
        $allowed=Auth::user()->allowedStoreIds();
        $query=$this->auditQuery(); if($allowed!==null) $query->whereIn('store_id',$allowed);
        $page=$query->orderByDesc('created_at')->paginate(30);
        $page->getCollection()->transform(function($audit){
            return (array)$audit+['summary'=>$this->summary($audit),'store_name'=>Store::where('organization_id',$this->org())->whereKey($audit->store_id)->value('name'),'inventory_name'=>Inventory::where('organization_id',$this->org())->whereKey($audit->inventory_id)->value('name'),'seller_name'=>Seller::withTrashed()->where('organization_id',$this->org())->whereKey($audit->seller_id)->value('name')];
        });
        return response()->json($page);
    }
    public function create(Request $request)
    {
        $this->requireAdmin($request);
        $data=$request->validate(['name'=>'required|string|max:150','store_id'=>'required|uuid','inventory_id'=>'required|uuid','seller_id'=>'required|uuid']);
        abort_unless($this->sellerFor($data['store_id'],$data['seller_id']),422,'El vendedor debe estar activo y asignado a la tienda.');
        $inventory=Inventory::where('organization_id',$this->org())->whereKey($data['inventory_id'])->where(fn($q)=>$q->where('store_id',$data['store_id'])->orWhereHas('stores',fn($s)=>$s->where('stores.id',$data['store_id'])))->firstOrFail();
        return DB::transaction(function() use($data,$inventory){
            Inventory::whereKey($inventory->id)->lockForUpdate()->firstOrFail();
            Seller::whereKey($data['seller_id'])->lockForUpdate()->firstOrFail();
            abort_if($this->auditQuery()->where('store_id',$data['store_id'])->where('seller_id',$data['seller_id'])->where('status','active')->exists(),409,'Este vendedor ya tiene un conteo activo en esta tienda.');
            abort_if($this->auditQuery()->where('active_inventory_id',$inventory->id)->exists(),409,'Ya hay un inventario abierto o pendiente de revisión en este almacén.');
            $id=(string)Str::uuid();
            DB::table('inventory_audits')->insert($data+['id'=>$id,'organization_id'=>$this->org(),'active_inventory_id'=>$inventory->id,'created_by'=>Auth::id(),'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
            // Scope is frozen at activation; only counted rows are saved separately.
            DB::table('inventory_audit_scope')->insertUsing(['id','audit_id','inventory_detail_id','product_id','product_name','sku','barcode'],
                DB::table('inventory_details as d')->join('products as p','p.id','=','d.product_id')->where('d.inventory_id',$inventory->id)->where('p.organization_id',$this->org())
                    ->selectRaw('UUID(), ?, d.id, p.id, p.name, p.sku, p.barcode',[$id]));
            $audit=$this->auditQuery()->where('id',$id)->first();
            return response()->json(['data'=>(array)$audit+['summary'=>$this->summary($audit)]],201);
        });
    }
    public function sellerCurrent(Request $request)
    {
        $grant=$this->requireSeller($request);
        $audit=DB::transaction(function()use($grant,$request){
            $audit=$this->sellerAudit($grant,$request->query('audit_id'),true);
            if(!$audit->started_at){$this->auditQuery()->where('id',$audit->id)->update(['started_at'=>now()->format('Y-m-d H:i:s.u'),'updated_at'=>now()]);$audit=$this->auditQuery()->where('id',$audit->id)->first();}
            return $audit;
        });
        $page=$this->recordsQuery($audit)->orderByDesc('r.counted_at')->paginate(50);
        $page->getCollection()->transform(function($row)use($audit){
            $scope=(object)['inventory_detail_id'=>$row->inventory_detail_id,'product_id'=>$row->product_id];
            $snapshot=$this->snapshot($audit,$scope);
            return $this->numericRow($row)+$this->adjustedCount($row,$snapshot);
        });
        return response()->json(['data'=>(array)$audit+['summary'=>$this->summary($audit),'records'=>$page,'currency'=>Store::where('organization_id',$this->org())->whereKey($audit->store_id)->value('store_currency')??'NIO']]);
    }
    public function search(Request $request)
    {
        $grant=$this->requireSeller($request);
        $data=$request->validate(['audit_id'=>'required|uuid','q'=>'required_without:scope_id|nullable|string|max:160','scope_id'=>'required_without:q|nullable|uuid']);
        $audit=$this->sellerAudit($grant,$data['audit_id']);
        if(!empty($data['scope_id'])){
            $rows=$this->scopeQuery($audit)->where('id',$data['scope_id'])->get();
        }else{
            $q=trim($data['q']??'');
            if($q==='') return response()->json(['data'=>[]]);
            $exact=$this->scopeQuery($audit)->where(fn($w)=>$w->where('barcode',$q)->orWhere('sku',$q))->limit(25)->get();
            $rows=$exact->isNotEmpty()?$exact:$this->scopeQuery($audit)->where(fn($w)=>$w->where('product_name','like','%'.$q.'%')->orWhere('sku','like','%'.$q.'%'))->limit(25)->get();
        }
        return response()->json(['data'=>$rows->map(function($scope)use($audit){
            $snapshot=$this->snapshot($audit,$scope);
            if(!$snapshot) return null;
            $previous=$this->recordsQuery($audit)->where('r.scope_id',$scope->id)->first();
            $record=null;
            if($previous){
                $adjusted=$this->adjustedCount($previous,$snapshot);
                $record=[
                    'actual_quantity'=>(int)$previous->actual_quantity,
                    'actual_price'=>(float)$previous->actual_price,
                    'revision'=>(int)$previous->revision,
                    'adjusted_quantity'=>$adjusted['adjusted_quantity'],
                    'quantity_conflict'=>$adjusted['quantity_conflict'],
                ];
            }
            return (array)$scope+$snapshot+['already_counted'=>$previous!==null,'record'=>$record];
        })->filter()->values()]);
    }
    public function record(Request $request)
    {
        $grant=$this->requireSeller($request);
        $data=$request->validate(['audit_id'=>'required|uuid','scope_id'=>'required|uuid','observed_quantity'=>'required|integer','observed_price'=>'required|numeric|min:0|max:9999999999.99','quantity_correct'=>'required|boolean','price_correct'=>'required|boolean','actual_quantity'=>'required_if:quantity_correct,false|nullable|integer|min:0|max:2147483647','actual_price'=>'required_if:price_correct,false|nullable|numeric|min:0|max:9999999999.99','observed_revision'=>'sometimes|integer|min:0']);
        return DB::transaction(function()use($grant,$data){
            $audit=$this->sellerAudit($grant,$data['audit_id'],true);
            if(!$audit->started_at)$this->auditQuery()->where('id',$audit->id)->update(['started_at'=>now()->format('Y-m-d H:i:s.u'),'updated_at'=>now()]);
            $scope=$this->scopeQuery($audit)->where('id',$data['scope_id'])->first();
            abort_unless($scope,404);
            $snapshot=$this->snapshot($audit,$scope,true);
            abort_unless($snapshot,409,'El producto ya no está disponible.');
            abort_if(abs($snapshot['quantity']-(float)$data['observed_quantity'])>0.000001||abs($snapshot['price']-(float)$data['observed_price'])>=0.005,409,'El sistema cambió desde la consulta. Escaneá nuevamente y verificá.');
            $actualQty=$data['quantity_correct']?$snapshot['quantity']:($data['actual_quantity']??null);
            $actualPrice=$data['price_correct']?$snapshot['price']:($data['actual_price']??null);
            if($actualQty===null||$actualPrice===null||$actualQty<0) throw ValidationException::withMessages(['actual_quantity'=>'Indicá una cantidad física no negativa y un precio válido.']);
            $old=DB::table('inventory_audit_records')->where('audit_id',$audit->id)->where('scope_id',$scope->id)->first();
            // New clients send the previous revision (0 for a new count). Legacy clients remain compatible.
            abort_if(array_key_exists('observed_revision',$data) && (int)$data['observed_revision']!==($old?(int)$old->revision:0),409,'Este registro ya cambió. Actualizá los datos y verificá de nuevo.');
            $history=$old?json_decode($old->history??'[]',true):[];
            if($old) $history[]=['expected_quantity'=>$old->expected_quantity,'actual_quantity'=>$old->actual_quantity,'expected_price'=>$old->expected_price,'actual_price'=>$old->actual_price,'counted_at'=>$old->counted_at,'movements_at_count'=>json_decode($old->movements_at_count??'[]',true),'seller_id'=>$old->seller_id];
            $key=['audit_id'=>$audit->id,'scope_id'=>$scope->id];
            $countTime=now();
            $boundary=InventoryMovement::where('organization_id',$this->org())->where('inventory_detail_id',$scope->inventory_detail_id)->where('created_at','>=',$countTime->format('Y-m-d H:i:s'))->lockForUpdate()->pluck('id')->all();
            $record=['seller_id'=>$grant['seller_id'],'expected_quantity'=>$snapshot['quantity'],'actual_quantity'=>$actualQty,'expected_price'=>$snapshot['price'],'actual_price'=>round((float)$actualPrice,2),'price_source'=>$snapshot['price_source'],'counted_at'=>$countTime->format('Y-m-d H:i:s.u'),'movements_at_count'=>json_encode($boundary),'updated_at'=>now(),'revision'=>$old?($old->revision+1):1,'history'=>json_encode($history)];
            if($old)DB::table('inventory_audit_records')->where('id',$old->id)->update($record);
            else DB::table('inventory_audit_records')->insert($key+$record+['id'=>(string)Str::uuid(),'created_at'=>now()]);
            return response()->json(['message'=>'Registro guardado. No se modificó stock ni precio.','summary'=>$this->summary($audit)]);
        });
    }
    public function finish(Request $request)
    {
        $grant=$this->requireSeller($request);
        $data=$request->validate(['audit_id'=>'required|uuid']);
        return DB::transaction(function()use($grant,$data){
            $audit=$this->sellerAudit($grant,$data['audit_id'],true);
            abort_unless($this->recordsQuery($audit)->exists(),422,'Registrá al menos un producto antes de finalizar.');
            $this->auditQuery()->where('id',$audit->id)->update(['status'=>'submitted','submitted_at'=>now(),'updated_at'=>now()]);
            // Return the final immutable count list so the last auto-saved row is visible after locking.
            $page=$this->recordsQuery($audit)->orderByDesc('r.counted_at')->paginate(50,['*'],'page',1);
            $page->getCollection()->transform(function($row)use($audit){
                $scope=(object)['inventory_detail_id'=>$row->inventory_detail_id,'product_id'=>$row->product_id];
                return $this->numericRow($row)+$this->adjustedCount($row,$this->snapshot($audit,$scope));
            });
            return response()->json(['message'=>'Inventario enviado a revisión. No puede modificarse.','summary'=>$this->summary($audit),'records'=>$page]);
        });
    }
    public function show(Request $request,string $id)
    {
        $this->requireAdmin($request);$audit=$this->adminAudit($id);
        $filter=$request->validate(['filter'=>'nullable|in:all,correct,incorrect,quantity,price,pending']);
        $f=$filter['filter']??'all';
        if($f==='pending'){
            $page=$this->scopeQuery($audit)->whereNotIn('id',DB::table('inventory_audit_records')->where('audit_id',$id)->select('scope_id'))->orderBy('product_name')->paginate(100);
        }else{
            $q=$this->recordsQuery($audit);
            if($f==='correct')$q->whereColumn('expected_quantity','actual_quantity')->whereColumn('expected_price','actual_price');
            if($f==='incorrect')$q->where(fn($w)=>$w->whereColumn('expected_quantity','!=','actual_quantity')->orWhereColumn('expected_price','!=','actual_price'));
            if($f==='quantity')$q->whereColumn('expected_quantity','!=','actual_quantity');
            if($f==='price')$q->whereColumn('expected_price','!=','actual_price');
            $page=$q->orderBy('s.product_name')->paginate(100);
            $page->getCollection()->transform(function($row)use($audit){
                $scope=(object)['inventory_detail_id'=>$row->inventory_detail_id,'product_id'=>$row->product_id];
                $snapshot=$this->snapshot($audit,$scope);
                return $this->numericRow($row)+$this->adjustedCount($row,$snapshot)+['current_quantity'=>$snapshot['quantity']??null,'current_price'=>$snapshot['price']??null,
                    'price_conflict'=>!$row->price_applied&&(!$snapshot||abs($snapshot['price']-(float)$row->expected_price)>=0.005)];
            });
        }
        return response()->json(['data'=>(array)$audit+['summary'=>$this->summary($audit),'records'=>$page,'currency'=>Store::where('organization_id',$this->org())->whereKey($audit->store_id)->value('store_currency')??'NIO']]);
    }
    public function apply(Request $request,string $id,InventoryMovementService $movements)
    {
        $this->requireAdmin($request);
        $data=$request->validate(['reason'=>'required|string|min:3|max:500','finalize'=>'sometimes|boolean','queues_confirmed'=>'sometimes|boolean','corrections'=>'present|array|max:500','corrections.*.id'=>'required|uuid|distinct','corrections.*.quantity'=>'required|boolean','corrections.*.price'=>'required|boolean']);
        return DB::transaction(function()use($data,$id,$movements){
            $audit=$this->adminAudit($id,true);
            abort_unless($audit->status==='submitted',409,'Solo se puede revisar un inventario entregado.');
            $selected=collect($data['corrections'])->sortBy('id');
            $applied=0;
            foreach($selected as $choice){
                $row=$this->recordsQuery($audit)->where('r.id',$choice['id'])->first();
                abort_unless($row,422,'La corrección no pertenece a este inventario.');
                $scope=(object)['inventory_detail_id'=>$row->inventory_detail_id,'product_id'=>$row->product_id];
                $snapshot=$this->snapshot($audit,$scope,true);
                abort_unless($snapshot,409,'Producto eliminado: '.$row->product_name);
                $quantity=$choice['quantity']&&!$row->quantity_applied&&abs((float)$row->expected_quantity-(float)$row->actual_quantity)>0.000001;
                $price=$choice['price']&&!$row->price_applied&&abs((float)$row->expected_price-(float)$row->actual_price)>=0.005;
                $changes=[];
                if($quantity){
                    abort_unless($data['queues_confirmed']??false,422,'Confirmá que todas las terminales del almacén terminaron de sincronizar sus ventas antes de corregir cantidades.');
                    $adjusted=$this->adjustedCount($row,$snapshot,true);
                    abort_if($adjusted['offline_conflict']??false,409,'Venta offline sincronizada después del conteo: '.$row->product_name.'. No se puede determinar si ya se incluyó en el conteo; realizá uno nuevo con las terminales sincronizadas.');
                    abort_if($adjusted['quantity_conflict'],409,'Movimientos no conciliados desde el conteo: '.$row->product_name.'. Desmarcá esta corrección y realizá un nuevo conteo.');
                    $delta=round($adjusted['adjusted_quantity']-$snapshot['quantity'],6);
                    $movements->recordMovement(['inventory_detail_id'=>$scope->inventory_detail_id,'type'=>$delta>0?'adjustment_in':'adjustment_out','quantity'=>abs($delta),'reason'=>'Inventario: '.$data['reason'],'user_id'=>Auth::id(),'reference_id'=>$row->id,'reference_type'=>'inventory_audit']);
                    $changes+=['applied_quantity_value'=>$adjusted['adjusted_quantity'],'applied_movement_delta'=>$adjusted['movement_delta'],'applied_sold_after_count'=>$adjusted['sold_after_count'],'quantity_applied_at'=>now(),'quantity_review_reason'=>$data['reason']];
                }
                if($price){
                    abort_if(abs($snapshot['price']-(float)$row->expected_price)>=0.005,409,'El precio cambió desde el conteo: '.$row->product_name.'. Desmarcá esta corrección y realizá un nuevo conteo.');
                    ProductLocationPrice::updateOrCreate(['organization_id'=>$this->org(),'product_id'=>$scope->product_id,'location_key'=>$audit->store_id.'|'.$audit->inventory_id],
                        ['scope'=>'store_inventory','store_id'=>$audit->store_id,'inventory_id'=>$audit->inventory_id,'price'=>$row->actual_price,'updated_by'=>Auth::id()]);
                    DB::table('product_price_change_audits')->insert(['id'=>(string)Str::uuid(),'organization_id'=>$this->org(),'product_id'=>$scope->product_id,'scope'=>'store_inventory','store_id'=>$audit->store_id,'inventory_id'=>$audit->inventory_id,'field'=>'price','old_value'=>$snapshot['price'],'new_value'=>$row->actual_price,'operation'=>'inventory_audit','overwrite_local'=>false,'user_id'=>Auth::id(),'created_at'=>now()]);
                    $changes+=['applied_price_value'=>$row->actual_price,'price_applied_at'=>now(),'price_review_reason'=>$data['reason']];
                }
                if($quantity||$price){
                    DB::table('inventory_audit_records')->where('audit_id',$id)->where('id',$row->id)->update($changes+['quantity_applied'=>$quantity||$row->quantity_applied,'price_applied'=>$price||$row->price_applied,'review_reason'=>$data['reason'],'updated_at'=>now()]);
                    $applied++;
                }
            }
            if($data['finalize']??true) $this->auditQuery()->where('id',$id)->update(['status'=>'reviewed','active_inventory_id'=>null,'reviewed_by'=>Auth::id(),'reviewed_at'=>now(),'review_reason'=>$data['reason'],'updated_at'=>now()]);
            return response()->json(['message'=>'Inventario revisado. Solo se aplicaron las correcciones seleccionadas.','applied_records'=>$applied]);
        },3);
    }
    public function cancel(Request $request,string $id)
    {
        $this->requireAdmin($request);$data=$request->validate(['reason'=>'required|string|min:3|max:500']);
        return DB::transaction(function()use($data,$id){
            $audit=$this->adminAudit($id,true);
            abort_unless(in_array($audit->status,['active','submitted'],true),409);
            abort_if(DB::table('inventory_audit_records')->where('audit_id',$id)->where(fn($q)=>$q->where('quantity_applied',true)->orWhere('price_applied',true))->exists(),409,'Ya se aplicaron correcciones. Finalizá la revisión en lugar de cancelar.');
            $this->auditQuery()->where('id',$id)->update(['status'=>'cancelled','active_inventory_id'=>null,'reviewed_by'=>Auth::id(),'reviewed_at'=>now(),'review_reason'=>$data['reason'],'updated_at'=>now()]);
            return response()->json(['message'=>'Inventario cancelado sin cambios de stock ni precio.']);
        });
    }
}
