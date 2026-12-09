<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// A pending order is confirmed only with a promised date at least 7 days out (the date a proposal sets); both confirm routes refuse otherwise with 422 and say why. Users: 1 = manager, 5 = customer.
class OrderConfirmPromisedDateTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
        Sanctum::actingAs(User::findOrFail(1), ['*']);
    }

    private function pending(?string $promised): int
    {
        return DB::table('orders')->insertGetId([
            'user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 100, 'order_type' => 'direct',
            'status' => 'pending', 'qc_required' => 0, 'promised_date' => $promised, 'created_at' => now(), 'updated_at' => now(),
        ], 'order_id');
    }

    public function test_a_pending_order_with_no_proposal_is_refused_on_both_routes_and_stays_pending(): void
    {
        $id = $this->pending(null);

        $this->patchJson("/api/admin/orders/{$id}/confirm")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'send the customer a proposal first'));
        $this->patchJson("/api/admin/orders/{$id}", ['status' => 'confirmed'])->assertStatus(422);
        $this->assertSame('pending', DB::table('orders')->where('order_id', $id)->value('status'));
    }

    public function test_a_promised_date_under_seven_days_is_refused(): void
    {
        $id = $this->pending(now()->addDays(3)->toDateString());

        $this->patchJson("/api/admin/orders/{$id}/confirm")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'at least 7 days'));
    }

    public function test_a_promised_date_seven_days_out_confirms_into_pattern_and_a_second_confirm_is_a_422(): void
    {
        $id = $this->pending(now()->addDays(7)->toDateString());

        $this->patchJson("/api/admin/orders/{$id}/confirm")->assertOk();
        $this->assertSame('pattern', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->patchJson("/api/admin/orders/{$id}/confirm")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'only pending orders'));
    }
}
