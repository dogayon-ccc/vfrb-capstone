<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// One full bank-transfer payment on delivery writes one receipt; the invoice is issued automatically on delivery. LOCAL database only (rolled back per test). Users: 1 = manager, 4 = staff, 5 = customer.
class AutoBillingTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private const STAGES = ['pattern', 'cutting', 'segregation', 'sewing', 'qc', 'pressing', 'packing'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
        Sanctum::actingAs(User::findOrFail(1), ['*']);
    }

    private function order(string $status, array $over = []): int
    {
        return DB::table('orders')->insertGetId(array_merge([
            'user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 100,
            'order_type' => 'direct', 'status' => $status, 'qc_required' => 0, 'created_at' => now(), 'updated_at' => now(),
            'promised_date' => now()->addDays(14)->toDateString(), 'agreed_total' => 50000,
        ], $over), 'order_id');
    }

    private function packedWithDelivery(int $orderId): int
    {
        foreach (self::STAGES as $s) {
            DB::table('order_production_tracking')->insert([
                'order_id' => $orderId, 'stage' => $s, 'qty_target' => 100, 'qty_completed' => 100,
                'updated_by' => 4, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('daily_output_logs')->insert([
                'order_id' => $orderId, 'stage' => $s, 'logged_by' => 4, 'qty_m' => 100,
                'log_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return DB::table('delivery_tracking')->insertGetId([
            'order_id' => $orderId, 'delivery_method' => 'pickup', 'delivery_status' => 'preparing',
            'updated_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], 'tracking_id');
    }

    public function test_the_full_payment_writes_one_receipt_with_the_bank_and_reference(): void
    {
        $id = $this->order('for_delivery');

        $this->postJson('/api/admin/transactions', ['order_id' => $id, 'amount_paid' => 50000, 'payment_method' => 'bank_transfer', 'bank' => 'BDO', 'reference_no' => 'TXN-778'])
            ->assertSuccessful();

        $receipt = DB::table('payment_receipts')->where('order_id', $id)->first();
        $this->assertSame([50000.0, 'bank_transfer', 'BDO', 'TXN-778', 0.0, 1], [(float) $receipt->amount, $receipt->payment_method, $receipt->bank, $receipt->reference_no, (float) $receipt->balance_after, (int) $receipt->issued_by]);
        $this->assertSame(50000.0, (float) DB::table('sales_transactions')->where('order_id', $id)->value('amount_paid'));
    }

    public function test_only_bdo_or_metrobank_bank_transfers_are_accepted(): void
    {
        $id = $this->order('for_delivery');
        $base = ['order_id' => $id, 'amount_paid' => 50000];

        foreach (['cash', 'gcash', 'ewallet', 'not_yet_paid'] as $m) {
            $this->postJson('/api/admin/transactions', $base + ['payment_method' => $m, 'bank' => 'BDO'])->assertStatus(422);
        }
        $this->postJson('/api/admin/transactions', $base + ['payment_method' => 'bank_transfer'])->assertStatus(422);
        $this->postJson('/api/admin/transactions', $base + ['payment_method' => 'bank_transfer', 'bank' => 'BPI'])->assertStatus(422);
        $this->postJson('/api/admin/transactions', $base + ['payment_method' => 'bank_transfer', 'bank' => 'BDO', 'payment_terms' => 'down_payment'])->assertStatus(422);
        $this->assertSame(0, DB::table('payment_receipts')->where('order_id', $id)->count());

        $this->postJson('/api/admin/transactions', $base + ['payment_method' => 'bank_transfer', 'bank' => 'Metrobank'])->assertSuccessful();
        $this->assertSame('Metrobank', DB::table('payment_receipts')->where('order_id', $id)->value('bank'));
    }

    public function test_marking_delivered_issues_the_invoice_with_no_earlier_payment(): void
    {
        $id = $this->order('packing');
        $t = $this->packedWithDelivery($id);

        $this->patchJson("/api/admin/delivery/{$t}/delivered")->assertOk();

        $invoice = DB::table('invoices')->where('order_id', $id)->first();
        $this->assertSame(['issued', 50000.0], [$invoice->status, (float) $invoice->total_amount]);
        $this->assertSame(now()->addDays(30)->toDateString(), substr((string) $invoice->due_date, 0, 10));
        $this->assertSame(0, DB::table('payment_receipts')->where('order_id', $id)->count());
        $this->assertTrue(DB::table('notifications')->where('order_id', $id)->where('user_id', 5)
            ->where('message', 'like', "{$invoice->invoice_number}%")->exists());
    }

    public function test_delivery_keeps_an_existing_invoice(): void
    {
        $id = $this->order('packing', ['order_type' => 'subcontract']);
        $t = $this->packedWithDelivery($id);
        $this->postJson("/api/admin/orders/{$id}/invoice")->assertCreated();

        $this->patchJson("/api/admin/delivery/{$t}/delivered")->assertOk();

        $this->assertSame(1, DB::table('invoices')->where('order_id', $id)->count());
    }

    public function test_delivery_without_an_agreed_total_issues_no_invoice(): void
    {
        $id = $this->order('packing', ['order_type' => 'subcontract', 'agreed_total' => null]);
        $t = $this->packedWithDelivery($id);

        $this->patchJson("/api/admin/delivery/{$t}/delivered")->assertOk();

        $this->assertSame('completed', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->assertSame(0, DB::table('invoices')->where('order_id', $id)->count());
    }
}
