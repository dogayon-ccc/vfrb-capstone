<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Dec 2026 interview: no down payment; one full payment when the order is delivered.
class FullPaymentOnDeliveryTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
        DB::table('sales_transactions')->where('order_id', 1)->delete();
        DB::table('orders')->where('order_id', 1)->update([
            'status' => 'for_delivery', 'agreed_total' => 5000, 'order_type' => 'direct',
            'down_payment_received_at' => null, 'down_payment_amount' => null,
        ]);
    }

    private function pay(float $amount, string $bank = 'BDO'): array
    {
        return app(BillingService::class)->recordPayment(1, $amount, 'bank_transfer', null, null, null, 5000.0, 1, 'REF-1', $bank);
    }

    public function test_the_down_payment_route_and_the_policy_switch_are_gone(): void
    {
        $this->assertNull(config('vfrb.payment_policy'));
        $this->assertFalse(class_exists(\App\Support\PaymentPolicy::class));
        $this->actingAs(User::find(1), 'sanctum')->postJson('/api/admin/orders/1/down-payment', ['down_payment_amount' => 1000])->assertStatus(404);
        $this->assertNull(DB::table('orders')->where('order_id', 1)->value('down_payment_received_at'));
    }

    public function test_cash_and_other_methods_are_refused_by_the_service_too(): void
    {
        foreach (['cash', 'gcash', 'ewallet', 'not_yet_paid'] as $m) {
            $r = app(BillingService::class)->recordPayment(1, 5000, $m, null, null, null, 5000.0, 1, null, 'BDO');
            $this->assertArrayHasKey('error', $r);
        }
        $this->assertArrayHasKey('error', $this->pay(5000, 'BPI'));
        $this->assertSame(0, DB::table('sales_transactions')->where('order_id', 1)->count());
    }

    public function test_payment_is_refused_while_the_order_is_still_in_production(): void
    {
        DB::table('orders')->where('order_id', 1)->update(['status' => 'sewing']);
        $r = $this->pay(5000);
        $this->assertArrayHasKey('error', $r);
        $this->assertStringContainsString('delivered', $r['error']['message']);
        $this->assertSame(0, DB::table('sales_transactions')->where('order_id', 1)->count());
    }

    public function test_a_partial_payment_is_refused_and_the_message_names_the_full_balance(): void
    {
        $r = $this->pay(2000);
        $this->assertArrayHasKey('error', $r);
        $this->assertStringContainsString('5,000', $r['error']['message']);
        $this->assertSame(0, DB::table('sales_transactions')->where('order_id', 1)->count());
    }

    public function test_the_exact_full_balance_is_accepted_at_for_delivery(): void
    {
        $r = $this->pay(5000);
        $this->assertArrayNotHasKey('error', $r);
        $this->assertSame(0.0, (float) $r['balanceDue']);
        $this->assertSame(1, DB::table('payment_receipts')->where('order_id', 1)->count());
        $this->assertSame(['bank_transfer', 'BDO', 'REF-1', 1], (function () { $r = DB::table('payment_receipts')->where('order_id', 1)->first(); return [$r->payment_method, $r->bank, $r->reference_no, (int) $r->issued_by]; })());
    }

    public function test_a_second_payment_after_full_settlement_is_refused(): void
    {
        $this->pay(5000);
        $this->assertArrayHasKey('error', $this->pay(5000));
        $this->assertSame(1, DB::table('payment_receipts')->where('order_id', 1)->count());
    }

    public function test_the_production_gate_does_not_wait_for_a_down_payment(): void
    {
        DB::table('orders')->where('order_id', 1)->update(['status' => 'pattern', 'quantity_ordered' => 100]);
        DB::table('measurements')->where('order_id', 1)->delete();
        DB::table('measurements')->insert(['order_id' => 1, 'user_id' => 5, 'type' => 'standard', 'size_label' => 'M', 'qty' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::find(1), 'sanctum')->postJson('/api/admin/output-logs', [
            'order_id' => 1, 'stage' => 'pattern', 'log_date' => now()->toDateString(), 'qty_m' => 10,
        ])->assertCreated();
    }

    public function test_stage_sequence_is_pattern_cutting_segregation_sewing(): void
    {
        $map = \App\Services\ProductionStageService::STAGE_MAP;
        $chain = ['confirmed'];
        while (isset($map[end($chain)])) {
            $chain[] = $map[end($chain)];
        }
        $this->assertSame(['confirmed', 'pattern', 'cutting', 'segregation', 'sewing', 'qc', 'pressing', 'packing', 'for_delivery'], $chain);
    }
}
