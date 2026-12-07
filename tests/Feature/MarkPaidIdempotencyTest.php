<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// A double submit of "mark paid" holds the same stale invoice twice; only one payment may be recorded.
class MarkPaidIdempotencyTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vfrb.payment_policy' => 'legacy_down_payment']);
        $this->assertTestDatabase();
        $this->seedFixtureActors();
    }

    private function issuedInvoice(): Invoice
    {
        $orderId = DB::table('orders')->insertGetId([
            'user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 100,
            'order_type' => 'direct', 'status' => 'confirmed', 'qc_required' => 0, 'created_at' => now(), 'updated_at' => now(),
            'agreed_total' => 50000,
        ], 'order_id');
        $id = DB::table('invoices')->insertGetId([
            'order_id' => $orderId, 'invoice_number' => 'INV-TEST-'.$orderId, 'status' => 'issued', 'total_amount' => 50000,
            'billed_to_name' => 'Test Customer', 'issued_by' => 1, 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ], 'invoice_id');

        return Invoice::findOrFail($id);
    }

    public function test_a_stale_invoice_submitted_twice_records_one_payment(): void
    {
        $first = $this->issuedInvoice();
        $stale = Invoice::findOrFail($first->invoice_id);
        $billing = app(BillingService::class);

        $a = $billing->markPaid($first, 1, 'cash', null, null);
        $b = $billing->markPaid($stale, 1, 'cash', null, null);

        $this->assertArrayHasKey('receipt', $a);
        $this->assertSame(409, $b['error'][1] ?? null);
        $this->assertSame(1, DB::table('payment_receipts')->where('order_id', $first->order_id)->count());
        $this->assertSame(50000.0, (float) DB::table('sales_transactions')->where('order_id', $first->order_id)->value('amount_paid'));
    }

    public function test_a_stale_issued_invoice_cannot_be_voided_after_it_was_paid(): void
    {
        $first = $this->issuedInvoice();
        $stale = Invoice::findOrFail($first->invoice_id);
        $billing = app(BillingService::class);

        $billing->markPaid($first, 1, 'cash', null, null);
        $result = $billing->void($stale);

        $this->assertSame(409, $result['error'][1] ?? null);
        $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $first->invoice_id)->value('status'));
        $this->assertSame(1, DB::table('payment_receipts')->where('order_id', $first->order_id)->whereNotNull('invoice_id')->count());
    }
}
