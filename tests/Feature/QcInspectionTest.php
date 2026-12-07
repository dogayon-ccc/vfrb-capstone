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
        DB::table('orders')->where('order_id', 1)->update(['status' => 'qc', 'quantity_ordered' => 120, 'qc_required' => 1, 'qc_passed_at' => null, 'down_payment_received_at' => now(), 'down_payment_amount' => 100]);
        foreach (['qc_piece_results', 'qc_checklists', 'order_production_tracking', 'daily_output_logs', 'material_recommendations', 'measurements'] as $t) {
            DB::table($t)->where('order_id', 1)->delete();
        }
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
            DB::table('daily_output_logs')->insert(['order_id' => 1, 'stage' => $st, 'logged_by' => 1, 'log_date' => now()->toDateString(),
                'qty_m' => 120, 'defect_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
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

    public function test_passing_pieces_in_a_batch_with_failures_are_kept_and_failed_pieces_are_reinspected(): void
    {
        $this->qc(120, 100, ['stitching_ok' => false])->assertCreated()
            ->assertJson(['passed' => false, 'pieces_passed' => 100, 'pieces_remaining' => 20, 'pieces_failed_total' => 20, 'qc_complete' => false]);
        $this->assertTrue($this->blocked());
        $this->assertSame(100, ProductionStageService::qcProgress(1)['passed']);

        $this->qc(20, 20)->assertCreated()->assertJson(['passed' => true, 'pieces_passed' => 120, 'pieces_remaining' => 0, 'qc_complete' => true]);
        $this->assertFalse($this->blocked());
    }

    public function test_a_failed_check_with_no_failed_piece_is_refused_and_nothing_is_stored(): void
    {
        $this->qc(120, 120, ['stitching_ok' => false])->assertStatus(422);
        $this->assertSame(0, DB::table('qc_checklists')->where('order_id', 1)->count());
    }

    public function test_a_batch_cannot_pass_more_pieces_than_the_order_has_left(): void
    {
        $this->qc(100, 100)->assertCreated();
        $this->qc(30, 30)->assertStatus(422);
        $this->assertSame(1, DB::table('qc_checklists')->where('order_id', 1)->count());
        $this->qc(20, 20)->assertCreated()->assertJson(['qc_complete' => true]);
    }

    public function test_inspecting_again_after_every_piece_passed_says_qc_is_already_complete(): void
    {
        $this->qc(120, 120)->assertCreated()->assertJson(['qc_complete' => true]);
        $this->qc(55, 55)->assertStatus(422)->assertJson(['qc_complete' => true])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'already complete') && str_contains($m, '120'));
        $this->assertSame(1, DB::table('qc_checklists')->where('order_id', 1)->count());
    }

    public function test_exactly_one_inch_either_way_is_accepted(): void
    {
        $this->qc(60, 60, ['chest_dev_in' => 1.0, 'waist_dev_in' => -1.0])->assertCreated()->assertJson(['passed' => true, 'over_tolerance' => []]);
        $this->assertStringContainsString('Measurement deviation (in)', (string) DB::table('qc_checklists')->where('order_id', 1)->value('notes'));
    }

    public function test_more_than_one_inch_over_or_under_fails_the_piece_and_it_is_redone(): void
    {
        $over = $this->qc(10, 9, ['chest_dev_in' => 1.01])->assertCreated();
        $over->assertJson(['passed' => false, 'over_tolerance' => ['Chest +1.01 in'], 'pieces_passed' => 9]);
        $this->assertStringContainsString('Over the 1 inch tolerance', $over->json('message'));

        $under = $this->qc(10, 9, ['waist_dev_in' => -1.01])->assertCreated();
        $under->assertJson(['passed' => false, 'over_tolerance' => ['Waist -1.01 in'], 'pieces_passed' => 18]);
        $this->assertSame(0, (int) DB::table('qc_checklists')->where('order_id', 1)->orderByDesc('check_id')->value('size_ok'));
    }

    public function test_an_over_tolerance_measurement_needs_a_failed_piece(): void
    {
        $this->qc(120, 120, ['chest_dev_in' => 1.5])->assertStatus(422);
        $this->assertSame(0, DB::table('qc_checklists')->where('order_id', 1)->count());
    }

    public function test_pressing_receives_only_the_pieces_that_passed_qc(): void
    {
        $this->earlierStagesDone();
        $this->qc(120, 70)->assertCreated();
        $order = DB::table('orders')->where('order_id', 1)->first();
        $this->assertSame(70, ProductionStageService::stageReleased($order, 'pressing'));
        $this->assertSame('qc', $order->status);

        $log = fn (int $n) => $this->postJson('/api/admin/output-logs', ['order_id' => 1, 'stage' => 'pressing', 'log_date' => now()->toDateString(), 'qty_m' => $n]);
        $log(71)->assertStatus(422);
        $log(70)->assertCreated();
        $this->assertSame('qc', DB::table('orders')->where('order_id', 1)->value('status'));
        $log(1)->assertStatus(422);

        $this->qc(50, 50)->assertCreated()->assertJson(['qc_complete' => true, 'advanced' => true, 'new_stage' => 'pressing']);
        $this->assertSame('pressing', DB::table('orders')->where('order_id', 1)->value('status'));
        $log(50)->assertCreated();
        $this->assertSame(120, (int) DB::table('order_production_tracking')->where(['order_id' => 1, 'stage' => 'pressing'])->value('qty_completed'));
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

    public function test_a_piece_list_derives_the_batch_counts_and_stores_one_row_per_piece(): void
    {
        $this->postJson('/api/admin/orders/1/qc', array_merge(self::OK, ['stitching_ok' => false, 'pieces' => [
            ['piece_no' => 1, 'result' => 'pass'], ['piece_no' => 2, 'result' => 'pass'], ['piece_no' => 3, 'result' => 'fail', 'defect_code' => 'stitching'],
        ]]))->assertCreated()->assertJson(['passed' => false, 'pieces_passed' => 2, 'pieces_failed_total' => 1, 'pieces_to_redo' => [3]]);
        $this->assertSame(3, DB::table('qc_piece_results')->where('order_id', 1)->count());
        $this->assertSame('stitching', DB::table('qc_piece_results')->where(['order_id' => 1, 'piece_no' => 3])->value('defect_code'));
    }

    public function test_a_failed_piece_is_retested_as_a_new_row_and_leaves_the_redo_list(): void
    {
        $this->postJson('/api/admin/orders/1/qc', array_merge(self::OK, ['stitching_ok' => false, 'pieces' => [
            ['piece_no' => 1, 'result' => 'pass'], ['piece_no' => 2, 'result' => 'fail', 'defect_code' => 'stitching'],
        ]]))->assertCreated();
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => [['piece_no' => 2, 'result' => 'pass']]])
            ->assertCreated()->assertJson(['pieces_to_redo' => [], 'pieces_passed' => 2]);
        $this->assertSame(2, DB::table('qc_piece_results')->where(['order_id' => 1, 'piece_no' => 2])->count());
    }

    public function test_a_piece_that_passed_cannot_be_inspected_again_and_nothing_is_stored(): void
    {
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => [['piece_no' => 5, 'result' => 'pass']]])->assertCreated();
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => [['piece_no' => 5, 'result' => 'pass']]])->assertStatus(422);
        $this->assertSame(1, DB::table('qc_checklists')->where('order_id', 1)->count());
        $this->assertSame(1, DB::table('qc_piece_results')->where('order_id', 1)->count());
    }

    public function test_piece_numbers_must_exist_and_be_unique_in_the_batch(): void
    {
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => [['piece_no' => 121, 'result' => 'pass']]])->assertStatus(422);
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => [['piece_no' => 4, 'result' => 'pass'], ['piece_no' => 4, 'result' => 'pass']]])->assertStatus(422);
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => [['piece_no' => 4, 'result' => 'pass']], 'items_checked' => 2, 'items_passed' => 2, 'items_failed' => 0])->assertStatus(422);
        $this->assertSame(0, DB::table('qc_checklists')->where('order_id', 1)->count());
        $this->assertSame(0, DB::table('qc_piece_results')->where('order_id', 1)->count());
    }

    public function test_batches_without_a_piece_list_still_work_and_the_show_endpoint_lists_the_redo_pieces(): void
    {
        $this->qc(60, 60)->assertCreated();
        $this->assertSame(0, DB::table('qc_piece_results')->where('order_id', 1)->count());
        $this->getJson('/api/admin/orders/1/qc')->assertOk()->assertJson(['pieces_to_redo' => []])->assertJsonPath('defect_codes.0', 'stitching');
    }
}
