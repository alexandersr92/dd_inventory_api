<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductLocationPrice;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkProductPriceManagementTest extends TestCase
{
    use RefreshDatabase;

    private function setupOwner(): array
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $org->id]);
        $this->setupTenantUser($user, $org);
        $this->actingAs($user, 'sanctum');
        return [$org, $user];
    }

    private function input(Product $product, array $extra = []): array
    {
        return array_merge([
            'scope' => 'global', 'product_ids' => [$product->id], 'field' => 'price',
            'operation' => 'set', 'value' => 110, 'overwrite_local' => false,
        ], $extra);
    }

    private function previewAndApply(array $input): void
    {
        $preview = $this->postJson('/api/v1/prices/bulk/preview', $input)->assertOk()
            ->assertJsonPath('data.affected_count', 1);
        $input['preview_token'] = $preview->json('data.preview_token');
        $this->postJson('/api/v1/prices/bulk/apply', $input)->assertOk()->assertJsonPath('data.updated_count', 1);
    }

    public function test_bulk_global_change_preserves_local_override_by_default_and_overwrites_only_after_explicit_preview(): void
    {
        [$org, $user] = $this->setupOwner();
        $product = Product::factory()->create(['organization_id' => $org->id, 'price' => 100]);
        $store = Store::factory()->create(['organization_id' => $org->id]);
        $inventory = Inventory::factory()->create(['organization_id' => $org->id, 'store_id' => $store->id]);
        (new ProductLocationPrice())->forceFill([
            'organization_id' => $org->id, 'product_id' => $product->id, 'scope' => 'store_inventory',
            'store_id' => $store->id, 'inventory_id' => $inventory->id,
            'location_key' => $store->id.'|'.$inventory->id, 'price' => 120, 'cost' => null, 'updated_by' => $user->id,
        ])->save();

        $this->previewAndApply($this->input($product));
        $this->assertSame(110.0, (float) $product->fresh()->price);
        $this->assertSame(120.0, (float) ProductLocationPrice::first()->price);

        $this->previewAndApply($this->input($product, ['overwrite_local' => true]));
        $this->assertSame(110.0, (float) ProductLocationPrice::first()->fresh()->price);
    }

    public function test_bulk_apply_rejects_stale_preview_without_changing_another_tenant_product(): void
    {
        [$org] = $this->setupOwner();
        $product = Product::factory()->create(['organization_id' => $org->id, 'price' => 100]);
        $preview = $this->postJson('/api/v1/prices/bulk/preview', $this->input($product))->assertOk();
        $token = $preview->json('data.preview_token');
        $product->update(['price' => 105]);
        $this->postJson('/api/v1/prices/bulk/apply', [
            'scope' => 'global', 'product_ids' => [$product->id], 'field' => 'price', 'operation' => 'set', 'value' => 110,
            'overwrite_local' => false, 'preview_token' => $token,
        ])->assertStatus(409);
        $this->assertSame(105.0, (float) $product->fresh()->price);
    }

    public function test_bulk_preview_is_tenant_scoped_and_refuses_unmatched_product_ids(): void
    {
        [$org] = $this->setupOwner();
        $foreignOrg = Organization::factory()->create();
        $foreign = Product::factory()->create(['organization_id' => $foreignOrg->id, 'price' => 900]);
        $this->postJson('/api/v1/prices/bulk/preview', $this->input($foreign))->assertStatus(422);
        $this->assertSame(900.0, (float) $foreign->fresh()->price);
    }
}
