<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Credit;
use App\Models\CreditDetail;
use App\Models\Module;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Anular un abono (pago de crédito) debe restaurar la deuda del crédito y dejar
 * el abono marcado como anulado (auditable), sin borrarlo. Antes no existía la
 * forma de anular un abono registrado por error.
 */
class VoidCreditPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantManager::clear();
    }

    private function makeOrgOwner(): array
    {
        $owner = User::factory()->create();
        $org = Organization::factory()->create([
            'tenancy_type' => 'shared',
            'owner_id' => $owner->id,
            'status' => 'active',
        ]);
        $owner->update(['organization_id' => $org->id]);
        $this->setupTenantUser($owner, $org);

        // Módulo de créditos activo (para pasar el middleware module:credits).
        $module = Module::firstOrCreate(['slug' => 'credits'], ['name' => 'Créditos']);
        $org->modules()->syncWithoutDetaching([$module->id => ['status' => 'active']]);

        return [$owner, $org];
    }

    private function withTenant(Organization $org, callable $fn)
    {
        TenantManager::setTenant($org);
        $result = $fn();
        TenantManager::clear();

        return $result;
    }

    private function makeCreditWithAbono(User $owner, Organization $org, float $total, float $debt, float $abono, string $status): array
    {
        return $this->withTenant($org, function () use ($owner, $org, $total, $debt, $abono, $status) {
            // El crédito cuelga de una factura; la factory arma sus dependencias.
            $invoice = \App\Models\Invoice::factory()->create(['invoice_status' => 'credit']);
            $credit = Credit::create([
                'user_id' => $owner->id,
                'organization_id' => $org->id,
                'store_id' => $invoice->store_id,
                'client_id' => $invoice->client_id,
                'invoice_id' => $invoice->id,
                'total' => $total,
                'debt' => $debt,
                'credit_status' => $status,
            ]);
            $detail = CreditDetail::create([
                'credit_id' => $credit->id,
                'amount' => $abono,
                'date' => now()->toDateString(),
                'payment_method' => 'CASH',
            ]);

            return [$credit, $detail];
        });
    }

    public function test_voiding_an_abono_restores_the_debt(): void
    {
        [$owner, $org] = $this->makeOrgOwner();
        // total 100, ya se abonaron 40 → debt 60.
        [$credit, $detail] = $this->makeCreditWithAbono($owner, $org, 100, 60, 40, 'active');

        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/credits/payment/{$detail->id}/void", ['reason' => 'error de digitación'])
            ->assertOk();

        $this->assertSame(100.0, (float) $credit->fresh()->debt);
        $this->assertNotNull($detail->fresh()->voided_at);
    }

    public function test_voiding_the_abono_of_a_paid_credit_reactivates_it(): void
    {
        [$owner, $org] = $this->makeOrgOwner();
        // Crédito saldado con un abono de 100 → al anular vuelve a deber.
        [$credit, $detail] = $this->makeCreditWithAbono($owner, $org, 100, 0, 100, 'paid');

        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/credits/payment/{$detail->id}/void")->assertOk();

        $fresh = $credit->fresh();
        $this->assertSame(100.0, (float) $fresh->debt);
        $this->assertSame('active', $fresh->credit_status);
    }

    public function test_cannot_void_the_same_abono_twice(): void
    {
        [$owner, $org] = $this->makeOrgOwner();
        [, $detail] = $this->makeCreditWithAbono($owner, $org, 100, 60, 40, 'active');

        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/credits/payment/{$detail->id}/void")->assertOk();
        $this->postJson("/api/v1/credits/payment/{$detail->id}/void")->assertStatus(409);
    }

    public function test_canceled_invoices_are_history_only_even_if_credit_status_is_stale(): void
    {
        [$owner, $org] = $this->makeOrgOwner();
        [$open] = $this->makeCreditWithAbono($owner, $org, 100, 60, 40, 'active');
        [$closed] = $this->makeCreditWithAbono($owner, $org, 100, 0, 100, 'paid');
        [$stale, $detail] = $this->makeCreditWithAbono($owner, $org, 100, 90, 10, 'active');
        [$canceled] = $this->makeCreditWithAbono($owner, $org, 100, 0, 10, 'canceled');
        foreach ([$closed, $stale, $canceled] as $credit) {
            $credit->update(['client_id' => $open->client_id]);
        }
        $stale->invoice->update(['invoice_status' => 'canceled']);
        Sanctum::actingAs($owner);

        $url = "/api/v1/credits-by-client/{$open->client_id}";
        $this->getJson($url)->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonFragment(['id' => $stale->id, 'status' => 'canceled', 'current_debt' => 0]);
        $this->getJson($url.'?show=active')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id);
        $this->getJson($url.'?store_id='.$open->store_id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id);
        $this->getJson('/api/v1/credits-by-client?credit_status=active&store_id='.$closed->store_id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'?show=paid')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $closed->id);
        $this->getJson('/api/v1/credits/search-active')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $open->id);
        $this->getJson('/api/v1/credits-by-client')->assertOk()->assertJsonFragment([
            'total_debt' => 60, 'total_paid' => 1, 'total_unpaid' => 1,
        ]);
        $this->getJson('/api/v1/credits-by-client?credit_status=active')->assertOk()->assertJsonPath('data.0.invoices_qty', 1);

        $this->postJson("/api/v1/credits/payment/{$detail->id}/void")->assertStatus(409);
        $this->assertNull($detail->fresh()->voided_at);
        foreach ([$canceled, $stale, $closed] as $invalid) {
            $this->postJson('/api/v1/credits/payment', [
                'credits_id' => [$open->id, $invalid->id], 'amount' => 10,
            ])->assertStatus(409);
        }
        $this->assertEquals(60, $open->fresh()->debt);
        $this->assertSame('canceled', $canceled->fresh()->credit_status);

        $report = new class extends \App\Services\Reports\CreditsReportStrategy {
            public function summary(string $org): array
            {
                return $this->fetchData($org, [])['resumen'];
            }
        };
        $this->assertEquals(['total_otorgado' => 200, 'total_deuda' => 60, 'total_recuperado' => 140], $report->summary($org->id));
    }

    public function test_payments_settle_only_the_invoices_covered_by_the_amount(): void
    {
        [$owner, $org] = $this->makeOrgOwner();
        [$first] = $this->makeCreditWithAbono($owner, $org, 100, 60, 40, 'active');
        [$second] = $this->makeCreditWithAbono($owner, $org, 100, 80, 20, 'active');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/credits/payment', [
            'credits_id' => json_encode([$first->id, $second->id]), 'amount' => 60.25,
        ])->assertOk()->assertJsonPath('0.status', 'paid')->assertJsonPath('1.status', 'active');
        $this->assertEquals(0, $first->fresh()->debt);
        $this->assertEquals(79.75, $second->fresh()->debt);
        $this->assertEquals(20.25, $second->creditDetails()->sum('amount'));
    }
}
