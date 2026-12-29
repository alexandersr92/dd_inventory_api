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

    public function test_wholesale_price_is_only_used_for_a_registered_client_and_is_explicit(): void
    {
        $org = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($org);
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
}
