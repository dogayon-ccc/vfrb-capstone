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

// A set order of N sets has 2N physical pieces, but orders.quantity_ordered stays N. The production
// stage cap has to follow the pieces that were ordered (measurements), not the set count.
// Real service and test database; nothing about the cap is mocked.
class StageCapPhysicalPiecesTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        Storage::fake(UploadDisk::name());
        DB::table('approved_set_pairs')->delete();
        DB::table('approved_set_pairs')->insert(['top_garment' => 'Blazer', 'bottom_garment' => 'Pantsuit Trousers', 'created_at' => now(), 'updated_at' => now()]);
        $this->customer = User::create(['name' => 'Stage Cap', 'email' => uniqid('cap').'@example.test', 'password' => bcrypt('secret-pass')]);
        $this->customer->forceFill(['email_verified_at' => now()])->save();
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $this->customer->assignRole('customer');
    }

    private function piece(string $garment): array
    {
        return ['garment' => $garment, 'studio_config' => ['garment' => $garment, 'colors' => ['body' => '#323C5C']]];
    }

    // 100 sets: tops S60 M40, bottoms S40 M60, so every size holds 100 pieces and the order holds 200.
    private function setOrder(): int
    {
        $res = $this->actingAs($this->customer, 'sanctum')->postJson('/api/customer/orders', [
            'studio_set' => json_encode(['pieces' => ['top' => $this->piece('Blazer'), 'bottom' => $this->piece('Pantsuit Trousers')]]),
            'size_matrix' => json_encode(['top' => ['S' => 60, 'M' => 40], 'bottom' => ['S' => 40, 'M' => 60]]),
            'delivery_address' => 'Calamba, Laguna',
        ])->assertCreated();

        return $this->atStage((int) $res->json('order.order_id'), 'pattern');
    }

    private function dressOrder(): int
    {
        $res = $this->actingAs($this->customer, 'sanctum')->postJson('/api/customer/orders', [
            'studio_set' => json_encode(['pieces' => ['full' => $this->piece('Belted Shift Dress')]]),
            'size_matrix' => json_encode(['full' => ['M' => 100]]),
            'delivery_address' => 'Calamba, Laguna',
        ])->assertCreated();

        return $this->atStage((int) $res->json('order.order_id'), 'pattern');
    }

    private function atStage(int $id, string $stage): int
    {
        DB::table('orders')->where('order_id', $id)->update(['status' => $stage]);

        return $id;
    }

    private function log(int $id, string $stage, array $sizes): array
    {
        $qty = [];
        foreach ($sizes as $size => $n) {
            $qty['qty_'.strtolower($size)] = $n;
        }

        return (new ProductionStageService)->logOutput($id, $stage, $qty, ['staff_id' => 4, 'log_date' => now()->toDateString()]);
    }

    private function tracking(int $id, string $stage): ?object
    {
        return DB::table('order_production_tracking')->where('order_id', $id)->where('stage', $stage)->first();
    }

    public function test_a_hundred_set_order_holds_two_hundred_physical_pieces(): void
    {
        $id = $this->setOrder();

        $this->assertSame(100, (int) DB::table('orders')->where('order_id', $id)->value('quantity_ordered'), 'the customer-facing quantity stays 100 sets');
        $this->assertSame(200, (int) DB::table('measurements')->where('order_id', $id)->sum('qty'));
        $this->assertSame(200, ProductionStageService::physicalPieces($id));
    }

    public function test_a_stage_accepts_all_two_hundred_pieces_and_then_advances(): void
    {
        $id = $this->setOrder();

        $first = $this->log($id, 'pattern', ['s' => 100, 'm' => 50]);
        $this->assertFalse($first['error'] ?? false, $first['message'] ?? '');
        $this->assertSame(200, (int) $this->tracking($id, 'pattern')->qty_target);
        $this->assertSame(150, (int) $this->tracking($id, 'pattern')->qty_completed);

        $second = $this->log($id, 'pattern', ['m' => 50]);
        $this->assertFalse($second['error'] ?? false, $second['message'] ?? '');
        $row = $this->tracking($id, 'pattern');
        $this->assertSame([200, 200], [(int) $row->qty_completed, (int) $row->qty_target]);
        $this->assertNotSame('pattern', DB::table('orders')->where('order_id', $id)->value('status'), 'a complete stage advances');
    }

    public function test_one_piece_over_the_two_hundred_is_rejected(): void
    {
        $id = $this->setOrder();
        $this->assertFalse($this->log($id, 'pattern', ['s' => 100, 'm' => 50])['error'] ?? false);

        $over = $this->log($id, 'pattern', ['m' => 51]);

        $this->assertTrue($over['error']);
        $this->assertSame(422, $over['status']);
        $this->assertSame(150, (int) $this->tracking($id, 'pattern')->qty_completed, 'the rejected batch writes nothing');
        $this->assertSame(150, (int) DB::table('daily_output_logs')->where('order_id', $id)->where('stage', 'pattern')->sum(DB::raw('qty_xs + qty_s + qty_m + qty_l + qty_xl + qty_xxl + qty_xxxl + qty_custom')));
    }

    public function test_a_single_dress_order_of_one_hundred_stays_capped_at_one_hundred(): void
    {
        $id = $this->dressOrder();

        $this->assertSame(100, ProductionStageService::physicalPieces($id));
        $this->assertFalse($this->log($id, 'pattern', ['m' => 60])['error'] ?? false);
        $this->assertSame(100, (int) $this->tracking($id, 'pattern')->qty_target);

        $over = $this->log($id, 'pattern', ['m' => 41]);
        $this->assertTrue($over['error']);
        $this->assertStringContainsString('only 40', $over['message']);
        $this->assertFalse($this->log($id, 'pattern', ['m' => 40])['error'] ?? false);
    }

    public function test_an_order_without_piece_rows_keeps_using_quantity_ordered(): void
    {
        $id = 1; // fixture order: 120 pieces, status pattern, no measurements
        $this->assertSame(0, DB::table('measurements')->where('order_id', $id)->count());
        $this->assertSame(120, ProductionStageService::physicalPieces($id));

        $this->assertTrue($this->log($id, 'pattern', ['m' => 121])['error']);
        $this->assertFalse($this->log($id, 'pattern', ['m' => 120])['error'] ?? false);
        $this->assertSame(120, (int) $this->tracking($id, 'pattern')->qty_target);
    }

    public function test_per_size_limits_still_apply_to_a_set_order(): void
    {
        $id = $this->setOrder();

        $notOrdered = $this->log($id, 'pattern', ['xl' => 1]);
        $this->assertTrue($notOrdered['error']);
        $this->assertStringContainsString('Size XL is not in this order', $notOrdered['message']);

        $tooManyS = $this->log($id, 'pattern', ['s' => 101]);
        $this->assertTrue($tooManyS['error']);
        $this->assertSame(0, DB::table('order_production_tracking')->where('order_id', $id)->count());
    }

    public function test_each_stage_keeps_its_own_progress_against_the_same_two_hundred(): void
    {
        $id = $this->setOrder();
        $this->assertFalse($this->log($id, 'pattern', ['s' => 100, 'm' => 100])['error'] ?? false);

        $this->atStage($id, 'segregation');
        $this->assertFalse($this->log($id, 'segregation', ['s' => 100])['error'] ?? false);
        $this->assertSame(100, (int) $this->tracking($id, 'segregation')->qty_completed);
        $this->assertSame(200, (int) $this->tracking($id, 'segregation')->qty_target);
        $this->assertSame(200, (int) $this->tracking($id, 'pattern')->qty_completed, 'an earlier stage keeps its own total');

        $this->assertTrue($this->log($id, 'segregation', ['s' => 1])['error'], 'segregation cannot pass the 100 S pieces the order has');
        $this->assertFalse($this->log($id, 'segregation', ['m' => 100])['error'] ?? false);
    }

    public function test_the_production_summary_reports_the_same_total_the_cap_enforces(): void
    {
        $id = $this->setOrder();
        $this->assertFalse($this->log($id, 'pattern', ['s' => 100])['error'] ?? false);

        $summary = (new ProductionStageService)->productionSummary($id);

        $this->assertSame(200, $summary['total_ordered']);
        $this->assertSame(200, $summary['stages'][0]['total_ordered']);
        $this->assertSame(100, $summary['stages'][0]['completed']);
    }
}
