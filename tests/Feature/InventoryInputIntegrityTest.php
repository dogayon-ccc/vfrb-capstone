<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Oversized, over-precise and duplicate inventory writes must fail cleanly (422) and leave nothing behind.
class InventoryInputIntegrityTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private int $materialId;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
        Sanctum::actingAs(User::findOrFail(1), ['*']);

        $this->materialId = DB::table('materials')->insertGetId([
            'material_code' => uniqid('TST-'), 'material_name' => 'Integrity Thread', 'category' => 'thread', 'unit' => 'cone',
            'quantity_in_stock' => 5, 'reorder_threshold' => 1, 'unit_cost' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ], 'material_id');
        $this->supplierId = DB::table('suppliers')->insertGetId(['supplier_name' => 'Integrity Supplier '.uniqid(), 'created_at' => now(), 'updated_at' => now()], 'supplier_id');
    }

    private function stock(): float
    {
        return (float) DB::table('materials')->where('material_id', $this->materialId)->value('quantity_in_stock');
    }

    public function test_oversized_or_over_precise_stock_in_is_a_422_and_changes_nothing(): void
    {
        foreach ([1000000000000, 1.005, 0, -3, 'abc'] as $bad) {
            $this->postJson("/api/admin/materials/{$this->materialId}/stock-in", ['quantity' => $bad, 'reason' => 'probe'])->assertStatus(422);
        }
        $this->assertSame(5.0, $this->stock());
        $this->assertSame(0, DB::table('inventory_logs')->where('material_id', $this->materialId)->count());

        $this->postJson("/api/admin/materials/{$this->materialId}/stock-in", ['quantity' => 2.5, 'reason' => 'ok'])->assertSuccessful();
        $this->assertSame(7.5, $this->stock());
    }

    public function test_oversized_reorder_threshold_and_unit_cost_are_refused(): void
    {
        $this->putJson("/api/admin/materials/{$this->materialId}", ['reorder_threshold' => 1000000000000, 'unit_cost' => 10])->assertStatus(422);
        $this->putJson("/api/admin/materials/{$this->materialId}", ['unit_cost' => 1.999])->assertStatus(422);
    }

    public function test_physical_count_rejects_oversized_and_negative_counts(): void
    {
        foreach ([1000000000000, -1, 2.555] as $bad) {
            $this->postJson('/api/admin/physical-counts', ['material_id' => $this->materialId, 'counted_qty' => $bad])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('physical_count_logs')->where('material_id', $this->materialId)->count());
    }

    public function test_purchase_order_total_is_exact_and_oversized_totals_are_refused(): void
    {
        $r = $this->postJson('/api/admin/purchase-orders', ['supplier_id' => $this->supplierId, 'items' => [
            ['material_id' => $this->materialId, 'qty' => 3, 'unit_cost' => 19.99],
            ['material_id' => $this->materialId, 'qty' => 0.5, 'unit_cost' => 0.01],
        ]])->assertCreated();
        $this->assertSame('59.98', number_format((float) $r->json('total_amount'), 2, '.', ''));
        $this->assertSame(2, DB::table('purchase_order_items')->where('po_id', $r->json('po_id'))->count());

        $before = DB::table('purchase_orders')->count();
        $this->postJson('/api/admin/purchase-orders', ['supplier_id' => $this->supplierId, 'items' => [
            ['material_id' => $this->materialId, 'qty' => 99999999.99, 'unit_cost' => 99999999.99],
        ]])->assertStatus(422);
        $this->postJson('/api/admin/purchase-orders', ['supplier_id' => $this->supplierId, 'items' => [
            ['material_id' => $this->materialId, 'qty' => 1.001, 'unit_cost' => 5],
        ]])->assertStatus(422);
        $this->assertSame($before, DB::table('purchase_orders')->count());
    }

    public function test_purchase_order_for_a_missing_material_is_refused_without_a_header(): void
    {
        $before = DB::table('purchase_orders')->count();
        DB::table('materials')->where('material_id', $this->materialId)->delete();
        $this->postJson('/api/admin/purchase-orders', ['supplier_id' => $this->supplierId, 'items' => [
            ['material_id' => $this->materialId, 'qty' => 1, 'unit_cost' => 1],
        ]])->assertStatus(422);
        $this->assertSame($before, DB::table('purchase_orders')->count());
    }
}
