<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Every customer billing read answers 200 (never 500) in each order state. Users: 1 = manager, 5 = customer. LOCAL database only.
class CustomerBillingEndpointsTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
    }

    private function order(string $status, array $over = []): int
    {
        return DB::table('orders')->insertGetId(array_merge([
            'user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 100,
            'order_type' => 'direct', 'status' => $status, 'qc_required' => 0, 'created_at' => now(), 'updated_at' => now(),
        ], $over), 'order_id');
    }

    public function test_billing_summary_is_200_for_a_pending_order_with_no_invoice(): void
    {
        $id = $this->order('pending');
        Sanctum::actingAs(User::findOrFail(5), ['*']);

        $this->getJson("/api/customer/orders/{$id}/billing")->assertOk()->assertJsonPath('invoice', null);
    }

    public function test_billing_summary_documents_and_profiles_work_after_delivery_and_payment(): void
    {
        $id = $this->order('for_delivery', ['agreed_total' => 50000, 'promised_date' => now()->addDays(14)->toDateString()]);
        DB::table('delivery_tracking')->insert(['order_id' => $id, 'delivery_method' => 'pickup', 'delivery_status' => 'preparing', 'updated_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs(User::findOrFail(1), ['*']);
        $this->postJson("/api/admin/orders/{$id}/invoice")->assertCreated();
        $this->postJson('/api/admin/transactions', ['order_id' => $id, 'amount_paid' => 50000, 'payment_method' => 'bank_transfer', 'bank' => 'BDO', 'reference_no' => 'T-1'])->assertCreated();

        Sanctum::actingAs(User::findOrFail(5), ['*']);
        $b = $this->getJson("/api/customer/orders/{$id}/billing")->assertOk();
        $this->assertSame('BDO', $b->json('receipts.0.bank'));
        $this->assertArrayNotHasKey('amount', $b->json('receipts.0'));
        $this->get("/api/customer/invoices/{$b->json('invoice.invoice_id')}/document?format=html")->assertOk();
        $this->get("/api/customer/invoices/{$b->json('invoice.invoice_id')}/document")->assertOk();
        $this->get("/api/customer/receipts/{$b->json('receipts.0.receipt_id')}/document?format=html")->assertOk();
        $this->get("/api/customer/receipts/{$b->json('receipts.0.receipt_id')}/document")->assertOk();
        $this->getJson('/api/customer/billing-profiles')->assertOk();
    }

    public function test_billing_of_another_customers_order_is_404_not_500(): void
    {
        $id = $this->order('pending', ['user_id' => 1]);
        Sanctum::actingAs(User::findOrFail(5), ['*']);

        $this->getJson("/api/customer/orders/{$id}/billing")->assertNotFound();
        $this->getJson('/api/customer/orders/999999999/billing')->assertNotFound();
    }

    public function test_a_payment_amount_with_more_than_two_decimals_or_absurd_size_is_refused_and_nothing_is_saved(): void
    {
        $id = $this->order('for_delivery', ['agreed_total' => 100, 'promised_date' => now()->addDays(14)->toDateString()]);
        Sanctum::actingAs(User::findOrFail(1), ['*']);

        foreach (['100.004', '100.001', '1e2x', '999999999.99', '-100', '0'] as $bad) {
            $this->postJson('/api/admin/transactions', ['order_id' => $id, 'amount_paid' => $bad, 'payment_method' => 'bank_transfer', 'bank' => 'BDO'])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('sales_transactions')->where('order_id', $id)->count());
        $this->assertSame(0, DB::table('payment_receipts')->where('order_id', $id)->count());
        $this->postJson('/api/admin/transactions', ['order_id' => $id, 'amount_paid' => '100.00', 'payment_method' => 'bank_transfer', 'bank' => 'BDO'])->assertCreated();
    }
}
