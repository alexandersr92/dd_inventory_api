<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use App\Models\Store;
use App\Models\Inventory;
use App\Models\InventoryDetail;
use Laravel\Sanctum\Sanctum;
use App\Services\ProductPricingService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromotionPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_advanced_pricing_is_opt_in_and_legacy_price_is_preserved(): void
    {
        $org=Organization::factory()->create(['status'=>'active','is_lifetime'=>true]);
        TenantManager::setTenant($org);
        $client=Client::factory()->create(['organization_id'=>$org->id]);
        $product=Product::factory()->create(['organization_id'=>$org->id,'price'=>485,'wholesale_price'=>300]);
        Promotion::create(['organization_id'=>$org->id,'name'=>'Oferta','type'=>'percentage','is_active'=>true,'priority'=>1,'value'=>10,'buy_product_id'=>$product->id]);
        $service=app(ProductPricingService::class);
        $item=['product_id'=>$product->id,'quantity'=>2,'price'=>550,'manual_price'=>false,'price_tier'=>'wholesale'];
        $this->assertFalse(ProductPricingService::enabled($org->id));
        $line=$service->apply([$item],$org->id,$client->id)[0];
        $this->assertSame(550.0,$line['price']);
        $this->assertSame('retail',$line['price_tier']);
        $this->assertSame(0.0,$line['discount']);
        $this->assertNull($line['promotion_id']);
        $setting=\App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'false','options'=>[]]);
        $this->assertFalse(ProductPricingService::enabled($org->id));
        $setting->update(['value'=>'true']);
        $this->assertTrue(ProductPricingService::enabled($org->id));
        $this->assertSame(300.0,$service->apply([$item],$org->id,$client->id)[0]['price']);
        $item['price_tier']='retail';$item['price']=485;
        $this->assertEquals(97,$service->apply([$item],$org->id,$client->id)[0]['discount']);
    }
    public function test_wholesale_price_is_only_used_for_a_registered_client_and_is_explicit(): void
    {
        $org = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $client = Client::factory()->create(['organization_id' => $org->id]);
        $product = Product::factory()->create(['organization_id' => $org->id, 'price' => 100, 'wholesale_price' => 80]);
        $service = app(ProductPricingService::class);

        $walkIn = $service->apply([['product_id' => $product->id, 'quantity' => 2, 'price_tier' => 'wholesale', 'price' => 100]], $org->id, null);
        $registered = $service->apply([['product_id' => $product->id, 'quantity' => 2, 'price_tier' => 'wholesale', 'price' => 100]], $org->id, $client->id);

        $this->assertSame('retail', $walkIn[0]['price_tier']);
        $this->assertSame(100.0, $walkIn[0]['price']);
        $this->assertSame('wholesale', $registered[0]['price_tier']);
        $this->assertSame(80.0, $registered[0]['price']);
    }

    public function test_percentage_and_fixed_promotions_are_capped_and_snapshot_the_rule(): void
    {
        $org = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $product = Product::factory()->create(['organization_id' => $org->id, 'price' => 100]);
        Promotion::create(['organization_id' => $org->id, 'name' => '10% off', 'type' => 'percentage', 'is_active' => true, 'priority' => 1, 'value' => 10, 'buy_product_id' => $product->id]);

        $result = app(ProductPricingService::class)->apply([['product_id' => $product->id, 'quantity' => 2, 'price' => 100]], $org->id, null);

        $this->assertSame(20.0, $result[0]['discount']);
        $this->assertSame(180.0, $result[0]['grand_total']);
        $this->assertSame('10% off', $result[0]['pricing_snapshot']['name']);
    }

    public function test_buy_x_get_y_returns_a_zero_price_stock_bearing_gift_line(): void
    {
        $org = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $buy = Product::factory()->create(['organization_id' => $org->id, 'price' => 100]);
        $gift = Product::factory()->create(['organization_id' => $org->id, 'price' => 50]);
        Promotion::create(['organization_id' => $org->id, 'name' => 'Compra 2 y recibe 1', 'type' => 'buy_x_get_y', 'is_active' => true, 'priority' => 1, 'buy_product_id' => $buy->id, 'buy_quantity' => 2, 'reward_product_id' => $gift->id, 'reward_quantity' => 1]);

        $inventory = Inventory::factory()->create(['organization_id' => $org->id]);
        $result = app(ProductPricingService::class)->apply([['product_id' => $buy->id, 'quantity' => 4, 'price' => 100, 'inventory_id' => $inventory->id]], $org->id, null);

        $this->assertCount(2, $result);
        $this->assertSame('gift', $result[1]['item_type']);
        $this->assertSame($gift->id, $result[1]['product_id']);
        $this->assertSame(2.0, $result[1]['quantity']);
        $this->assertSame(0, $result[1]['price']);
    }

    public function test_quote_issue_and_cancel_keep_gifts_stock_bearing(): void
    {
        $org = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $user = User::factory()->create(['organization_id' => $org->id]);
        $this->setupTenantUser($user, $org);
        $store = Store::factory()->create(['organization_id' => $org->id, 'invoice_number' => 100]);
        $user->stores()->attach($store->id);
        Sanctum::actingAs($user);
        $inventory = Inventory::factory()->create(['organization_id' => $org->id, 'store_id' => $store->id]);
        $buy = Product::factory()->create(['organization_id' => $org->id, 'price' => 100]);
        $gift = Product::factory()->create(['organization_id' => $org->id, 'price' => 50]);
        $buyStock = InventoryDetail::factory()->create(['inventory_id' => $inventory->id, 'product_id' => $buy->id, 'quantity' => 10, 'price' => 100]);
        $giftStock = InventoryDetail::factory()->create(['inventory_id' => $inventory->id, 'product_id' => $gift->id, 'quantity' => 10]);
        $promo = $this->postJson('/api/v1/promotions', ['name' => 'Compra 2 y recibe 1', 'type' => 'buy_x_get_y', 'buy_product_id' => $buy->id, 'buy_quantity' => 2, 'reward_product_id' => $gift->id, 'reward_quantity' => 1])->assertCreated()->json('data.id');
        $items = [['product_id' => $buy->id, 'inventory_id' => $inventory->id, 'quantity' => 2, 'price' => 100]];
        $this->postJson('/api/v1/invoices/quote', ['items' => $items])->assertOk()->assertJsonPath('data.items.1.item_type', 'gift')->assertJsonPath('data.items.1.promotion_id', $promo)->assertJsonPath('data.total', 200);
        $payload = ['store_id' => $store->id, 'inventory_id' => $inventory->id, 'invoice_date' => now()->toDateString(), 'client_name' => 'Consumidor Final', 'total' => 2, 'discount' => 0, 'tax' => 0, 'grand_total' => 200, 'pricing_expected_total' => 200, 'payment_method' => 'CASH', 'payment_date' => now()->toDateString(), 'products' => $items];
        $response = $this->postJson('/api/v1/invoices', $payload)->assertCreated()->assertJsonPath('data.invoice_details.1.item_type', 'gift')->assertJsonPath('data.invoice_details.1.promotion_id', $promo);
        $this->assertEquals(8, $buyStock->fresh()->quantity);
        $this->assertEquals(9, $giftStock->fresh()->quantity);
        $this->deleteJson('/api/v1/invoices/' . $response->json('data.id'))->assertOk();
        $this->assertEquals(10, $buyStock->fresh()->quantity);
        $this->assertEquals(10, $giftStock->fresh()->quantity);
    }

    public function test_manual_price_is_used_by_quote_and_invoice_without_changing_catalog(): void
    {
        $org = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $user = User::factory()->create(['organization_id' => $org->id]);
        $this->setupTenantUser($user, $org);
        $store = Store::factory()->create(['organization_id' => $org->id, 'invoice_number' => 100]);
        $user->stores()->attach($store->id);
        Sanctum::actingAs($user);
        $inventory = Inventory::factory()->create(['organization_id' => $org->id, 'store_id' => $store->id]);
        $product = Product::factory()->create(['organization_id' => $org->id, 'price' => 485, 'cost' => 200, 'wholesale_price'=>400]);
        $stock = InventoryDetail::factory()->create(['inventory_id' => $inventory->id, 'product_id' => $product->id, 'quantity' => 10, 'price' => 485]);
        $line = ['product_id'=>$product->id,'inventory_id'=>$inventory->id,'quantity'=>1,'price'=>550,'price_tier'=>'retail'];
        $quote = ['store_id'=>$store->id,'items'=>[$line]];
        // The already deployed POS does not yet send manual_price.
        $this->postJson('/api/v1/invoices/quote',$quote)->assertOk()->assertJsonPath('data.total',550)->assertJsonPath('data.items.0.price_source','manual');
        $payload=['store_id'=>$store->id,'inventory_id'=>$inventory->id,'invoice_date'=>now()->toDateString(),'client_name'=>'Consumidor Final','total'=>1,'discount'=>0,'tax'=>0,'grand_total'=>550,'pricing_expected_total'=>550,'payment_method'=>'CASH','payment_date'=>now()->toDateString(),'products'=>[$line]];
        $issued=$this->postJson('/api/v1/invoices',$payload)->assertCreated();
        $this->assertEquals(550,(float)$issued->json('data.grand_total'));
        $this->assertEquals(550,(float)$issued->json('data.invoice_details.0.price'));
        $issued->assertJsonPath('data.invoice_details.0.pricing_snapshot.price_source','manual');
        $this->assertEquals(485,(float)$product->fresh()->price);
        $this->assertEquals(485,(float)$stock->fresh()->price);
        $this->assertEquals(9,(float)$stock->fresh()->quantity);

        // New POS clients explicitly request location pricing when untouched;
        // a manual line takes precedence over automatic discounts.
        Promotion::create(['organization_id'=>$org->id,'name'=>'10%','type'=>'percentage','is_active'=>true,'priority'=>1,'value'=>10,'buy_product_id'=>$product->id]);
        $line['manual_price']=false;
        $this->postJson('/api/v1/invoices/quote',['store_id'=>$store->id,'items'=>[$line]])->assertOk()->assertJsonPath('data.total',436.5)->assertJsonPath('data.items.0.price_source','legacy_inventory');
        $line['manual_price']=true;
        $this->postJson('/api/v1/invoices/quote',['store_id'=>$store->id,'items'=>[$line]])->assertOk()->assertJsonPath('data.total',550)->assertJsonPath('data.items.0.promotion_id',null);
        $line['price']=0;
        $this->postJson('/api/v1/invoices/quote',['store_id'=>$store->id,'items'=>[$line]])->assertOk()->assertJsonPath('data.total',0);
        $line['price']=-1;
        $this->postJson('/api/v1/invoices/quote',['store_id'=>$store->id,'items'=>[$line]])->assertUnprocessable();
    }

    public function test_manual_snapshot_reuses_price_but_nonmanual_location_and_wholesale_remain_authoritative(): void
    {
        $org=Organization::factory()->create(['status'=>'active','is_lifetime'=>true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $product=Product::factory()->create(['organization_id'=>$org->id,'price'=>485,'wholesale_price'=>400]);
        $client=Client::factory()->create(['organization_id'=>$org->id]);
        $base=['product_id'=>$product->id,'quantity'=>2,'price'=>550];
        $service=app(ProductPricingService::class);
        $manual=$service->apply([$base+['manual_price'=>true]],$org->id,null)[0];
        $this->assertSame(1100.0,$manual['grand_total']);
        unset($manual['manual_price']);
        $product->update(['price'=>600]);
        $this->assertSame(550.0,$service->apply([$manual],$org->id,null)[0]['price']);
        $this->assertSame(600.0,$service->apply([$base+['manual_price'=>false]],$org->id,null)[0]['price']);
        $this->assertSame(400.0,$service->apply([$base+['price_tier'=>'wholesale','manual_price'=>false]],$org->id,$client->id)[0]['price']);
        $this->assertSame(600.0,$service->apply([$base+['price_tier'=>'wholesale','manual_price'=>false]],$org->id,null)[0]['price']);
    }
}
