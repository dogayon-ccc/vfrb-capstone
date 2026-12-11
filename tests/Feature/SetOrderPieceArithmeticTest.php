<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// A set order is billed in sets but produced and delivered in physical pieces: 100 sets = 200 pieces. Users: 1 = manager, 5 = customer.
class SetOrderPieceArithmeticTest extends TestCase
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

    private function finishEveryStage(int $id, int $pieces): void
    {
        foreach (['pattern', 'cutting', 'segregation', 'sewing', 'qc', 'pressing', 'packing'] as $stage) {
            DB::table('order_production_tracking')->insert(['order_id' => $id, 'stage' => $stage, 'qty_target' => $pieces, 'qty_completed' => $pieces, 'updated_by' => 4, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('daily_output_logs')->insert(['order_id' => $id, 'stage' => $stage, 'logged_by' => 4, 'qty_m' => $pieces, 'log_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** One parent order of 100 sets (top M 100, bottom M 100) with all 200 pieces packed; returns [order_id, tracking_id]. */
    private function packedSetOrder(): array
    {
        $id = DB::table('orders')->insertGetId([
            'user_id' => 5, 'garment_type' => 'Blazer + Pantsuit Trousers', 'color' => 'Navy', 'quantity_ordered' => 100, 'order_type' => 'direct',
            'status' => 'for_delivery', 'qc_required' => 0, 'agreed_total' => 50000, 'promised_date' => now()->addDays(14)->toDateString(),
            'delivery_address' => 'Calamba, Laguna', 'created_at' => now(), 'updated_at' => now(),
        ], 'order_id');
        foreach (['top', 'bottom'] as $piece) {
            DB::table('measurements')->insert(['user_id' => 5, 'order_id' => $id, 'type' => 'standard', 'size_label' => 'M', 'qty' => 100, 'piece' => $piece, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->finishEveryStage($id, 200);
        $t = DB::table('delivery_tracking')->insertGetId([
            'order_id' => $id, 'delivery_method' => 'vfrb_deliver', 'delivery_address' => 'Calamba, Laguna', 'delivery_status' => 'in_transit',
            'updated_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], 'tracking_id');

        return [$id, $t];
    }

    public function test_delivering_half_of_the_pieces_of_a_set_order_does_not_close_it(): void
    {
        [$id, $t] = $this->packedSetOrder();

        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertOk();

        $this->assertSame('for_delivery', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->assertSame(100, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
        $this->assertSame(0, DB::table('invoices')->where('order_id', $id)->count());
    }

    public function test_delivering_all_200_pieces_closes_the_order_with_the_piece_count(): void
    {
        [$id, $t] = $this->packedSetOrder();

        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertOk();
        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertOk();

        $this->assertSame('completed', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->assertSame(200, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
        $this->assertSame(100, (int) DB::table('orders')->where('order_id', $id)->value('quantity_ordered'));
    }

    public function test_several_partial_deliveries_accumulate_and_only_the_last_one_closes_the_order(): void
    {
        [$id, $t] = $this->packedSetOrder();
        $url = "/api/admin/delivery/{$t}/status";

        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 60])->assertOk();
        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 70])->assertOk();
        $this->assertSame(130, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
        $this->assertSame('for_delivery', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->assertSame(0, DB::table('invoices')->where('order_id', $id)->count());

        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 70])->assertOk();
        $this->assertSame(200, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
        $this->assertSame('completed', DB::table('orders')->where('order_id', $id)->value('status'));
    }

    public function test_delivering_more_than_is_left_is_refused_and_delivered_qty_never_exceeds_the_pieces(): void
    {
        [$id, $t] = $this->packedSetOrder();
        $url = "/api/admin/delivery/{$t}/status";

        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 150])->assertOk();
        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 51])->assertStatus(422);
        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 0])->assertStatus(422);
        $this->assertSame(150, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
        $this->assertSame('for_delivery', DB::table('orders')->where('order_id', $id)->value('status'));
    }

    public function test_a_repeated_idempotency_key_does_not_count_a_partial_delivery_twice(): void
    {
        [$id, $t] = $this->packedSetOrder();
        $url = "/api/admin/delivery/{$t}/status";
        $body = ['delivery_status' => 'delivered', 'delivered_qty' => 100, 'idempotency_key' => 'click-1'];

        $first = $this->patchJson($url, $body)->assertOk()->json();
        $second = $this->patchJson($url, $body)->assertOk()->json();

        $this->assertSame($first, $second);
        $this->assertSame(100, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
        $this->assertSame('for_delivery', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->assertSame(0, DB::table('invoices')->where('order_id', $id)->count());

        $this->patchJson($url, array_merge($body, ['idempotency_key' => 'click-2']))->assertOk();
        $this->assertSame('completed', DB::table('orders')->where('order_id', $id)->value('status'));
    }

    public function test_reusing_a_key_for_a_different_quantity_is_refused_not_replayed(): void
    {
        [$id, $t] = $this->packedSetOrder();
        $url = "/api/admin/delivery/{$t}/status";

        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 60, 'idempotency_key' => 'k1'])->assertOk();
        $this->patchJson($url, ['delivery_status' => 'delivered', 'delivered_qty' => 70, 'idempotency_key' => 'k1'])->assertStatus(409);

        $this->assertSame(60, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
    }

    public function test_a_plain_garment_order_still_closes_when_its_quantity_is_delivered(): void
    {
        $id = DB::table('orders')->insertGetId([
            'user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 100, 'order_type' => 'direct',
            'status' => 'for_delivery', 'qc_required' => 0, 'agreed_total' => 50000, 'delivery_address' => 'Calamba, Laguna', 'created_at' => now(), 'updated_at' => now(),
        ], 'order_id');
        $this->finishEveryStage($id, 100);
        $t = DB::table('delivery_tracking')->insertGetId(['order_id' => $id, 'delivery_method' => 'vfrb_deliver', 'delivery_address' => 'Calamba, Laguna', 'delivery_status' => 'in_transit', 'updated_by' => 1, 'created_at' => now(), 'updated_at' => now()], 'tracking_id');

        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertOk();

        $this->assertSame('completed', DB::table('orders')->where('order_id', $id)->value('status'));
        $this->assertSame(100, (int) DB::table('delivery_tracking')->where('tracking_id', $t)->value('delivered_qty'));
    }

    public function test_delivery_payloads_carry_the_physical_piece_count_next_to_the_billed_quantity(): void
    {
        [$id, $t] = $this->packedSetOrder();

        $this->getJson("/api/admin/delivery/{$t}")->assertOk()->assertJsonPath('quantity_ordered', 100)->assertJsonPath('physical_pieces', 200);
        $row = collect($this->getJson('/api/admin/delivery?per_page=100')->assertOk()->json('data'))->firstWhere('order_id', $id);
        $this->assertSame([100, 200], [$row['quantity_ordered'], $row['physical_pieces']]);
    }

    public function test_the_invoice_of_a_set_order_bills_sets_and_lists_every_piece(): void
    {
        [$id, $t] = $this->packedSetOrder();
        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertOk();
        $this->patchJson("/api/admin/delivery/{$t}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertOk();
        $invoiceId = DB::table('invoices')->where('order_id', $id)->value('invoice_id');

        $html = $this->get("/api/admin/invoices/{$invoiceId}/document?format=html")->assertOk()->getContent();

        $this->assertStringContainsString('Unit price (per set)', $html);
        $this->assertStringContainsString('Total (100 sets)', $html);
        $this->assertMatchesRegularExpression('/Total pieces<\/td><td class="num"[^>]*>200 pcs/', $html);
        $this->assertStringNotContainsString('Down payment paid', $html);
    }

    public function test_reports_count_physical_pieces_for_set_and_plain_orders(): void
    {
        Cache::forget('admin_reports_index');
        DB::table('orders')->where('order_id', '>', 0)->update(['status' => 'cancelled']);
        $this->packedSetOrder(); // 100 sets = 200 pieces, status for_delivery
        DB::table('orders')->insert(['user_id' => 5, 'garment_type' => 'Polo Shirt', 'color' => 'Navy', 'quantity_ordered' => 30, 'order_type' => 'direct', 'status' => 'for_delivery', 'qc_required' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->getJson('/api/admin/reports')->assertOk();
        $direct = collect($r->json('order_type_breakdown'))->firstWhere('order_type', 'direct');
        $this->assertSame(230, (int) $direct['total_pieces']);
        $expected = DB::table('orders')->where('created_at', '>=', now()->subMonths(6))->pluck('order_id')->sum(fn ($o) => \App\Services\ProductionStageService::physicalPieces((int) $o));
        $this->assertSame($expected, (int) collect($r->json('order_trends'))->sum('pieces'));
        Cache::forget('admin_reports_index');
    }
}
