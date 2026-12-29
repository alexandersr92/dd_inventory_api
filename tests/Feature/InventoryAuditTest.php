<?php
namespace Tests\Feature;

use App\Models\{Organization,User,Store,Inventory,InventoryDetail,Product,Seller,ProductLocationPrice,InventoryMovement};
use App\Services\{TenantManager,InventoryMovementService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryAuditTest extends TestCase
{
    use RefreshDatabase;
    private $org,$owner,$staff,$store,$warehouse,$seller,$item,$stock,$untouched;
    protected function setUp():void {
        parent::setUp();
        $this->org=Organization::factory()->create(['status'=>'active','is_lifetime'=>true,'tenancy_type'=>'shared']);
        TenantManager::setTenant($this->org);
        $this->owner=User::factory()->create(['organization_id'=>$this->org->id,'password'=>Hash::make('Test-only-321!')]);
        $this->org->update(['owner_id'=>$this->owner->id]);
        $this->setupTenantUser($this->owner,$this->org);
        $this->store=Store::factory()->create(['organization_id'=>$this->org->id]);
        $this->warehouse=Inventory::factory()->create(['organization_id'=>$this->org->id,'store_id'=>$this->store->id]);
        $this->seller=Seller::factory()->create(['organization_id'=>$this->org->id,'status'=>'active','pin_hash'=>Hash::make('2468')]);
        $this->seller->stores()->attach($this->store->id,['status'=>'active','organization_id'=>$this->org->id]);
        $this->staff=User::factory()->create(['organization_id'=>$this->org->id,'seller_id'=>$this->seller->id]);
        $this->staff->assignRole('Seller');
        $this->staff->stores()->attach($this->store->id);
        $this->item=Product::factory()->create(['organization_id'=>$this->org->id,'price'=>100,'sku'=>'COUNT-1','barcode'=>'10000001']);
        $this->stock=InventoryDetail::factory()->create(['inventory_id'=>$this->warehouse->id,'product_id'=>$this->item->id,'quantity'=>12,'price'=>100]);
        $other=Product::factory()->create(['organization_id'=>$this->org->id,'sku'=>'COUNT-2']);
        $this->untouched=InventoryDetail::factory()->create(['inventory_id'=>$this->warehouse->id,'product_id'=>$other->id,'quantity'=>5,'price'=>50]);
    }
    private function admin(): array {
        Sanctum::actingAs($this->owner);
        $token=$this->postJson('/api/v1/inventory-audits/admin/authorize',['password'=>'Test-only-321!'])->assertOk()->json('token');
        return ['X-Inventory-Audit-Token'=>$token];
    }
    private function seller(): array {
        Sanctum::actingAs($this->staff);
        $token=$this->postJson('/api/v1/inventory-audits/seller/authorize',['store_id'=>$this->store->id,'seller_id'=>$this->seller->id,'pin'=>'2468'])->assertOk()->json('token');
        return ['X-Inventory-Audit-Token'=>$token];
    }
    private function open(array $header): string {
        return $this->postJson('/api/v1/inventory-audits/admin/sessions',['name'=>'Conteo test','store_id'=>$this->store->id,'inventory_id'=>$this->warehouse->id,'seller_id'=>$this->seller->id],$header)->assertCreated()->assertJsonPath('data.summary.expected',2)->json('data.id');
    }
    private function recordCount(string $id,array $header):string {
        $scope=$this->getJson('/api/v1/inventory-audits/seller/search?audit_id='.$id.'&q=10000001',$header)->assertOk()->assertJsonPath('data.0.quantity',12)->json('data.0.id');
        $this->postJson('/api/v1/inventory-audits/seller/records',['audit_id'=>$id,'scope_id'=>$scope,'observed_quantity'=>12,'observed_price'=>100,'quantity_correct'=>false,'actual_quantity'=>10,'price_correct'=>false,'actual_price'=>110],$header)->assertOk()->assertJsonPath('summary.incorrect',1);
        $this->assertEquals(12,$this->stock->fresh()->quantity);
        return $scope;
    }
    public function test_sale_after_count_is_reconciled_and_only_admin_applies_selected_differences():void {
        $admin=$this->admin();$id=$this->open($admin);
        $seller=$this->seller();$this->getJson('/api/v1/inventory-audits/seller/session?audit_id='.$id,$seller)->assertOk()->assertJsonPath('data.id',$id);
        $this->assertNotNull(\Illuminate\Support\Facades\DB::table('inventory_audits')->where('id',$id)->value('started_at'));
        $scope=$this->recordCount($id,$seller);
        $this->postJson('/api/v1/inventory-audits/admin/authorize',['password'=>'Test-only-321!'])->assertForbidden();
        // Sale after the recorded physical count: system 12 -> 10, actual 10 -> 8.
        $sale=$this->postJson('/api/v1/invoices',[
            'store_id'=>$this->store->id,'inventory_id'=>$this->warehouse->id,'seller_id'=>$this->seller->id,
            'invoice_date'=>now()->toDateString(),'client_name'=>'Consumidor Final','total'=>2,'discount'=>0,'tax'=>0,
            'grand_total'=>200,'pricing_expected_total'=>200,'payment_method'=>'CASH','payment_date'=>now()->toDateString(),
            'products'=>[['product_id'=>$this->item->id,'inventory_id'=>$this->warehouse->id,'quantity'=>2,'price'=>100,'manual_price'=>false]]
        ])->assertCreated();
        $this->assertEquals(10,$this->stock->fresh()->quantity);
        $this->getJson('/api/v1/inventory-audits/seller/session?audit_id='.$id,$seller)->assertOk()->assertJsonPath('data.records.data.0.adjusted_quantity',8)->assertJsonPath('data.summary.pending',1);
        $this->getJson('/api/v1/inventory-audits/seller/search?audit_id='.$id.'&scope_id='.$scope,$seller)->assertOk()->assertJsonPath('data.0.quantity',10)->assertJsonPath('data.0.record.adjusted_quantity',8)->assertJsonPath('data.0.record.actual_price',110);
        $this->postJson('/api/v1/inventory-audits/seller/finish',['audit_id'=>$id],$seller)->assertOk();
        $this->postJson('/api/v1/inventory-audits/seller/records',['audit_id'=>$id,'scope_id'=>$scope,'observed_quantity'=>10,'observed_price'=>100,'quantity_correct'=>true,'price_correct'=>true],$seller)->assertNotFound();
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/apply',['reason'=>'Unauthorized','corrections'=>[]],$seller)->assertForbidden();
        $admin=$this->admin();
        $report=$this->getJson('/api/v1/inventory-audits/admin/sessions/'.$id,$admin)->assertOk()->assertJsonPath('data.records.data.0.adjusted_quantity',8)->assertJsonPath('data.records.data.0.quantity_conflict',false)->assertJsonPath('data.summary.pending',1);
        $record=$report->json('data.records.data.0.id');
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/apply',['reason'=>'Conteo verificado','queues_confirmed'=>true,'corrections'=>[['id'=>$record,'quantity'=>true,'price'=>true]]],$admin)->assertOk()->assertJsonPath('applied_records',1);
        $this->assertEquals(8,$this->stock->fresh()->quantity);
        $this->getJson('/api/v1/inventory-audits/admin/sessions/'.$id,$admin)->assertOk()->assertJsonPath('data.records.data.0.applied_quantity_value',8)->assertJsonPath('data.records.data.0.adjusted_quantity',8)->assertJsonPath('data.records.data.0.quantity_conflict',false);
        $this->assertEquals(5,$this->untouched->fresh()->quantity);
        $this->assertEquals(100,(float)$this->item->fresh()->price);
        $this->assertEquals(110,(float)ProductLocationPrice::where('product_id',$this->item->id)->firstOrFail()->price);
        $this->assertDatabaseHas('inventory_movements',['inventory_detail_id'=>$this->stock->id,'reference_type'=>'inventory_audit','type'=>'adjustment_out','quantity'=>2]);
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/apply',['reason'=>'Duplicate','corrections'=>[['id'=>$record,'quantity'=>true,'price'=>true]]],$admin)->assertStatus(409);
        $this->assertEquals(8,$this->stock->fresh()->quantity);
    }
    public function test_untracked_stock_change_conflicts_without_mutating_price_or_stock():void {
        $id=$this->open($this->admin());$seller=$this->seller();$this->recordCount($id,$seller);
        $this->stock->update(['quantity'=>9]); // Does not match recorded movement history.
        $this->postJson('/api/v1/inventory-audits/seller/finish',['audit_id'=>$id],$seller)->assertOk();
        $admin=$this->admin();
        $record=$this->getJson('/api/v1/inventory-audits/admin/sessions/'.$id,$admin)->assertOk()->assertJsonPath('data.records.data.0.quantity_conflict',true)->json('data.records.data.0.id');
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/apply',['reason'=>'Revisión','queues_confirmed'=>true,'corrections'=>[['id'=>$record,'quantity'=>true,'price'=>true]]],$admin)->assertStatus(409);
        $this->assertEquals(9,$this->stock->fresh()->quantity);
        $this->assertDatabaseMissing('product_location_prices',['product_id'=>$this->item->id]);
    }
    public function test_late_offline_sale_requires_recount_instead_of_double_decrement():void {
        $id=$this->open($this->admin());$seller=$this->seller();$this->recordCount($id,$seller);
        $this->postJson('/api/v1/invoices',[
            'store_id'=>$this->store->id,'inventory_id'=>$this->warehouse->id,'seller_id'=>$this->seller->id,
            'invoice_date'=>now()->toDateString(),'client_name'=>'Consumidor Final','total'=>2,'discount'=>0,'tax'=>0,
            'grand_total'=>200,'pricing_expected_total'=>200,'payment_method'=>'CASH','payment_date'=>now()->toDateString(),
            'is_offline'=>true,'offline_reference'=>(string)\Illuminate\Support\Str::uuid(),'offline_number'=>'OFF-QA-001',
            'products'=>[['product_id'=>$this->item->id,'inventory_id'=>$this->warehouse->id,'quantity'=>2,'price'=>100,'manual_price'=>false]]
        ])->assertCreated();
        $this->postJson('/api/v1/inventory-audits/seller/finish',['audit_id'=>$id],$seller)->assertOk();
        $admin=$this->admin();
        $record=$this->getJson('/api/v1/inventory-audits/admin/sessions/'.$id,$admin)->assertOk()->assertJsonPath('data.records.data.0.offline_conflict',true)->assertJsonPath('data.records.data.0.quantity_conflict',true)->json('data.records.data.0.id');
        $body=['reason'=>'Revisión','corrections'=>[['id'=>$record,'quantity'=>true,'price'=>true]]];
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/apply',$body,$admin)->assertStatus(422);
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/apply',$body+['queues_confirmed'=>true],$admin)->assertStatus(409);
        $this->assertEquals(10,$this->stock->fresh()->quantity);
        $this->assertDatabaseMissing('product_location_prices',['product_id'=>$this->item->id]);
    }
    public function test_fast_count_edit_returns_saved_values_and_rejects_stale_revision():void {
        $id=$this->open($this->admin());$seller=$this->seller();
        $scope=$this->recordCount($id,$seller);
        $this->getJson('/api/v1/inventory-audits/seller/search?audit_id='.$id.'&scope_id='.$scope,$seller)
            ->assertOk()->assertJsonPath('data.0.id',$scope)
            ->assertJsonPath('data.0.record.actual_quantity',10)
            ->assertJsonPath('data.0.record.actual_price',110)
            ->assertJsonPath('data.0.record.adjusted_quantity',10)
            ->assertJsonPath('data.0.record.quantity_conflict',false)
            ->assertJsonPath('data.0.record.revision',1);
        $payload=['audit_id'=>$id,'scope_id'=>$scope,'observed_quantity'=>12,'observed_price'=>100,
            'quantity_correct'=>true,'price_correct'=>true,'observed_revision'=>0];
        $this->postJson('/api/v1/inventory-audits/seller/records',$payload,$seller)->assertStatus(409);
        $payload['observed_revision']=1;
        $this->postJson('/api/v1/inventory-audits/seller/records',$payload,$seller)->assertOk()->assertJsonPath('summary.counted',1)->assertJsonPath('summary.correct',1);
        $this->getJson('/api/v1/inventory-audits/seller/search?audit_id='.$id.'&q=10000001',$seller)->assertOk()
            ->assertJsonPath('data.0.record.actual_quantity',12)
            ->assertJsonPath('data.0.record.actual_price',100)
            ->assertJsonPath('data.0.record.revision',2);
        $this->assertEquals(12,$this->stock->fresh()->quantity);
        $this->assertDatabaseCount('inventory_audit_records',1);
        $this->postJson('/api/v1/inventory-audits/seller/finish',['audit_id'=>$id],$seller)->assertOk()->assertJsonPath('summary.counted',1)->assertJsonPath('records.total',1)->assertJsonPath('records.data.0.revision',2);
        $this->getJson('/api/v1/inventory-audits/seller/search?audit_id='.$id.'&scope_id='.$scope,$seller)->assertNotFound();
        $this->postJson('/api/v1/inventory-audits/seller/records',$payload,$seller)->assertNotFound();
    }

    public function test_fractional_counts_are_rejected_for_integer_stock_schema():void {
        $id=$this->open($this->admin());$seller=$this->seller();
        $scope=$this->getJson('/api/v1/inventory-audits/seller/search?audit_id='.$id.'&q=10000001',$seller)->assertOk()->json('data.0.id');
        $this->postJson('/api/v1/inventory-audits/seller/records',['audit_id'=>$id,'scope_id'=>$scope,'observed_quantity'=>12,'observed_price'=>100,'quantity_correct'=>false,'actual_quantity'=>10.25,'price_correct'=>true],$seller)->assertUnprocessable();
        $this->assertEquals(12,$this->stock->fresh()->quantity);
        $this->assertDatabaseMissing('inventory_audit_records',['audit_id'=>$id,'scope_id'=>$scope]);
    }
    public function test_seller_cannot_count_before_activation_or_use_another_sellers_pin():void {
        $seller=$this->seller();
        $this->getJson('/api/v1/inventory-audits/seller/session',$seller)->assertNotFound();
        $this->postJson('/api/v1/inventory-audits/seller/authorize',['store_id'=>$this->store->id,'seller_id'=>$this->seller->id,'pin'=>'1111'])->assertForbidden();
        $this->getJson('/api/v1/inventory-audits/admin/sessions',$seller)->assertForbidden();
        $admin=$this->admin();$id=$this->open($admin);
        $this->postJson('/api/v1/inventory-audits/admin/sessions',['name'=>'Duplicate','store_id'=>$this->store->id,'inventory_id'=>$this->warehouse->id,'seller_id'=>$this->seller->id],$admin)->assertStatus(409);
        $this->postJson('/api/v1/inventory-audits/admin/sessions/'.$id.'/cancel',['reason'=>'No se requiere conteo'],$admin)->assertOk();
        $this->assertEquals(12,$this->stock->fresh()->quantity);
    }
}
