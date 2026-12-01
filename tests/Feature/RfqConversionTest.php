<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

class RfqConversionTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
    }

    private function rfqWithResponse(): array
    {
        $rfq = DB::table('rfq_requests')->insertGetId(['material_id' => (int) DB::table('materials')->value('material_id'), 'qty_needed' => 50,
            'status' => 'open', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()], 'rfq_id');
        $resp = DB::table('rfq_responses')->insertGetId(['rfq_id' => $rfq, 'supplier_id' => (int) DB::table('suppliers')->value('supplier_id'), 'unit_price' => 120,
            'qty_available' => 50, 'lead_time_days' => 5, 'responded_at' => now(), 'created_at' => now(), 'updated_at' => now()], 'response_id');

        return [$rfq, $resp];
    }

    public function test_one_rfq_becomes_one_purchase_order_even_if_converted_twice(): void
    {
        [$rfq, $resp] = $this->rfqWithResponse();
        Sanctum::actingAs(User::findOrFail(1), ['*']);
        $before = DB::table('purchase_orders')->count();

        $this->patchJson("/api/admin/rfq/{$rfq}/convert-po", ['response_id' => $resp])->assertStatus(201);
        $this->patchJson("/api/admin/rfq/{$rfq}/convert-po", ['response_id' => $resp])->assertStatus(409);

        $this->assertSame($before + 1, DB::table('purchase_orders')->count());
        $this->assertSame('closed', DB::table('rfq_requests')->where('rfq_id', $rfq)->value('status'));
    }

    public function test_a_closed_rfq_cannot_be_converted(): void
    {
        [$rfq, $resp] = $this->rfqWithResponse();
        DB::table('rfq_requests')->where('rfq_id', $rfq)->update(['status' => 'closed']);
        Sanctum::actingAs(User::findOrFail(1), ['*']);
        $before = DB::table('purchase_orders')->count();

        $this->patchJson("/api/admin/rfq/{$rfq}/convert-po", ['response_id' => $resp])->assertStatus(409);
        $this->assertSame($before, DB::table('purchase_orders')->count());
    }

    public function test_staff_cannot_convert_an_rfq(): void
    {
        [$rfq, $resp] = $this->rfqWithResponse();
        Sanctum::actingAs(User::findOrFail(4), ['*']);
        $this->patchJson("/api/admin/rfq/{$rfq}/convert-po", ['response_id' => $resp])->assertForbidden();
    }
}
