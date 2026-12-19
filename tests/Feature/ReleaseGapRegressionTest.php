<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProductionStageService;
use App\Support\UploadDisk;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Release-gap regressions: customer isolation across every order-linked endpoint, the legacy Admin/OrderWizard payload,
// and the set-versus-piece arithmetic of a real Studio submission. Customers 5 and 6 and manager 1 come from FixtureActors.
class ReleaseGapRegressionTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private User $a;

    private User $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
        Storage::fake(UploadDisk::name());
        $this->a = User::findOrFail(5);
        $this->b = User::findOrFail(6);
    }

    private function pieceJson(string $garment): array
    {
        return ['garment' => $garment, 'studio_config' => ['garment' => $garment, 'colors' => ['body' => '#323C5C']]];
    }

    private function studioBody(int $tops = 100, int $bottoms = 100): array
    {
        return [
            'studio_set' => json_encode(['pieces' => ['top' => $this->pieceJson('Barong Shirt'), 'bottom' => $this->pieceJson("Men's Slacks")]]),
            'size_matrix' => json_encode(['top' => ['M' => $tops], 'bottom' => ['M' => $bottoms]]),
            'quantity_ordered' => $tops, 'delivery_method' => 'pickup',
        ];
    }

    private function approvePair(): void
    {
        DB::table('approved_set_pairs')->delete();
        DB::table('approved_set_pairs')->insert(['top_garment' => 'Barong Shirt', 'bottom_garment' => "Men's Slacks", 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Customer A's order with an invoice, receipt, quotation, QC rows and a delivery record. Returns [order_id, invoice_id, receipt_id, tracking_id]. */
    private function ownedOrderWithPaperwork(): array
    {
        $id = DB::table('orders')->insertGetId([
            'user_id' => $this->a->getKey(), 'garment_type' => 'Barong Shirt + Men\'s Slacks', 'quantity_ordered' => 100, 'order_type' => 'direct',
            'status' => 'for_delivery', 'agreed_total' => 50000, 'delivery_address' => 'Calamba', 'created_at' => now(), 'updated_at' => now(),
        ], 'order_id');
        $invoice = DB::table('invoices')->insertGetId(['order_id' => $id, 'invoice_number' => 'INV-RG-'.$id, 'billed_to_name' => 'A', 'total_amount' => 50000, 'issued_at' => now(), 'issued_by' => 1], 'invoice_id');
        $receipt = DB::table('payment_receipts')->insertGetId(['order_id' => $id, 'receipt_number' => 'R-RG-'.$id, 'amount' => 50000, 'payment_method' => 'bank_transfer', 'balance_after' => 0, 'paid_at' => now(), 'issued_by' => 1], 'receipt_id');
        DB::table('order_quotations')->insert(['order_id' => $id, 'revision' => 1, 'quotation_number' => 'Q-RG-'.$id, 'subtotal' => 50000, 'total' => 50000]);
        $tracking = DB::table('delivery_tracking')->insertGetId(['order_id' => $id, 'delivery_method' => 'vfrb_deliver', 'delivery_status' => 'in_transit', 'updated_by' => 1, 'created_at' => now(), 'updated_at' => now()], 'tracking_id');

        return [$id, $invoice, $receipt, $tracking];
    }

    public function test_another_customer_cannot_read_any_order_linked_record(): void
    {
        [$id, $invoice, $receipt] = $this->ownedOrderWithPaperwork();
        $this->actingAs($this->b, 'sanctum');

        foreach (["/api/customer/orders/{$id}", "/api/customer/orders/{$id}/billing", "/api/customer/orders/{$id}/quotation", "/api/customer/delivery/{$id}",
            "/api/customer/invoices/{$invoice}/document", "/api/customer/receipts/{$receipt}/document", "/api/customer/messages/{$id}"] as $url) {
            $r = $this->getJson($url);
            $this->assertContains($r->status(), [403, 404], "{$url} answered {$r->status()} to a different customer");
            $this->assertStringNotContainsString("INV-RG-{$id}", $r->getContent(), "{$url} leaked the invoice number");
        }
        $listed = array_column($this->getJson('/api/customer/orders')->json('data'), 'order_id');
        $this->assertNotContains($id, array_map('intval', $listed), 'the other customer must not see this order in a list');
    }

    public function test_the_owner_reads_the_wrapped_detail_without_money_fields(): void
    {
        [$id] = $this->ownedOrderWithPaperwork();
        DB::table('orders')->where('order_id', $id)->update(['status' => 'sewing', 'discount_rate' => 5, 'payment_method' => 'bank_transfer']);

        $r = $this->actingAs($this->a, 'sanctum')->getJson("/api/customer/orders/{$id}")->assertOk()
            ->assertJsonStructure(['order' => ['order_id', 'status'], 'recommendations', 'recommendation_source', 'production_stages']);
        $this->assertSame('in_production', $r->json('order.status'), 'stage names stay inside VFRB');
        foreach (['agreed_total', 'discount_rate', 'discount_pct', 'down_payment_amount', 'payment_method', 'payment_terms', 'qc_required', 'qc_passed_at'] as $field) {
            $this->assertArrayNotHasKey($field, $r->json('order'), "{$field} must not reach the customer");
        }
    }

    public function test_a_customer_cannot_use_the_admin_delivery_or_billing_routes(): void
    {
        [$id, $invoice, , $tracking] = $this->ownedOrderWithPaperwork();
        $this->actingAs($this->a, 'sanctum');

        $this->patchJson("/api/admin/delivery/{$tracking}/status", ['delivery_status' => 'delivered', 'delivered_qty' => 100])->assertForbidden();
        $this->getJson("/api/admin/delivery/{$tracking}")->assertForbidden();
        $this->patchJson("/api/admin/invoices/{$invoice}/mark-paid", [])->assertForbidden();
        $this->getJson("/api/admin/orders/{$id}/quotations")->assertForbidden();
        $this->assertSame(0, (int) DB::table('delivery_tracking')->where('tracking_id', $tracking)->value('delivered_qty'));
    }

    public function test_the_legacy_order_wizard_payload_is_rejected_and_creates_nothing(): void
    {
        $this->approvePair();
        $before = DB::table('orders')->count();

        $this->actingAs($this->a, 'sanctum')->postJson('/api/customer/orders', [
            'garment_type' => 'Barong Shirt', 'collar_type' => 'Mandarin', 'sleeve_type' => 'Long', 'color' => 'Cream', 'quantity_ordered' => 300,
            'client_design_notes' => 'Legacy flat payload, no studio_set and no reference_validation_id.',
        ])->assertStatus(422)->assertJsonValidationErrors(['reference_validation_id']);

        $this->assertSame($before, DB::table('orders')->count());
    }

    public function test_manager_only_fields_are_refused_on_a_customer_studio_submission(): void
    {
        $this->approvePair();
        $before = DB::table('orders')->count();

        $this->actingAs($this->a, 'sanctum')->postJson('/api/customer/orders', $this->studioBody() + ['status' => 'confirmed', 'agreed_total' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['status', 'agreed_total']);
        $this->assertSame($before, DB::table('orders')->count());
    }

    public function test_the_unit_of_every_quantity_for_100_sets_is_100_billed_and_200_physical_pieces(): void
    {
        $this->approvePair();

        $r = $this->actingAs($this->a, 'sanctum')->postJson('/api/customer/orders', $this->studioBody())->assertStatus(201);
        $id = (int) $r->json('order.order_id');

        $this->assertSame(100, (int) DB::table('orders')->where('order_id', $id)->value('quantity_ordered'), 'quantity_ordered is billed sets');
        $perPiece = [];
        foreach (DB::table('measurements')->where('order_id', $id)->get(['piece', 'qty']) as $row) {
            $perPiece[$row->piece] = ($perPiece[$row->piece] ?? 0) + (int) $row->qty;
        }
        ksort($perPiece);
        $this->assertSame(['bottom' => 100, 'top' => 100], $perPiece);
        $this->assertSame(200, ProductionStageService::physicalPieces($id), 'physical pieces = tops + bottoms');
        $this->assertSame('Barong Shirt + Men\'s Slacks', DB::table('orders')->where('order_id', $id)->value('garment_type'));
        $this->assertSame(['top' => ['M' => 100], 'bottom' => ['M' => 100]], $this->actingAs($this->a, 'sanctum')->getJson("/api/customer/orders/{$id}")->json('order.size_matrix'));
    }

    public function test_an_unapproved_pair_is_refused_after_the_minimum_passes_and_creates_nothing(): void
    {
        DB::table('approved_set_pairs')->delete();
        $before = DB::table('orders')->count();

        foreach ([[99, 99, 'size_matrix'], [100, 100, 'studio_set'], [300, 300, 'studio_set'], [300, 100, 'size_matrix']] as [$t, $b, $key]) {
            $this->actingAs($this->a, 'sanctum')->postJson('/api/customer/orders', $this->studioBody($t, $b))->assertStatus(422)->assertJsonValidationErrors([$key]);
        }
        $this->assertSame($before, DB::table('orders')->count());
    }

    public function test_a_single_dress_counts_pieces_not_sets(): void
    {
        $r = $this->actingAs($this->a, 'sanctum')->postJson('/api/customer/orders', [
            'studio_set' => json_encode(['pieces' => ['full' => $this->pieceJson('Belted Shift Dress')]]),
            'size_matrix' => json_encode(['full' => ['M' => 100]]), 'quantity_ordered' => 100, 'delivery_method' => 'pickup',
        ])->assertStatus(201);

        $this->assertSame(100, ProductionStageService::physicalPieces((int) $r->json('order.order_id')));
    }
}
