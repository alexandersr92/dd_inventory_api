<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\Credit;
use App\Models\CreditDetail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Inventory;
use App\Models\OperatingExpense;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperatingExpenseApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Organization $org;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner=User::factory()->create();
        $this->org=Organization::factory()->create(['owner_id'=>$this->owner->id,'tenancy_type'=>'shared']);
        $this->owner->update(['organization_id'=>$this->org->id]);
        TenantManager::setTenant($this->org);
        $this->store=Store::factory()->create(['organization_id'=>$this->org->id]);
        $this->actingAs($this->owner);
    }

    private function payload(array $overrides=[]): array
    {
        return array_merge(['description'=>'Renta oficina','document_date'=>'2026-12-10','subtotal'=>300,'tax'=>0,'total'=>300,'currency'=>'NIO'],$overrides);
    }

    public function test_expense_partial_payment_final_payment_and_category_history(): void
    {
        $category=ExpenseCategory::create(['organization_id'=>$this->org->id,'name'=>'Renta','is_active'=>true]);
        $created=$this->postJson('/api/v1/expenses',$this->payload(['category_id'=>$category->id,'store_id'=>$this->store->id]))->assertCreated()->assertJsonPath('status','pending')->json();
        $this->postJson('/api/v1/expenses/'.$created['id'].'/payments',['amount'=>100,'payment_date'=>'2026-12-11','method'=>'transfer'])->assertCreated()->assertJsonPath('expense.status','partial')->assertJsonPath('expense.paid_amount','100.00');
        $this->postJson('/api/v1/expenses/'.$created['id'].'/payments',['amount'=>200,'payment_date'=>'2026-12-12','method'=>'cash'])->assertCreated()->assertJsonPath('expense.status','paid');
        $this->postJson('/api/v1/expenses/'.$created['id'].'/payments',['amount'=>1,'payment_date'=>'2026-12-13','method'=>'cash'])->assertUnprocessable();
        $this->deleteJson('/api/v1/expense-categories/'.$category->id)->assertOk();
        $this->assertDatabaseHas('expense_categories',['id'=>$category->id,'is_active'=>0]);
        $this->assertDatabaseHas('operating_expenses',['id'=>$created['id'],'category_id'=>$category->id,'status'=>'paid']);
        $this->assertDatabaseCount('operating_expense_audits',3);
    }

    public function test_cancel_is_reversible_and_store_scope_is_tenant_checked(): void
    {
        TenantManager::clear();
        $otherOrg=Organization::factory()->create(); $otherStore=Store::factory()->create(['organization_id'=>$otherOrg->id]);
        TenantManager::setTenant($this->org);
        $this->postJson('/api/v1/expenses',$this->payload(['store_id'=>$otherStore->id]))->assertUnprocessable();
        $expense=$this->postJson('/api/v1/expenses',$this->payload(['store_id'=>$this->store->id]))->assertCreated()->json();
        $this->postJson('/api/v1/expenses/'.$expense['id'].'/cancel')->assertOk()->assertJsonPath('status','cancelled');
        $this->postJson('/api/v1/expenses/'.$expense['id'].'/payments',['amount'=>10,'payment_date'=>'2026-12-11','method'=>'cash'])->assertUnprocessable();
    }

    public function test_financial_report_separates_profit_and_cash_flow(): void
    {
        $inventory=Inventory::factory()->create(['organization_id'=>$this->org->id,'store_id'=>$this->store->id]);
        $product=Product::factory()->create(['organization_id'=>$this->org->id,'price'=>1000,'cost'=>600]);
        $invoice=Invoice::create(['id'=>(string)Str::uuid(),'user_id'=>$this->owner->id,'organization_id'=>$this->org->id,'store_id'=>$this->store->id,'invoice_number'=>'EXP-RPT-1','invoice_date'=>'2026-12-10','client_name'=>'Walk-in','total'=>2000,'discount'=>0,'tax'=>0,'grand_total'=>2000,'paid_in_nio'=>1500,'paid_in_usd'=>0,'exchange_rate'=>36.5,'invoice_status'=>'credit','invoice_type'=>'credit']);
        InvoiceDetail::create(['invoice_id'=>$invoice->id,'product_id'=>$product->id,'inventory_id'=>$inventory->id,'quantity'=>2,'price'=>1000,'cost'=>600,'total'=>2000,'discount'=>0,'tax'=>0,'grand_total'=>2000]);
        $expense=OperatingExpense::create(['organization_id'=>$this->org->id,'store_id'=>$this->store->id,'user_id'=>$this->owner->id,'description'=>'Delivery','document_date'=>'2026-12-10','subtotal'=>300,'tax'=>0,'total'=>300,'paid_amount'=>200,'status'=>'partial','currency'=>'NIO']);
        \App\Models\OperatingExpensePayment::create(['organization_id'=>$this->org->id,'expense_id'=>$expense->id,'amount'=>200,'payment_date'=>'2026-12-15','method'=>'cash','user_id'=>$this->owner->id]);
        $prior=OperatingExpense::create(['organization_id'=>$this->org->id,'store_id'=>$this->store->id,'user_id'=>$this->owner->id,'description'=>'Renta anterior','document_date'=>'2026-11-15','subtotal'=>50,'tax'=>0,'total'=>50,'paid_amount'=>50,'status'=>'paid','currency'=>'NIO']);
        \App\Models\OperatingExpensePayment::create(['organization_id'=>$this->org->id,'expense_id'=>$prior->id,'amount'=>50,'payment_date'=>'2026-12-16','method'=>'cash','user_id'=>$this->owner->id]);
        $client=Client::factory()->create(['organization_id'=>$this->org->id]);
        Credit::create(['user_id'=>$this->owner->id,'organization_id'=>$this->org->id,'store_id'=>$this->store->id,'client_id'=>$client->id,'invoice_id'=>$invoice->id,'total'=>2000,'debt'=>300,'credit_status'=>'active']);
        $creditId=Credit::where('invoice_id',$invoice->id)->firstOrFail()->id;
        CreditDetail::create(['credit_id'=>$creditId,'amount'=>1500,'date'=>'2026-12-10','payment_method'=>'CASH']);
        CreditDetail::create(['credit_id'=>$creditId,'amount'=>200,'date'=>'2026-12-20','payment_method'=>'CASH']);
        $this->getJson('/api/v1/financial-reports?date_from=2026-12-01&date_to=2026-12-31&store_id='.$this->store->id)
            ->assertOk()->assertJsonPath('sales_gross',2000)->assertJsonPath('net_sales',2000)->assertJsonPath('cogs',1200)->assertJsonPath('gross_profit',800)->assertJsonPath('expenses',300)->assertJsonPath('operating_result',500)->assertJsonPath('cash_collected',1700)->assertJsonPath('cash_expenses',250)->assertJsonPath('net_cash',1450)->assertJsonPath('credit_outstanding',300);
    }

    public function test_shared_expense_allocation_is_counted_only_for_selected_store(): void
    {
        $otherStore=Store::factory()->create(['organization_id'=>$this->org->id]);
        $expense=$this->postJson('/api/v1/expenses',$this->payload(['store_id'=>null,'total'=>300,'allocations'=>[['store_id'=>$this->store->id,'amount'=>120],['store_id'=>$otherStore->id,'amount'=>180]]]))->assertCreated()->json();
        $this->assertNull($expense['store_id']);
        $this->postJson('/api/v1/expenses/'.$expense['id'].'/payments',['amount'=>300,'payment_date'=>'2026-12-16','method'=>'transfer'])->assertCreated();
        $report=$this->getJson('/api/v1/financial-reports?date_from=2026-12-01&date_to=2026-12-31&store_id='.$this->store->id)->assertOk();
        $this->assertSame(120.0,(float)$report->json('expenses'));
        $this->assertSame(120.0,(float)$report->json('cash_expenses'));
    }

    public function test_non_owner_without_financial_permissions_cannot_read_report(): void
    {
        $user=User::factory()->create(['organization_id'=>$this->org->id]);
        $this->actingAs($user)->getJson('/api/v1/financial-reports?date_from=2026-12-01&date_to=2026-12-31')->assertForbidden();
    }

    public function test_restricted_staff_cannot_read_update_pay_or_cancel_other_store_expenses(): void
    {
        $other=Store::factory()->create(['organization_id'=>$this->org->id]);
        $expense=$this->postJson('/api/v1/expenses',$this->payload(['store_id'=>$other->id]))->assertCreated()->json();
        $staff=User::factory()->create(['organization_id'=>$this->org->id]);
        $staff->stores()->attach($this->store->id);
        \App\Models\Permission::firstOrCreate(['name'=>'store.index','guard_name'=>'web'],['display_name'=>'Ver tiendas']);
        foreach(['expense.index','expense.update','expense.payment','expense.cancel'] as $name) {
            $permission=\App\Models\Permission::firstOrCreate(['name'=>$name,'guard_name'=>'web'],['uuid'=>(string)Str::uuid(),'display_name'=>$name]);
            $staff->givePermissionTo($permission);
        }
        $this->actingAs($staff);
        $path='/api/v1/expenses/'.$expense['id'];
        $this->getJson($path)->assertNotFound();
        $this->putJson($path,['description'=>'Unauthorized'])->assertNotFound();
        $this->postJson($path.'/payments',['amount'=>10,'payment_date'=>'2026-12-11','method'=>'cash'])->assertNotFound();
        $this->postJson($path.'/cancel')->assertNotFound();
        $this->assertDatabaseHas('operating_expenses',['id'=>$expense['id'],'status'=>'pending','paid_amount'=>0,'description'=>'Renta oficina']);
    }

    public function test_cash_expense_preserves_sales_in_expected_cash(): void
    {
        $session=\App\Models\CashSession::create(['organization_id'=>$this->org->id,'store_id'=>$this->store->id,'user_id'=>$this->owner->id,'opening_balance'=>100,'status'=>'open','opened_at'=>now()]);
        Invoice::create(['id'=>(string)Str::uuid(),'organization_id'=>$this->org->id,'store_id'=>$this->store->id,'user_id'=>$this->owner->id,'cash_session_id'=>$session->id,'invoice_number'=>'EXP-CASH-1','invoice_date'=>'2026-12-10','client_name'=>'Cliente','total'=>120,'discount'=>0,'tax'=>0,'grand_total'=>120,'paid_in_nio'=>150,'paid_in_usd'=>0,'exchange_rate'=>36.5,'payment_metadata'=>['change_nio'=>30],'invoice_status'=>'completed','invoice_type'=>'cash','payment_method'=>'CASH']);
        $expense=$this->postJson('/api/v1/expenses',$this->payload(['store_id'=>$this->store->id]))->assertCreated()->json();
        $this->postJson('/api/v1/expenses/'.$expense['id'].'/payments',['amount'=>50,'payment_date'=>'2026-12-11','method'=>'cash','cash_session_id'=>$session->id])->assertCreated();
        $this->assertEquals(170.0,(float)$session->fresh()->expected_balance);
    }
}
