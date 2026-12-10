<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Quotations are typed by staff: the server adds the lines, keeps every revision, and reconciles billed units with physical pieces.
// Users: 1 = manager, 4 = station staff, 5 and 6 = customers. Order 2 belongs to customer 6.
class QuotationRevisionTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
    }

    private function as(int $user): void
    {
        Sanctum::actingAs(User::findOrFail($user), ['*']);
    }

    /** A pending order of 100 sets (200 pieces) owned by customer 5. */
    private function setOrder(): int
    {
        $id = DB::table('orders')->insertGetId([
            'user_id' => 5, 'garment_type' => 'Blazer + Pantsuit Trousers', 'color' => 'Navy', 'quantity_ordered' => 100, 'order_type' => 'direct',
            'status' => 'pending', 'qc_required' => 0, 'created_at' => now(), 'updated_at' => now(),
        ], 'order_id');
        foreach (['top', 'bottom'] as $piece) {
            DB::table('measurements')->insert(['user_id' => 5, 'order_id' => $id, 'type' => 'standard', 'size_label' => 'M', 'qty' => 100, 'piece' => $piece, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function propose(int $id, array $body)
    {
        $this->as(1);

        return $this->postJson("/api/admin/orders/{$id}/propose", $body + ['proposal_note' => 'Fabric in stock; two-piece set quoted per set.', 'promised_date' => now()->addDays(21)->toDateString()]);
    }

    public function test_a_manual_total_still_works_and_is_recorded_as_revision_one(): void
    {
        $id = $this->setOrder();

        $this->propose($id, ['total' => 48000])->assertOk()->assertJsonPath('quotation.revision', 1)->assertJsonPath('quotation.quotation_number', sprintf('QT-%04d-R1', $id));

        $this->assertSame('48000.00', DB::table('orders')->where('order_id', $id)->value('agreed_total'));
        $this->assertSame(0, DB::table('order_quotation_lines')->count());
        $this->assertSame([null, '48000.00'], [DB::table('order_quotations')->value('billable_unit'), DB::table('order_quotations')->value('subtotal')]);
    }

    public function test_itemized_set_lines_are_added_by_the_server_and_set_the_approved_total(): void
    {
        $id = $this->setOrder();

        $r = $this->propose($id, ['billable_unit' => 'set', 'lines' => [['description' => 'Blazer and trousers set', 'qty' => 100, 'unit_price' => '480.50']]])->assertOk();

        $this->assertSame('48050.00', DB::table('orders')->where('order_id', $id)->value('agreed_total'));
        $this->assertSame(['set', '48050.00', '0.00', '48050.00'], [$r->json('quotation.billable_unit'), $r->json('quotation.subtotal'), $r->json('quotation.discount_amount'), $r->json('quotation.total')]);
        $this->assertSame('48050.00', $r->json('quotation.lines.0.line_total'));
    }

    public function test_billing_200_pieces_instead_of_100_sets_is_accepted_but_150_sets_is_not(): void
    {
        $id = $this->setOrder();

        $this->propose($id, ['lines' => [['description' => 'Blazer', 'unit' => 'piece', 'qty' => 200, 'unit_price' => '240.25']]])->assertOk()->assertJsonPath('quotation.total', '48050.00');
        $this->propose($id, ['lines' => [['description' => 'Set', 'unit' => 'set', 'qty' => 150, 'unit_price' => '480.50']]])->assertStatus(422)->assertJsonPath('errors.lines.0', fn ($m) => str_contains($m, '150 set(s)') && str_contains($m, '200 physical piece(s)'));
        $this->assertSame(1, DB::table('order_quotations')->count());
    }

    public function test_a_typed_total_must_match_the_lines_and_a_discount_cannot_exceed_the_subtotal(): void
    {
        $id = $this->setOrder();
        $line = [['description' => 'Set', 'unit' => 'set', 'qty' => 100, 'unit_price' => '100.00']];

        $this->propose($id, ['lines' => $line, 'total' => 9999])->assertStatus(422)->assertJsonValidationErrors('total');
        $this->propose($id, ['lines' => $line, 'discount_amount' => '10000.01'])->assertStatus(422)->assertJsonValidationErrors('discount_amount');
        $r = $this->propose($id, ['lines' => $line, 'discount_amount' => '500.00', 'total' => '9500.00'])->assertOk();
        $this->assertSame(['10000.00', '500.00', '9500.00'], [$r->json('quotation.subtotal'), $r->json('quotation.discount_amount'), $r->json('quotation.total')]);
        $this->assertSame(1, DB::table('order_quotations')->count());
    }

    public function test_money_is_exact_to_the_centavo_and_odd_input_is_refused(): void
    {
        $id = $this->setOrder();
        $mk = fn (array $o) => $this->propose($id, ['lines' => [['description' => 'Set', 'unit' => 'set', 'qty' => 100, 'unit_price' => '19.99']]] + $o);

        $this->assertSame('1999.00', $mk([])->assertOk()->json('quotation.total'));
        foreach ([['unit_price' => '19.999'], ['unit_price' => '-5'], ['unit_price' => '0'], ['qty' => 0], ['qty' => '1.5'], ['unit' => 'dozen']] as $bad) {
            $this->propose($id, ['lines' => [array_merge(['description' => 'Set', 'unit' => 'set', 'qty' => 100, 'unit_price' => '19.99'], $bad)]])->assertStatus(422);
        }
        $this->propose($id, ['lines' => [['description' => 'Set', 'unit' => 'set', 'qty' => 100, 'unit_price' => '99999999.99']]])->assertStatus(422);
        $this->assertSame(1, DB::table('order_quotations')->count());
    }

    public function test_a_discount_or_unit_without_lines_is_refused(): void
    {
        $id = $this->setOrder();

        $this->propose($id, ['total' => 1000, 'discount_amount' => 50])->assertStatus(422);
        $this->propose($id, ['total' => 1000, 'billable_unit' => 'set'])->assertStatus(422);
        $this->assertSame(0, DB::table('order_quotations')->count());
    }

    public function test_every_revision_is_kept_and_the_customer_answer_closes_the_latest(): void
    {
        $id = $this->setOrder();
        $this->propose($id, ['total' => 50000])->assertOk();
        $this->propose($id, ['total' => 47000])->assertOk()->assertJsonPath('quotation.revision', 2);

        $this->as(1);
        $h = $this->getJson("/api/admin/orders/{$id}/quotations")->assertOk()->assertJsonPath('physical_pieces', 200)->assertJsonPath('quantity_ordered', 100)->assertJsonPath('approved_total', '47000.00');
        $this->assertSame(['superseded', 'sent'], [$h->json('quotations.1.status'), $h->json('quotations.0.status')]);

        $this->as(5);
        $this->postJson("/api/customer/orders/{$id}/decline", ['reason' => 'Too expensive for our budget'])->assertOk();
        $this->assertSame('declined', DB::table('order_quotations')->where('order_id', $id)->where('revision', 2)->value('status'));
        $this->assertSame('superseded', DB::table('order_quotations')->where('order_id', $id)->where('revision', 1)->value('status'));

        $this->propose($id, ['total' => 45000])->assertOk()->assertJsonPath('quotation.revision', 3);
        $this->as(5);
        $this->postJson("/api/customer/orders/{$id}/accept")->assertOk();
        $this->assertSame('accepted', DB::table('order_quotations')->where('order_id', $id)->where('revision', 3)->value('status'));
        $this->assertSame('45000.00', DB::table('orders')->where('order_id', $id)->value('agreed_total'));
    }

    public function test_an_expired_quotation_cannot_be_accepted(): void
    {
        $id = $this->setOrder();
        $this->propose($id, ['total' => 50000, 'valid_until' => now()->addDays(10)->toDateString()])->assertOk();
        $this->propose($id, ['total' => 50000, 'valid_until' => now()->toDateString()])->assertStatus(422);

        DB::table('order_quotations')->where('order_id', $id)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->as(5);
        $this->postJson("/api/customer/orders/{$id}/accept")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'expired'));
        $this->assertSame('pending', DB::table('orders')->where('order_id', $id)->value('status'));
    }

    public function test_only_the_owning_customer_and_managers_can_read_quotations(): void
    {
        $id = $this->setOrder();
        $this->propose($id, ['lines' => [['description' => 'Set', 'unit' => 'set', 'qty' => 100, 'unit_price' => '480.50']], 'proposal_note' => 'Internal reasoning stays in the note for the customer too.'])->assertOk();

        $this->as(5);
        $mine = $this->getJson("/api/customer/orders/{$id}/quotation")->assertOk()->json('quotation');
        $this->assertSame(['QT-'.sprintf('%04d', $id).'-R1', '48050.00'], [$mine['quotation_number'], $mine['total']]);
        $this->assertArrayNotHasKey('prepared_by', $mine);
        $this->assertArrayNotHasKey('approved_by', $mine);
        $this->getJson("/api/admin/orders/{$id}/quotations")->assertForbidden();
        $this->postJson("/api/admin/orders/{$id}/propose", ['total' => 1, 'proposal_note' => 'customer must not quote'])->assertForbidden();

        $this->as(6);
        $this->getJson("/api/customer/orders/{$id}/quotation")->assertNotFound();

        $this->as(4);
        $this->getJson("/api/admin/orders/{$id}/quotations")->assertForbidden();
    }
}
