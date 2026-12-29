<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\InventoryDetail;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Seller;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvoiceReplacementTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;
    private User $owner;
    private Store $store;
    private Inventory $inventory;
    private Product $product;
    private InventoryDetail $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create(['status' => 'active', 'is_lifetime' => true]);
        TenantManager::setTenant($this->organization);
        $this->owner = User::factory()->create(['organization_id' => $this->organization->id]);
        $this->setupTenantUser($this->owner, $this->organization);
        $this->store = Store::factory()->create(['organization_id' => $this->organization->id, 'invoice_prefix' => 'REP', 'invoice_number' => 10]);
        $this->owner->stores()->attach($this->store->id);
        $this->inventory = Inventory::factory()->create(['organization_id' => $this->organization->id, 'store_id' => $this->store->id]);
        $this->product = Product::factory()->create(['organization_id' => $this->organization->id, 'price' => 100, 'cost' => 50]);
        $this->stock = InventoryDetail::factory()->create(['product_id' => $this->product->id, 'inventory_id' => $this->inventory->id, 'quantity' => 20]);
        Sanctum::actingAs($this->owner);
    }

    private function payload(int $quantity, ?Store $store = null, ?Inventory $inventory = null): array
    {
        return [
            'store_id' => ($store ?? $this->store)->id,
            'invoice_date' => now()->toDateString(),
            'payment_date' => now()->toDateString(),
            'client_name' => 'Cliente Prueba',
            'payment_method' => 'CASH',
            'total' => $quantity,
            'discount' => 0,
            'tax' => 0,
            'grand_total' => $quantity * 100,
            'products' => [[
                'product_id' => $this->product->id,
                'inventory_id' => ($inventory ?? $this->inventory)->id,
                'quantity' => $quantity,
                'price' => 100,
                'total' => $quantity * 100,
                'grand_total' => $quantity * 100,
            ]],
        ];
    }

    private function issueInvoice(int $quantity): string
    {
        return $this->postJson('/api/v1/invoices', $this->payload($quantity))->assertCreated()->json('data.id');
    }

    public function test_replacing_a_cash_invoice_preserves_history_and_corrects_stock_once(): void
    {
        $oldId = $this->issueInvoice(2);
        $old = Invoice::findOrFail($oldId);
        $this->assertEquals(18, $this->stock->fresh()->quantity);

        $response = $this->postJson("/api/v1/invoices/{$oldId}/replace", $this->payload(3))->assertOk();
        $newId = $response->json('invoice.id');
        $new = Invoice::findOrFail($newId);
        $old->refresh();
        $this->assertSame('canceled', $old->invoice_status);
        $this->assertSame('completed', $new->invoice_status);
        $this->assertSame($newId, $old->replaced_by_invoice_id);
        $this->assertSame($oldId, $new->replaces_invoice_id);
        $this->assertNotSame($old->invoice_number, $new->invoice_number);
        $this->assertEquals(17, $this->stock->fresh()->quantity);
        $this->assertEquals(1, InventoryMovement::where('reference_id', $oldId)->where('type', 'sale_cancel')->count());
        $this->assertEquals(12, $this->store->fresh()->invoice_number);

        $this->postJson("/api/v1/invoices/{$oldId}/replace", $this->payload(4))->assertStatus(400);
        $this->assertEquals(17, $this->stock->fresh()->quantity);
        $this->assertEquals(1, InventoryMovement::where('reference_id', $oldId)->where('type', 'sale_cancel')->count());
    }

    public function test_failed_replacement_rolls_back_original_invoice_and_inventory(): void
    {
        Setting::create([
            'organization_id' => $this->organization->id,
            'type' => 'global', 'key' => 'allow_no_stock_sales', 'value' => 'false', 'options' => '[]',
        ]);
        $oldId = $this->issueInvoice(2);
        $failed = $this->postJson("/api/v1/invoices/{$oldId}/replace", $this->payload(30));
        // Verify transactional rollback independently of how the rejection is surfaced.
        $this->assertTrue($failed->isClientError() || $failed->isServerError());
        $this->assertDatabaseHas('invoices', ['id' => $oldId, 'invoice_status' => 'completed', 'replaced_by_invoice_id' => null]);
        $this->assertEquals(18, $this->stock->fresh()->quantity);
        $this->assertEquals(0, InventoryMovement::where('reference_id', $oldId)->where('type', 'sale_cancel')->count());
        $this->assertEquals(11, $this->store->fresh()->invoice_number);
    }

    public function test_seller_cannot_replace_invoice_from_unauthorized_store_in_same_organization(): void
    {
        $oldId = $this->issueInvoice(2);
        $otherStore = Store::factory()->create(['organization_id' => $this->organization->id]);
        $otherInventory = Inventory::factory()->create(['organization_id' => $this->organization->id, 'store_id' => $otherStore->id]);
        $otherStock = InventoryDetail::factory()->create(['product_id' => $this->product->id, 'inventory_id' => $otherInventory->id, 'quantity' => 20]);
        $seller = Seller::factory()->create(['organization_id' => $this->organization->id]);
        $restricted = User::factory()->create(['organization_id' => $this->organization->id, 'seller_id' => $seller->id]);
        $restricted->assignRole('Seller');
        $restricted->stores()->attach($otherStore->id);
        $this->assertSame([$otherStore->id], $restricted->allowedStoreIds());
        $this->assertTrue($restricted->hasPermissionTo('invoice.store'));
        Sanctum::actingAs($restricted);

        $payload = $this->payload(3, $otherStore, $otherInventory);
        $payload['seller_id'] = $seller->id;
        $this->postJson("/api/v1/invoices/{$oldId}/replace", $payload)->assertForbidden();
        $this->assertDatabaseHas('invoices', ['id' => $oldId, 'invoice_status' => 'completed', 'replaced_by_invoice_id' => null]);
        $this->assertEquals(18, $this->stock->fresh()->quantity);
        $this->assertEquals(20, $otherStock->fresh()->quantity);
    }

    public function test_seller_cannot_move_an_authorized_invoice_to_an_unauthorized_store(): void
    {
        $oldId = $this->issueInvoice(2);
        $otherStore = Store::factory()->create(['organization_id' => $this->organization->id]);
        $otherInventory = Inventory::factory()->create(['organization_id' => $this->organization->id, 'store_id' => $otherStore->id]);
        $otherStock = InventoryDetail::factory()->create(['product_id' => $this->product->id, 'inventory_id' => $otherInventory->id, 'quantity' => 20]);
        $seller = Seller::factory()->create(['organization_id' => $this->organization->id]);
        $restricted = User::factory()->create(['organization_id' => $this->organization->id, 'seller_id' => $seller->id]);
        $restricted->assignRole('Seller');
        $restricted->stores()->attach($this->store->id);
        Sanctum::actingAs($restricted);

        $payload = $this->payload(3, $otherStore, $otherInventory);
        $payload['seller_id'] = $seller->id;
        $this->postJson("/api/v1/invoices/{$oldId}/replace", $payload)->assertForbidden();
        $this->assertDatabaseHas('invoices', ['id' => $oldId, 'invoice_status' => 'completed', 'replaced_by_invoice_id' => null]);
        $this->assertEquals(18, $this->stock->fresh()->quantity);
        $this->assertEquals(20, $otherStock->fresh()->quantity);
    }

}
