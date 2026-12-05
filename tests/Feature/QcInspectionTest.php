<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProductionStageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// QC is 100% inspection: every piece checked, failed pieces redone and re-inspected, 1 inch tolerance.
class QcInspectionTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private const OK = ['stitching_ok' => true, 'color_ok' => true, 'size_ok' => true, 'label_ok' => true, 'finish_ok' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        DB::table('orders')->where('order_id', 1)->update(['status' => 'qc', 'quantity_ordered' => 120, 'qc_required' => 1, 'qc_passed_at' => null]);
        DB::table('qc_checklists')->where('order_id', 1)->delete();
        $this->actingAs(User::find(1), 'sanctum');
    }

    private function qc(int $checked, int $passed, array $extra = [])
    {
        return $this->postJson('/api/admin/orders/1/qc', array_merge(self::OK, ['items_checked' => $checked, 'items_passed' => $passed, 'items_failed' => $checked - $passed], $extra));
    }

    private function blocked(): bool
    {
        return ProductionStageService::qcBlocked(DB::table('orders')->where('order_id', 1)->first());
    }

    private function earlierStagesDone(): void
    {
        foreach (['pattern', 'segregation', 'cutting', 'sewing', 'qc'] as $st) {
            DB::table('order_production_tracking')->updateOrInsert(['order_id' => 1, 'stage' => $st],
                ['qty_target' => 120, 'qty_completed' => 120, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_one_clean_batch_covering_every_piece_completes_qc(): void
    {
        $this->qc(120, 120)->assertCreated()->assertJson(['passed' => true, 'qc_complete' => true, 'pieces_passed' => 120, 'pieces_required' => 120, 'pieces_remaining' => 0]);
        $this->assertFalse($this->blocked());
        $this->assertNotNull(DB::table('orders')->where('order_id', 1)->value('qc_passed_at'));
    }

    public function test_a_clean_partial_batch_does_not_complete_qc(): void
    {
        $this->qc(60, 60)->assertCreated()->assertJson(['passed' => true, 'qc_complete' => false, 'pieces_remaining' => 60]);
        $this->assertTrue($this->blocked());
        $this->assertNull(DB::table('orders')->where('order_id', 1)->value('qc_passed_at'));

        $this->qc(60, 60)->assertCreated()->assertJson(['qc_complete' => true]);
        $this->assertFalse($this->blocked());
    }

    public function test_ninety_percent_is_not_enough_failed_pieces_must_be_redone_and_reinspected(): void
    {
        $this->qc(120, 108)->assertCreated()->assertJson(['passed' => false, 'qc_complete' => false, 'pieces_remaining' => 12]);
        $this->assertTrue($this->blocked());
        $this->assertNull(DB::table('orders')->where('order_id', 1)->value('qc_passed_at'));

        $this->qc(12, 12)->assertCreated()->assertJson(['passed' => true, 'qc_complete' => true, 'pieces_remaining' => 0]);
        $this->assertFalse($this->blocked());
    }

    public function test_a_failed_check_counts_no_pieces(): void
    {
        $this->qc(120, 120, ['stitching_ok' => false])->assertCreated()->assertJson(['passed' => false, 'pieces_passed' => 0, 'qc_complete' => false]);
        $this->assertTrue($this->blocked());
    }

    public function test_a_measurement_within_one_inch_is_accepted(): void
    {
        $this->qc(120, 120, ['chest_dev_in' => 1.0, 'waist_dev_in' => -1.0])->assertCreated()->assertJson(['passed' => true, 'over_tolerance' => []]);
        $this->assertStringContainsString('Measurement deviation (in)', (string) DB::table('qc_checklists')->where('order_id', 1)->value('notes'));
    }

    public function test_a_measurement_over_one_inch_fails_size_and_must_be_redone(): void
    {
        $r = $this->qc(120, 120, ['chest_dev_in' => 1.5])->assertCreated();
        $r->assertJson(['passed' => false, 'over_tolerance' => ['Chest +1.5 in'], 'pieces_passed' => 0]);
        $this->assertStringContainsString('Over the 1 inch tolerance', $r->json('message'));
        $this->assertSame(0, (int) DB::table('qc_checklists')->where('order_id', 1)->value('size_ok'));
        $this->assertTrue($this->blocked());
    }

    public function test_passed_plus_failed_must_equal_inspected_and_nothing_is_stored_otherwise(): void
    {
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['items_checked' => 10, 'items_passed' => 5, 'items_failed' => 2])->assertStatus(422);
        $this->assertSame(0, DB::table('qc_checklists')->where('order_id', 1)->count());
    }

    public function test_order_advances_to_pressing_only_when_every_piece_has_passed(): void
    {
        $this->earlierStagesDone();
        $this->qc(60, 60)->assertCreated()->assertJson(['advanced' => false]);
        $this->assertSame('qc', DB::table('orders')->where('order_id', 1)->value('status'));

        $this->qc(60, 60)->assertCreated()->assertJson(['advanced' => true, 'new_stage' => 'pressing']);
        $this->assertSame('pressing', DB::table('orders')->where('order_id', 1)->value('status'));
        $this->assertNotNull(DB::table('orders')->where('order_id', 1)->value('qc_passed_at'));
    }

    public function test_qc_not_required_orders_are_never_blocked(): void
    {
        DB::table('orders')->where('order_id', 1)->update(['qc_required' => 0]);
        $this->assertFalse($this->blocked());
    }
}
