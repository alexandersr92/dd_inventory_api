<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Inventory;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductLocationPrice;
use App\Models\Store;
use App\Models\WholesalePriceRule;
use App\Models\WholesaleTier;
use App\Services\ProductPricingService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationWholesalePricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_price_and_cost_are_resolved_for_store_and_inventory(): void
    {
        $org=Organization::factory()->create(['status'=>'active','is_lifetime'=>true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $store=Store::factory()->create(['organization_id'=>$org->id]);
        $inventory=Inventory::factory()->create(['organization_id'=>$org->id,'store_id'=>$store->id]);
        $product=Product::factory()->create(['organization_id'=>$org->id,'price'=>100,'cost'=>60]);
        ProductLocationPrice::create(['organization_id'=>$org->id,'product_id'=>$product->id,'scope'=>'store','location_key'=>$store->id.'|-','store_id'=>$store->id,'inventory_id'=>null,'price'=>110,'cost'=>null]);
        ProductLocationPrice::create(['organization_id'=>$org->id,'product_id'=>$product->id,'scope'=>'store_inventory','location_key'=>$store->id.'|'.$inventory->id,'store_id'=>$store->id,'inventory_id'=>$inventory->id,'price'=>null,'cost'=>70]);

        $line=app(ProductPricingService::class)->apply([['product_id'=>$product->id,'quantity'=>1,'inventory_id'=>$inventory->id]],$org->id,null,null,$inventory->id,$store->id)[0];
        $this->assertSame(110.0,$line['price']);
        $this->assertEquals(70.0,$line['cost']);
        $this->assertSame('store',$line['pricing_snapshot']['price_source']);
        $this->assertSame('store_inventory',$line['pricing_snapshot']['cost_source']);
    }

    public function test_wholesale_tier_fixed_and_percent_rules_only_apply_to_registered_client(): void
    {
        $org=Organization::factory()->create(['status'=>'active','is_lifetime'=>true]);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $product=Product::factory()->create(['organization_id'=>$org->id,'price'=>200,'cost'=>100]);
        $tier=WholesaleTier::create(['organization_id'=>$org->id,'name'=>'A','code'=>'A','is_active'=>true]);
        $client=Client::factory()->create(['organization_id'=>$org->id,'wholesale_tier_id'=>$tier->id]);
        WholesalePriceRule::create(['organization_id'=>$org->id,'wholesale_tier_id'=>$tier->id,'product_id'=>$product->id,'type'=>'percentage','value'=>10,'scope'=>'global','location_key'=>'-|-']);
        $service=app(ProductPricingService::class);
        $walkIn=$service->apply([['product_id'=>$product->id,'quantity'=>1,'price_tier'=>'wholesale']],$org->id,null)[0];
        $wholesale=$service->apply([['product_id'=>$product->id,'quantity'=>1,'price_tier'=>'wholesale']],$org->id,$client->id)[0];
        $this->assertSame('retail',$walkIn['price_tier']);
        $this->assertSame(200.0,$walkIn['price']);
        $this->assertSame('wholesale',$wholesale['price_tier']);
        $this->assertSame(180.0,$wholesale['price']);
        $this->assertSame($tier->id,$wholesale['wholesale_tier_id']);
    }

    public function test_legacy_wholesale_price_is_visible_and_editable_in_price_grid(): void
    {
        $org=Organization::factory()->create(['status'=>'active','is_lifetime'=>true]);
        $owner=\App\Models\User::factory()->create(['organization_id'=>$org->id]);
        $org->update(['owner_id'=>$owner->id]);
        $this->setupTenantUser($owner,$org);
        TenantManager::setTenant($org);
        \App\Models\Setting::create(['organization_id'=>$org->id,'type'=>'global','key'=>'enable_advanced_pricing','value'=>'true','options'=>[]]);
        $this->actingAs($owner,'sanctum');
        $product=Product::factory()->create(['organization_id'=>$org->id,'price'=>100,'wholesale_price'=>80]);
        $this->getJson('/api/v1/prices?search='.$product->sku)->assertOk()->assertJsonPath('data.0.wholesale_price','80.00');
        $this->putJson('/api/v1/prices/'.$product->id.'/location',['scope'=>'global','wholesale_price'=>75])->assertOk();
        $this->assertEquals(75,(float)$product->fresh()->wholesale_price);
        $this->putJson('/api/v1/prices/'.$product->id.'/location',['scope'=>'global','wholesale_price'=>null])->assertOk();
        $this->assertNull($product->fresh()->wholesale_price);
    }
}
