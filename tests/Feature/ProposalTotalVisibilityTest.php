<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

class ProposalTotalVisibilityTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
        DB::table('orders')->where('order_id', 9)->update(['status' => 'pending', 'proposal_status' => null, 'agreed_total' => null, 'promised_date' => null]);
    }

    private function customerOrder(int $as = 5): array
    {
        Sanctum::actingAs(User::findOrFail($as), ['*']);

        return $this->getJson('/api/customer/orders/9')->assertOk()->json('order');
    }

    public function test_the_customer_sees_the_quoted_total_only_while_a_proposal_is_open_or_accepted(): void
    {
        $this->assertNull($this->customerOrder()['proposal_total']);

        Sanctum::actingAs(User::findOrFail(1), ['*']);
        $this->postJson('/api/admin/orders/9/propose', ['total' => 12345.5, 'proposal_note' => 'Fabric is available; delivery date confirmed.'])->assertOk();
        $o = $this->customerOrder();
        $this->assertEquals(12345.5, $o['proposal_total']);
        foreach (['agreed_total', 'down_payment_amount', 'discount_rate', 'payment_terms'] as $k) { $this->assertArrayNotHasKey($k, $o); }

        DB::table('orders')->where('order_id', 9)->update(['proposal_status' => 'declined']);
        $this->assertNull($this->customerOrder()['proposal_total'], 'a declined proposal no longer shows a figure');
    }

    public function test_another_customer_cannot_read_the_quote(): void
    {
        DB::table('orders')->where('order_id', 9)->update(['proposal_status' => 'pending', 'agreed_total' => 999]);
        Sanctum::actingAs(User::findOrFail(6), ['*']);
        $this->getJson('/api/customer/orders/9')->assertNotFound();
    }
}
