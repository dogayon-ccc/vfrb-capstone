<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProductionStageService;
use App\Support\UploadDisk;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// A stage may pass completed pieces to the next stage before the whole order is finished, but a stage can
// never record more pieces than the stage before it has released. Real service and test database.
class PartialHandoffTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        foreach (['qc_checklists', 'order_production_tracking', 'daily_output_logs', 'material_recommendations', 'measurements'] as $t) {
            DB::table($t)->where('order_id', 1)->delete();
        }
        DB::table('orders')->where('order_id', 1)->update(['status' => 'pattern', 'quantity_ordered' => 100, 'qc_required' => 1,
            'down_payment_received_at' => now(), 'down_payment_amount' => 100]);
        $this->actingAs(User::find(1), 'sanctum');
    }

    private function log(string $stage, int $n)
    {
        return $this->postJson('/api/admin/output-logs', ['order_id' => 1, 'stage' => $stage, 'log_date' => now()->toDateString(), 'qty_m' => $n]);
    }

    private function done(string $stage): int
    {
        return (int) (DB::table('order_production_tracking')->where(['order_id' => 1, 'stage' => $stage])->value('qty_completed') ?? 0);
    }

    private function orderStatus(): string
    {
        return DB::table('orders')->where('order_id', 1)->value('status');
    }

    private function stageRow(string $stage): array
    {
        $r = $this->getJson('/api/admin/orders/1/production')->assertOk()->json('stages');

        return collect($r)->firstWhere('stage', $stage);
    }

    public function test_a_downstream_stage_can_start_on_pieces_the_upstream_stage_has_released(): void
    {
        $this->log('pattern', 40)->assertCreated();
        $this->log('segregation', 30)->assertCreated();

        $this->assertSame(30, $this->done('segregation'));
        $this->assertSame('pattern', $this->orderStatus());
    }

    public function test_a_downstream_stage_cannot_record_more_than_the_upstream_stage_released(): void
    {
        $this->log('pattern', 40)->assertCreated();
        $this->log('segregation', 30)->assertCreated();

        $r = $this->log('segregation', 11)->assertStatus(422);
        $this->assertStringContainsString('only take 10 more pieces released by Pattern', $r->json('message'));
        $this->assertSame(30, $this->done('segregation'));
        $this->assertSame(1, DB::table('daily_output_logs')->where(['order_id' => 1, 'stage' => 'segregation'])->count());

        $this->log('segregation', 10)->assertCreated();
        $this->assertSame(40, $this->done('segregation'));
    }

    public function test_a_stage_with_nothing_released_keeps_the_old_refusal(): void
    {
        $this->log('cutting', 5)->assertStatus(422)->assertJson(['message' => "Order is at stage 'pattern', not 'cutting'."]);
        $this->log('segregation', 5)->assertStatus(422);
        $this->assertSame(0, DB::table('daily_output_logs')->where('order_id', 1)->where('stage', '!=', 'pattern')->count());
    }

    public function test_repeated_partial_handoffs_keep_the_balances_right(): void
    {
        $this->log('pattern', 40)->assertCreated();
        $this->log('segregation', 25)->assertCreated();
        $this->log('pattern', 20)->assertCreated();
        $this->log('segregation', 35)->assertCreated();
        $this->log('cutting', 30)->assertCreated();

        $this->assertSame([60, 60, 30], [$this->done('pattern'), $this->done('segregation'), $this->done('cutting')]);
        $this->assertSame(0, $this->stageRow('segregation')['available']);
        $this->assertSame(30, $this->stageRow('cutting')['available']);
        $this->assertSame(60, $this->stageRow('cutting')['released']);
        $this->assertSame(40, $this->stageRow('pattern')['available']);
        $this->log('cutting', 31)->assertStatus(422);
        $this->log('segregation', 1)->assertStatus(422);
    }

    public function test_each_stage_is_limited_by_the_stage_right_before_it_not_only_the_first(): void
    {
        $this->log('pattern', 100)->assertCreated();
        $this->assertSame('segregation', $this->orderStatus());
        $this->log('segregation', 20)->assertCreated();
        $this->log('cutting', 20)->assertCreated();
        $this->log('sewing', 21)->assertStatus(422);
        $this->log('sewing', 20)->assertCreated();
        $this->assertSame(20, $this->done('sewing'));
    }

    public function test_the_order_only_moves_on_when_its_current_stage_is_complete_and_keeps_downstream_progress(): void
    {
        $this->log('pattern', 60)->assertCreated();
        $this->log('segregation', 60)->assertCreated();
        $this->assertSame('pattern', $this->orderStatus());

        $this->log('pattern', 40)->assertCreated()->assertJson(['advanced' => true, 'new_status' => 'segregation']);
        $this->assertSame('segregation', $this->orderStatus());
        $this->assertSame(60, $this->done('segregation'));
        $this->assertSame(40, $this->stageRow('segregation')['available']);

        $this->log('segregation', 40)->assertCreated()->assertJson(['advanced' => true, 'new_status' => 'cutting']);
    }

    public function test_a_stage_cannot_log_ahead_of_a_complete_stage_still_held_by_its_gate(): void
    {
        $mat = DB::table('materials')->value('material_id');
        DB::table('material_recommendations')->insert(['order_id' => 1, 'material_id' => $mat, 'material_name' => 'Test fabric',
            'customer_accepted' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->log('pattern', 50)->assertCreated();
        $this->log('segregation', 50)->assertCreated();
        $this->log('pattern', 50)->assertCreated()->assertJson(['materials_blocked' => true, 'advanced' => false]);

        $this->assertSame('pattern', $this->orderStatus());
        $this->log('segregation', 1)->assertStatus(422);
        $this->assertSame(50, $this->done('segregation'));
    }

    public function test_a_hundred_sets_are_two_hundred_pieces_for_production_and_one_hundred_for_billing(): void
    {
        Storage::fake(UploadDisk::name());
        DB::table('approved_set_pairs')->delete();
        DB::table('approved_set_pairs')->insert(['top_garment' => 'Blazer', 'bottom_garment' => 'Pantsuit Trousers', 'created_at' => now(), 'updated_at' => now()]);
        $customer = User::create(['name' => 'Set Customer', 'email' => uniqid('set').'@example.test', 'password' => bcrypt('secret-pass')]);
        $customer->forceFill(['email_verified_at' => now()])->save();
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $customer->assignRole('customer');
        $piece = fn (string $g) => ['garment' => $g, 'studio_config' => ['garment' => $g, 'colors' => ['body' => '#323C5C']]];
        $id = (int) $this->actingAs($customer, 'sanctum')->postJson('/api/customer/orders', [
            'studio_set' => json_encode(['pieces' => ['top' => $piece('Blazer'), 'bottom' => $piece('Pantsuit Trousers')]]),
            'size_matrix' => json_encode(['top' => ['S' => 60, 'M' => 40], 'bottom' => ['S' => 40, 'M' => 60]]),
            'delivery_address' => 'Calamba, Laguna',
        ])->assertCreated()->json('order.order_id');

        DB::table('orders')->where('order_id', $id)->update(['status' => 'pattern', 'down_payment_received_at' => now(), 'down_payment_amount' => 100, 'agreed_total' => 250000]);
        $this->actingAs(User::find(1), 'sanctum');

        $this->assertSame(100, (int) DB::table('orders')->where('order_id', $id)->value('quantity_ordered'));
        $this->assertSame(200, ProductionStageService::physicalPieces($id));
        $this->assertSame(['top', 'bottom'], DB::table('measurements')->where('order_id', $id)->whereNotNull('piece')->orderBy('measurement_id')->pluck('piece')->unique()->values()->all());

        $log = fn (string $stage, array $q) => $this->postJson('/api/admin/output-logs', ['order_id' => $id, 'stage' => $stage, 'log_date' => now()->toDateString()] + $q);
        $log('pattern', ['qty_s' => 100, 'qty_m' => 100])->assertCreated()->assertJson(['advanced' => true, 'stage_total' => 200]);
        $log('segregation', ['qty_s' => 50])->assertCreated();
        $log('segregation', ['qty_s' => 51])->assertStatus(422);          // size S holds 100 pieces, 50 are already logged
        $log('segregation', ['qty_m' => 100, 'qty_s' => 50])->assertCreated()->assertJson(['advanced' => true]);

        $this->assertSame(200, (int) DB::table('order_production_tracking')->where(['order_id' => $id, 'stage' => 'segregation'])->value('qty_completed'));
        $this->assertSame(100, (int) DB::table('orders')->where('order_id', $id)->value('quantity_ordered'));
        $this->assertSame(250000.0, (float) DB::table('orders')->where('order_id', $id)->value('agreed_total'));
    }
}
