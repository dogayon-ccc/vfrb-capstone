<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\UploadDisk;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Design Studio orders: one parent order, no uploaded reference, pair and garment roles decided by the server.
class StudioSetOrderTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->assertTestDatabase();
        DB::table('approved_set_pairs')->delete();
        DB::table('approved_set_pairs')->insert(['top_garment' => 'Blazer', 'bottom_garment' => 'Pantsuit Trousers', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function customer(): User
    {
        $u = User::create(['name' => 'Studio Test', 'email' => uniqid('studio').'@example.test', 'password' => bcrypt('secret-pass')]);
        $u->forceFill(['email_verified_at' => now()])->save();
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $u->assignRole('customer');

        return $u;
    }

    private function piece(string $garment, string $colour = '#323C5C'): array
    {
        return ['garment' => $garment, 'studio_config' => ['garment' => $garment, 'colors' => ['body' => $colour], 'previewPng' => 'data:image/png;base64,AAAA', 'uniformSet' => ['id' => 'forged']]];
    }

    private function set(string $top = 'Blazer', string $bottom = 'Pantsuit Trousers'): string
    {
        return json_encode(['pieces' => ['top' => $this->piece($top), 'bottom' => $this->piece($bottom, '#1A1918')]]);
    }

    private function body(array $over = []): array
    {
        return $over + ['studio_set' => $this->set(), 'size_matrix' => json_encode(['top' => ['M' => 100], 'bottom' => ['M' => 100]]), 'delivery_address' => 'Calamba, Laguna'];
    }

    private function orders(User $u): int
    {
        return DB::table('orders')->where('user_id', $u->getKey())->count();
    }

    public function test_a_studio_set_becomes_one_parent_order_that_keeps_both_pieces(): void
    {
        $u = $this->customer();
        $res = $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $this->body())->assertCreated();
        $id = $res->json('order.order_id');

        $row = DB::table('orders')->where('order_id', $id)->first();
        $this->assertSame(1, $this->orders($u));
        $this->assertNull($row->reference_validation_id);
        $this->assertNull($row->client_design_ref_file);
        $this->assertSame('Blazer + Pantsuit Trousers', $row->garment_type);
        $this->assertSame(100, (int) $row->quantity_ordered);
        $this->assertSame('pending', $row->status);
        $this->assertSame(['bottom', 'top'], DB::table('measurements')->where('order_id', $id)->distinct()->orderBy('piece')->pluck('piece')->all());
        $this->assertSame(0, DB::table('sales_transactions')->where('order_id', $id)->count());

        $cfg = json_decode($row->studio_config, true);
        $this->assertSame('Blazer', $cfg['garment']);
        $this->assertSame('set', $cfg['studioSet']['kind']);
        $this->assertSame('#323C5C', $cfg['studioSet']['pieces']['top']['config']['colors']['body']);
        $this->assertSame('Pantsuit Trousers', $cfg['studioSet']['pieces']['bottom']['garment']);
        $this->assertSame('#1A1918', $cfg['studioSet']['pieces']['bottom']['config']['colors']['body']);
        $this->assertArrayNotHasKey('previewPng', $cfg['studioSet']['pieces']['top']['config']);
        $this->assertArrayNotHasKey('uniformSet', $cfg['studioSet']['pieces']['top']['config']);
        $this->assertArrayNotHasKey('uniformSet', $cfg, 'a forged set id must not link this order to other orders');
    }

    public function test_each_piece_keeps_its_own_preview(): void
    {
        Storage::fake(UploadDisk::name());
        Storage::fake('public');
        $u = $this->customer();
        $png = fn (string $n) => UploadedFile::fake()->createWithContent($n, "\x89PNG\r\n\x1a\n0000");
        $res = $this->actingAs($u, 'sanctum')->post('/api/customer/orders', $this->body() + ['piece_previews' => ['top' => $png('t.png'), 'bottom' => $png('b.png')]], ['Accept' => 'application/json'])->assertCreated();
        $cfg = json_decode(DB::table('orders')->where('order_id', $res->json('order.order_id'))->value('studio_config'), true);
        $top = $cfg['studioSet']['pieces']['top']['preview'];
        $bottom = $cfg['studioSet']['pieces']['bottom']['preview'];
        $this->assertNotEmpty($top);
        $this->assertNotEmpty($bottom);
        $this->assertNotSame($top, $bottom);
        $this->assertSame($top, DB::table('orders')->where('order_id', $res->json('order.order_id'))->value('client_design_preview_file'));
    }

    public function test_a_pair_the_manager_has_not_approved_is_refused(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $this->body(['studio_set' => $this->set('Blazer', 'Jogger Scrub Pants')]))
            ->assertStatus(422)->assertJsonPath('errors.studio_set.0', fn ($m) => str_contains($m, 'not an approved VFRB set'));
        $this->assertSame(0, $this->orders($u));
    }

    public function test_the_client_cannot_name_a_garment_the_server_does_not_know_or_swap_the_roles(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => $this->set('Cape of Invisibility', 'Pantsuit Trousers')]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => $this->set('Pantsuit Trousers', 'Blazer')]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => json_encode(['pieces' => ['top' => $this->piece('Blazer')]])]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => json_encode(['pieces' => ['top' => ['garment' => 'Blazer'], 'bottom' => $this->piece('Pantsuit Trousers')]])]))->assertStatus(422);
        $this->assertSame(0, $this->orders($u));
    }

    public function test_a_dress_is_never_forced_into_a_two_piece_set_and_is_ordered_on_its_own(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => $this->set('Maternity Tunic Dress', 'Pantsuit Trousers')]))
            ->assertStatus(422)->assertJsonPath('errors.studio_set.0', fn ($m) => str_contains($m, 'ordered on its own'));
        $this->assertSame(0, $this->orders($u));

        $dress = ['studio_set' => json_encode(['pieces' => ['full' => $this->piece('Maternity Tunic Dress', '#1F2433')]]), 'size_matrix' => json_encode(['full' => ['M' => 60, 'L' => 40]])];
        $res = $this->postJson('/api/customer/orders', $this->body($dress))->assertCreated();
        $id = $res->json('order.order_id');
        $this->assertSame('Maternity Tunic Dress', DB::table('orders')->where('order_id', $id)->value('garment_type'));
        $this->assertSame(100, (int) DB::table('orders')->where('order_id', $id)->value('quantity_ordered'));
        $this->assertSame(['full'], DB::table('measurements')->where('order_id', $id)->distinct()->pluck('piece')->all());
        $cfg = json_decode(DB::table('orders')->where('order_id', $id)->value('studio_config'), true);
        $this->assertSame('single', $cfg['studioSet']['kind']);
    }

    public function test_a_dress_below_the_minimum_or_with_a_set_matrix_is_refused(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $dress = json_encode(['pieces' => ['full' => $this->piece('Belted Shift Dress')]]);
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => $dress, 'size_matrix' => json_encode(['full' => ['M' => 99]])]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['studio_set' => $dress]))->assertStatus(422);
        $this->assertSame(0, $this->orders($u));
    }

    public function test_quantity_rules_match_the_uploaded_reference_path(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $this->postJson('/api/customer/orders', $this->body(['size_matrix' => json_encode(['top' => ['M' => 99], 'bottom' => ['M' => 99]])]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['size_matrix' => json_encode(['top' => ['M' => 100], 'bottom' => ['M' => 120]])]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['size_matrix' => json_encode(['top' => ['XXXL' => 100], 'bottom' => ['M' => 100]])]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['quantity_ordered' => 150]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['preferred_date' => now()->addDay()->toDateString()]))->assertStatus(422);
        $this->assertSame(0, $this->orders($u));
    }

    public function test_the_same_design_cannot_be_submitted_twice(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $first = $this->postJson('/api/customer/orders', $this->body())->assertCreated();
        $this->postJson('/api/customer/orders', $this->body())->assertStatus(409)->assertJsonPath('order_id', $first->json('order.order_id'));
        $this->assertSame(1, $this->orders($u));
    }

    public function test_a_forged_reference_id_next_to_a_studio_design_still_needs_a_real_owned_reference(): void
    {
        $u = $this->customer();
        $other = $this->customer();
        $foreign = DB::table('reference_validations')->insertGetId([
            'user_id' => $other->getKey(), 'path' => 'design-refs/x.png', 'sha256' => str_repeat('a', 64), 'status' => 'accepted', 'reason' => 'test',
            'top_garment' => 'Blazer', 'bottom_garment' => 'Pantsuit Trousers', 'prompt_version' => 'set-2', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $this->body(['reference_validation_id' => $foreign]))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->body(['reference_validation_id' => 999999]))->assertStatus(422);
        $this->assertSame(0, $this->orders($u));
    }

    public function test_no_studio_design_and_no_reference_is_still_refused_and_anonymous_users_cannot_order(): void
    {
        $this->postJson('/api/customer/orders', $this->body())->assertUnauthorized();
        $u = $this->customer();
        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', ['garment_type' => 'Blazer', 'quantity_ordered' => 150, 'client_design_notes' => 'Navy blazer, white piping'])
            ->assertStatus(422)->assertJsonPath('errors.reference_validation_id.0', 'A validated uniform-set reference is required.');
        $this->assertSame(0, $this->orders($u));
    }

    public function test_staff_can_approve_a_studio_only_pair_and_the_order_is_not_blocked_for_quoting(): void
    {
        DB::table('approved_set_pairs')->delete();
        $m = User::create(['name' => 'Mgr', 'email' => uniqid('mgr').'@example.test', 'password' => bcrypt('secret-pass')]);
        $m->forceFill(['email_verified_at' => now()])->save();
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $m->assignRole('manager');
        $u = $this->customer();
        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $this->body())->assertStatus(422);
        $this->actingAs($m, 'sanctum')->postJson('/api/admin/set-pairs', ['top_garment' => 'Blazer', 'bottom_garment' => 'Pantsuit Trousers'])->assertCreated();
        $this->actingAs($m, 'sanctum')->postJson('/api/admin/set-pairs', ['top_garment' => 'Maternity Tunic Dress', 'bottom_garment' => 'Pantsuit Trousers'])->assertStatus(422);
        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $this->body())->assertCreated();
    }
}
