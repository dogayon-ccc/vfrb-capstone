<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// The customer AI Materials API as documented in docs/AI_MATERIALS_API.md. A key added, renamed or dropped here is a contract change for the frontend.
class AiMaterialsContractTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
        config(['services.gemini.key_1' => 'k', 'services.gemini.key_2' => null, 'services.gemini.key_3' => null]);
        if (Schema::hasColumn('materials', 'ownership')) {
            DB::table('materials')->where('category', 'Fabric')->update(['ownership' => 'vfrb']);
        }
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'selections' => [['material_id' => 2, 'reason' => 'Durable fabric.']], 'narration' => 'Suits the polo.'])]]]]]])]);
        Sanctum::actingAs(User::findOrFail(5), ['*']);
    }

    private function generate(): array { return $this->postJson('/api/customer/ai/recommend-materials', ['order_id' => 9])->assertOk()->json(); }

    private function keys(array $a): array { $k = array_keys($a); sort($k); return $k; }

    public function test_recommend_response_shape(): void
    {
        $r = $this->generate();
        $this->assertSame(['materials', 'recommendation', 'source'], $this->keys($r));
        $this->assertContains($r['source'], ['ai', 'cache', 'catalog_default']);
        $line = $r['materials'][0];
        foreach (['rec_id', 'order_id', 'material_id', 'material_name', 'category', 'unit', 'ai_note', 'display_order', 'status', 'customer_accepted',
            'id', 'name', 'note', 'image_url', 'description', 'material_code', 'colour_match', 'spec_fit'] as $k) {
            $this->assertArrayHasKey($k, $line, "contract key {$k}");
        }
        $this->assertSame('pending', $line['status'], 'a new list always waits for the customer and staff');
        $this->assertFalse($line['customer_accepted']);
        foreach (['quantity', 'yardage', 'price', 'cost', 'unit_cost', 'quantity_in_stock', 'estimated_range'] as $k) {
            $this->assertArrayNotHasKey($k, $line, "AI output never carries {$k}");
        }
    }

    public function test_the_recommendation_never_touches_stock_price_or_the_order_state(): void
    {
        $before = [DB::table('materials')->sum('quantity_in_stock'), DB::table('orders')->where('order_id', 9)->first(['status', 'agreed_total', 'quantity_ordered'])];
        $this->generate();
        $after = [DB::table('materials')->sum('quantity_in_stock'), DB::table('orders')->where('order_id', 9)->first(['status', 'agreed_total', 'quantity_ordered'])];
        $this->assertEquals($before, $after);
    }

    public function test_show_for_order_shape(): void
    {
        $this->generate();
        $rec = $this->getJson('/api/customer/orders/9/ai-recommendation')->assertOk()->json('recommendation');
        $this->assertSame(['customer_accepted', 'materials_json', 'notes', 'rec_id', 'source', 'status'], $this->keys($rec));
        $this->assertSame('ready', $rec['status']);
    }

    public function test_catalog_lists_only_identity_fields(): void
    {
        $rows = $this->getJson('/api/customer/materials-catalog')->assertOk()->json('materials');
        $this->assertNotEmpty($rows);
        $this->assertSame(['category', 'image_url', 'material_id', 'material_name', 'unit'], $this->keys($rows[0]));
    }

    public function test_the_first_answer_wins_and_a_conflicting_second_answer_is_reported_honestly(): void
    {
        $this->generate();
        $this->postJson('/api/customer/orders/9/accept-materials', [])->assertOk()->assertJsonPath('already_accepted', false);
        $this->postJson('/api/customer/orders/9/accept-materials', [])->assertOk()->assertJsonPath('already_accepted', true);

        $this->postJson('/api/customer/orders/9/reject-materials', [])->assertStatus(409)->assertJsonPath('materials_accepted', true)->assertJsonPath('already_accepted', true);
        $this->assertSame('accepted', DB::table('material_recommendations')->where('order_id', 9)->value('status'));
    }

    public function test_accepting_after_declining_does_not_claim_acceptance(): void
    {
        $this->generate();
        $this->postJson('/api/customer/orders/9/reject-materials', [])->assertOk();
        $this->postJson('/api/customer/orders/9/reject-materials', [])->assertOk()->assertJsonPath('already_rejected', true);

        $this->postJson('/api/customer/orders/9/accept-materials', [])->assertStatus(409)->assertJsonPath('materials_accepted', false)->assertJsonPath('already_rejected', true);
        $this->assertSame('rejected', DB::table('material_recommendations')->where('order_id', 9)->value('status'));
    }

    public function test_answering_with_no_list_is_an_error_not_a_success(): void
    {
        DB::table('material_recommendations')->where('order_id', 9)->delete();
        $this->postJson('/api/customer/orders/9/accept-materials', [])->assertStatus(422);
        $this->postJson('/api/customer/orders/9/reject-materials', [])->assertStatus(422);
    }

    public function test_errors_and_access(): void
    {
        $this->postJson('/api/customer/ai/recommend-materials', [])->assertStatus(422)->assertJsonValidationErrors('order_id');
        Sanctum::actingAs(User::findOrFail(6), ['*']);
        $this->postJson('/api/customer/ai/recommend-materials', ['order_id' => 9])->assertNotFound();
        $this->getJson('/api/customer/orders/9/ai-recommendation')->assertNotFound();
        Sanctum::actingAs(User::findOrFail(1), ['*']);
        $this->postJson('/api/customer/ai/recommend-materials', ['order_id' => 9])->assertForbidden();
    }
}
