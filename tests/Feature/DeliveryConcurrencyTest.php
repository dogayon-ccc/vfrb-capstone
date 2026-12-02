<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

class DeliveryConcurrencyTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
        Sanctum::actingAs(User::findOrFail(1), ['*']);
    }

    private function order(): int
    {
        return DB::table('orders')->insertGetId([
            'user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 10,
            'order_type' => 'direct', 'status' => 'for_delivery', 'qc_required' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ], 'order_id');
    }

    public function test_one_order_gets_one_delivery_record(): void
    {
        $o = $this->order();
        $body = ['order_id' => $o, 'delivery_method' => 'pickup'];

        $this->postJson('/api/admin/delivery', $body)->assertStatus(201);
        $this->postJson('/api/admin/delivery', $body)->assertStatus(409);

        $this->assertSame(1, DB::table('delivery_tracking')->where('order_id', $o)->count());
    }

    public function test_a_delivery_being_updated_elsewhere_is_not_changed_by_a_second_request(): void
    {
        $o = $this->order();
        $t = DB::table('delivery_tracking')->insertGetId([
            'order_id' => $o, 'delivery_method' => 'pickup', 'delivery_status' => 'preparing',
            'updated_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], 'tracking_id');

        $held = Cache::lock("vfrb:delivery:{$t}", 30);
        $this->assertTrue($held->get());
        try {
            $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'in_transit'])->assertStatus(409);
        } finally {
            $held->release();
        }

        $this->assertSame('preparing', DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivery_status'));
    }

    public function test_the_lock_is_released_after_each_update(): void
    {
        $o = $this->order();
        $t = DB::table('delivery_tracking')->insertGetId([
            'order_id' => $o, 'delivery_method' => 'pickup', 'delivery_status' => 'preparing',
            'updated_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], 'tracking_id');

        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'preparing'])->assertOk();
        $lock = Cache::lock("vfrb:delivery:{$t}", 5);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_the_database_refuses_a_second_delivery_row_for_one_order(): void
    {
        $o = $this->order();
        $row = ['order_id' => $o, 'delivery_method' => 'pickup', 'delivery_status' => 'preparing', 'created_at' => now(), 'updated_at' => now()];
        DB::table('delivery_tracking')->insert($row);

        $this->assertSame(0, DB::table('delivery_tracking')->insertOrIgnore($row));
        $this->assertSame(1, DB::table('delivery_tracking')->where('order_id', $o)->count());
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::transaction(fn () => DB::table('delivery_tracking')->insert($row));
    }
}
