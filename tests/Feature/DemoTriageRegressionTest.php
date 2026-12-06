<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixtureActors;
use Tests\TestCase;

class DemoTriageRegressionTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        Cache::flush();
        $this->manager = User::find(1);
    }

    // SQL with identifier quotes removed: PostgreSQL writes "table", MySQL writes `table`.
    private static function bare(string $sql): string
    {
        return strtolower(trim(str_replace(['"', '`'], '', $sql)));
    }

    private function pending(int $qty = 100): int
    {
        DB::table('orders')->where('order_id', 1)->update(['status' => 'pending', 'quantity_ordered' => $qty, 'proposal_status' => null, 'agreed_total' => null]);

        return 1;
    }

    private function log(int $id, array $extra = [])
    {
        return $this->actingAs($this->manager, 'sanctum')->postJson('/api/admin/output-logs', array_merge(
            ['order_id' => $id, 'stage' => 'pattern', 'log_date' => now()->toDateString(), 'qty_m' => 10], $extra));
    }

    private function patternOrder(): int
    {
        DB::table('orders')->where('order_id', 1)->update(['status' => 'pattern', 'quantity_ordered' => 100, 'down_payment_received_at' => now(), 'down_payment_amount' => 100]);
        DB::table('measurements')->where('order_id', 1)->delete();
        DB::table('measurements')->insert(['order_id' => 1, 'user_id' => 5, 'type' => 'standard', 'size_label' => 'M', 'qty' => 100, 'created_at' => now(), 'updated_at' => now()]);

        return 1;
    }

    public function test_proposal_stays_sent_and_returns_200_when_the_customer_notification_fails(): void
    {
        $id = $this->pending();
        $armed = true;
        $fired = false;
        DB::listen(function ($q) use (&$armed, &$fired) {
            if ($armed && str_starts_with(self::bare($q->sql), 'insert into notifications')) {
                $fired = true;
                throw new \RuntimeException('simulated notification failure');
            }
        });
        $r = $this->actingAs($this->manager, 'sanctum')->postJson("/api/admin/orders/$id/propose", [
            'promised_date' => now()->addDays(14)->toDateString(), 'total' => '5000', 'proposal_note' => 'Includes lining and trims.',
        ]);
        $armed = false;

        $this->assertTrue($fired, 'the fault was never injected, so this test proved nothing');
        $r->assertOk();
        $row = DB::table('orders')->where('order_id', $id)->first();
        $this->assertSame('pending', $row->proposal_status);
        $this->assertSame('5000.00', $row->agreed_total);
    }

    public function test_proposal_validation_failure_writes_nothing(): void
    {
        $id = $this->pending();
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/admin/orders/$id/propose", [
            'promised_date' => now()->addDays(14)->toDateString(), 'total' => '0', 'proposal_note' => 'short',
        ])->assertStatus(422);
        $this->assertNull(DB::table('orders')->where('order_id', $id)->value('agreed_total'));
    }

    public function test_output_log_with_the_same_idempotency_key_is_logged_once(): void
    {
        $id = $this->patternOrder();
        $this->log($id, ['idempotency_key' => 'abc-1'])->assertCreated();
        $this->log($id, ['idempotency_key' => 'abc-1'])->assertStatus(409)->assertJson(['duplicate' => true]);

        $this->assertSame(1, DB::table('daily_output_logs')->where(['order_id' => $id, 'stage' => 'pattern'])->count());
        $this->assertSame(10, (int) DB::table('order_production_tracking')->where(['order_id' => $id, 'stage' => 'pattern'])->value('qty_completed'));
    }

    public function test_output_log_without_a_key_still_logs_repeated_batches(): void
    {
        $id = $this->patternOrder();
        $this->log($id)->assertCreated();
        $this->log($id)->assertCreated();
        $this->assertSame(20, (int) DB::table('order_production_tracking')->where(['order_id' => $id, 'stage' => 'pattern'])->value('qty_completed'));
    }

    public function test_a_refused_entry_frees_its_idempotency_key_for_the_corrected_retry(): void
    {
        $id = $this->patternOrder();
        $this->log($id, ['idempotency_key' => 'k2', 'qty_m' => 0])->assertStatus(422);
        $this->log($id, ['idempotency_key' => 'k2', 'qty_m' => 10])->assertCreated();
        $this->assertSame(10, (int) DB::table('order_production_tracking')->where(['order_id' => $id, 'stage' => 'pattern'])->value('qty_completed'));
    }

    public function test_a_crashed_entry_frees_its_idempotency_key_so_the_retry_is_logged(): void
    {
        $id = $this->patternOrder();
        $this->log($id)->assertCreated();
        $armed = true;
        $fired = false;
        DB::listen(function ($q) use (&$armed, &$fired) {
            if ($armed && str_starts_with(self::bare($q->sql), 'update order_production_tracking')) {
                $fired = true;
                throw new \RuntimeException('simulated failure');
            }
        });
        $this->log($id, ['idempotency_key' => 'crash-1'])->assertStatus(500);
        $armed = false;
        $this->assertTrue($fired, 'the fault was never injected, so this test proved nothing');
        $this->assertSame(1, DB::table('daily_output_logs')->where(['order_id' => $id, 'stage' => 'pattern'])->count());

        $this->log($id, ['idempotency_key' => 'crash-1'])->assertCreated();
        $this->assertSame(20, (int) DB::table('order_production_tracking')->where(['order_id' => $id, 'stage' => 'pattern'])->value('qty_completed'));
    }

    public function test_a_failure_inside_the_log_transaction_leaves_no_partial_write(): void
    {
        $id = $this->patternOrder();
        $this->log($id)->assertCreated();
        $armed = true;
        $fired = false;
        DB::listen(function ($q) use (&$armed, &$fired) {
            if ($armed && str_starts_with(self::bare($q->sql), 'update order_production_tracking')) {
                $fired = true;
                throw new \RuntimeException('simulated failure');
            }
        });
        $this->log($id)->assertStatus(500);
        $armed = false;

        $this->assertTrue($fired, 'the fault was never injected, so this test proved nothing');

        $this->assertSame(1, DB::table('daily_output_logs')->where(['order_id' => $id, 'stage' => 'pattern'])->count());
        $this->assertSame(10, (int) DB::table('order_production_tracking')->where(['order_id' => $id, 'stage' => 'pattern'])->value('qty_completed'));
    }
}
