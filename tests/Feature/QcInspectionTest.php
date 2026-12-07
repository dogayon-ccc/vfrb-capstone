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

    private int $nextNo = 1;
    private array $redo = [];

    // Inspects $checked pieces: failed pieces from earlier batches first (same piece numbers), then new numbers.
    private function qc(int $checked, int $passed, array $extra = [])
    {
        $take = array_slice($this->redo, 0, $checked);
        $new = [];
        for ($i = count($take); $i < $checked; $i++) {
            $new[] = $this->nextNo + count($new);
        }
        $nos = array_merge($take, $new);
        $rows = [];
        foreach ($nos as $i => $no) {
            $rows[] = $i < $passed ? ['piece_no' => $no, 'result' => 'pass'] : ['piece_no' => $no, 'result' => 'fail', 'defect_code' => 'stitching'];
        }
        $r = $this->postJson('/api/admin/orders/1/qc', array_merge(self::OK, ['pieces' => $rows], $extra));
        if ($r->status() === 201) {
            $this->nextNo += count($new);
            $this->redo = array_merge(array_slice($this->redo, count($take)), array_slice($nos, $passed));
        }

        return $r;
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

    private function setBreakdown(): void
    {
        foreach ([['top', 'M', 40], ['top', 'L', 20], ['bottom', 'M', 60]] as [$piece, $size, $qty]) {
            DB::table('measurements')->insert(['order_id' => 1, 'user_id' => 5, 'type' => 'standard', 'size_label' => $size, 'piece' => $piece, 'qty' => $qty, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function one(int $no, string $result, array $extra = [])
    {
        return $this->postJson('/api/admin/orders/1/qc', array_merge(self::OK, $result === 'fail' ? ['stitching_ok' => false] : [], ['pieces' => [['piece_no' => $no, 'result' => $result] + $extra]]));
    }

    public function test_a_batch_count_without_a_piece_list_is_refused_and_nothing_is_stored(): void
    {
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['items_checked' => 60, 'items_passed' => 60, 'items_failed' => 0])
            ->assertStatus(422)->assertJsonPath('errors.pieces.0', fn ($m) => str_contains($m, 'List every piece') || str_contains($m, 'required'));
        $this->assertSame(0, DB::table('qc_checklists')->where('order_id', 1)->count());
    }

    public function test_historical_aggregate_records_stay_readable_and_are_marked_aggregate(): void
    {
        DB::table('qc_checklists')->insert(['order_id' => 1, 'checked_by' => 1, 'stitching_ok' => 1, 'color_ok' => 1, 'size_ok' => 1, 'label_ok' => 1, 'finish_ok' => 1,
            'passed' => 1, 'items_checked' => 50, 'items_passed' => 50, 'items_failed' => 0, 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->qc(10, 10)->assertCreated()->assertJson(['tracked_passed' => 10, 'aggregate_passed' => 50, 'pieces_remaining' => 60]);
        $show = $this->getJson('/api/admin/orders/1/qc')->assertOk();
        $show->assertJsonPath('progress.tracked_passed', 10)->assertJsonPath('progress.aggregate_passed', 50)->assertJsonPath('checklist.tracking', 'piece');
        $tracking = collect($this->getJson('/api/admin/qc-checklists?order_id=1')->json('data'))->pluck('tracking')->sort()->values()->all();
        $this->assertSame(['aggregate', 'piece'], $tracking);
    }

    public function test_each_piece_records_who_inspected_it_notes_and_the_history_is_listed(): void
    {
        $this->one(7, 'fail', ['defect_code' => 'other', 'notes' => 'Broken needle mark on hem'])->assertCreated();
        $this->one(7, 'pass')->assertCreated();
        $row = DB::table('qc_piece_results')->where(['order_id' => 1, 'piece_no' => 7])->orderBy('id')->first();
        $this->assertSame([1, 'other', 'Broken needle mark on hem', 'fail'], [(int) $row->inspected_by, $row->defect_code, $row->notes, $row->result]);

        $r = $this->getJson('/api/admin/orders/1/qc/pieces')->assertOk()->assertJsonPath('pieces.0.piece_no', 7)->assertJsonPath('pieces.0.current_result', 'pass')
            ->assertJsonPath('pieces.0.inspections.0.result', 'fail')->assertJsonPath('pieces.0.inspections.1.result', 'pass')
            ->assertJsonPath('pieces.0.inspections.0.inspected_by', 1)->assertJsonPath('pieces_to_redo', []);
        $this->assertNotNull($r->json('pieces.0.inspections.0.inspected_at'));
    }

    public function test_component_and_size_must_exist_in_the_saved_order_breakdown_and_stay_fixed_per_piece(): void
    {
        $this->setBreakdown();
        $this->one(1, 'pass', ['component' => 'top', 'size_label' => 'XL'])->assertStatus(422);
        $this->one(1, 'pass', ['component' => 'jacket', 'size_label' => 'M'])->assertStatus(422);
        $this->one(1, 'pass', ['component' => 'top'])->assertStatus(422);
        $this->assertSame(0, DB::table('qc_piece_results')->where('order_id', 1)->count());

        $this->one(1, 'fail', ['component' => 'top', 'size_label' => 'M', 'defect_code' => 'size'])->assertCreated();
        $this->one(1, 'pass', ['component' => 'bottom', 'size_label' => 'M'])->assertStatus(422);
        $this->one(1, 'pass', ['component' => 'top', 'size_label' => 'M'])->assertCreated();
        $this->assertSame(2, DB::table('qc_piece_results')->where(['order_id' => 1, 'piece_no' => 1, 'component' => 'top', 'size_label' => 'M'])->count());
    }

    public function test_tagged_pieces_cannot_exceed_the_ordered_quantity_of_that_component_and_size(): void
    {
        $this->setBreakdown();
        $rows = array_map(fn ($n) => ['piece_no' => $n, 'result' => 'pass', 'component' => 'top', 'size_label' => 'L'], range(1, 21));
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => $rows])->assertStatus(422);
        $this->assertSame(0, DB::table('qc_checklists')->where('order_id', 1)->count());
        $this->postJson('/api/admin/orders/1/qc', self::OK + ['pieces' => array_slice($rows, 0, 20)])->assertCreated();
    }

    public function test_an_order_without_a_saved_breakdown_cannot_tag_component_or_size(): void
    {
        $this->one(1, 'pass', ['component' => 'top', 'size_label' => 'M'])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'no saved component or size breakdown'));
    }

    public function test_piece_results_are_append_only_there_is_no_route_to_change_or_delete_them(): void
    {
        $this->one(3, 'pass')->assertCreated();
        foreach (['put', 'patch', 'delete'] as $verb) {
            $this->{$verb.'Json'}('/api/admin/orders/1/qc/pieces')->assertStatus(405);
        }
        $this->assertSame(1, DB::table('qc_piece_results')->where('order_id', 1)->count());
    }

    public function test_the_show_endpoint_lists_the_redo_pieces_defect_codes_and_breakdown(): void
    {
        $this->setBreakdown();
        $this->qc(5, 3)->assertCreated();
        $this->getJson('/api/admin/orders/1/qc')->assertOk()->assertJson(['pieces_to_redo' => [4, 5]])
            ->assertJsonPath('defect_codes.0', 'stitching')->assertJsonPath('breakdown.top.M', 40)->assertJsonPath('breakdown.bottom.M', 60);
    }
}
