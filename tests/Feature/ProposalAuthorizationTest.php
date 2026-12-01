<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

class ProposalAuthorizationTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private const NOTE = 'Fabric is available and the delivery date is confirmed.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
        DB::table('orders')->where('order_id', 9)->update(['status' => 'pending', 'proposal_status' => 'pending', 'agreed_total' => 5000, 'promised_date' => now()->addDays(20)->toDateString(), 'proposal_note' => self::NOTE]);
    }

    private function as(int $id): void { Sanctum::actingAs(User::findOrFail($id), ['*']); }

    private function state(): array { return (array) DB::table('orders')->where('order_id', 9)->first(['status', 'proposal_status', 'agreed_total']); }

    public function test_only_a_manager_can_send_a_proposal(): void
    {
        foreach ([5, 6, 4] as $who) {
            $this->as($who);
            $this->postJson('/api/admin/orders/9/propose', ['total' => 1, 'proposal_note' => self::NOTE])->assertForbidden();
        }
        $this->assertEquals(5000, $this->state()['agreed_total']);
    }

    public function test_a_customer_can_only_answer_a_proposal_on_their_own_order(): void
    {
        $this->as(6);
        $this->postJson('/api/customer/orders/9/accept')->assertNotFound();
        $this->postJson('/api/customer/orders/9/decline', ['reason' => 'The total is above our budget.'])->assertNotFound();
        $this->assertSame(['pending', 'pending'], [$this->state()['status'], $this->state()['proposal_status']]);
    }

    public function test_staff_and_managers_cannot_answer_for_the_customer(): void
    {
        foreach ([1, 4] as $who) {
            $this->as($who);
            $this->postJson('/api/customer/orders/9/accept')->assertForbidden();
        }
        $this->assertSame('pending', $this->state()['proposal_status']);
    }

    public function test_a_declined_proposal_cannot_be_accepted_afterwards(): void
    {
        $this->as(5);
        $this->postJson('/api/customer/orders/9/decline', ['reason' => 'The total is above our budget.'])->assertOk();
        $this->postJson('/api/customer/orders/9/accept')->assertStatus(422);
        $this->assertSame('declined', $this->state()['proposal_status']);
        $this->assertSame('pending', $this->state()['status']);
    }
}
