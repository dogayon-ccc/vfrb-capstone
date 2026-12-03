<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StudioSet;
use App\Support\UploadDisk;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Support\FixtureActors;
use Tests\TestCase;

// Server-side hardening shared by the Studio order path and the uploaded-reference order path.
//
// Limit of the concurrency tests: PHPUnit runs one process and CACHE_STORE=array, so two requests never truly overlap.
// These tests prove the lock's lifetime, the check made while holding it, and the release; the atomicity itself
// belongs to the production cache store (database locks), which is not exercised here.
class OrderSubmissionHardeningTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    private const BYTES = "\x89PNG\r\n\x1a\n0000";

    private string $tz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFixtureActors();
        $this->tz = date_default_timezone_get();
        Storage::fake(UploadDisk::name());
        DB::table('approved_set_pairs')->delete();
        foreach ([['Blazer', 'Pantsuit Trousers'], ['Scrub Top', 'Scrub Pants']] as [$t, $b]) {
            DB::table('approved_set_pairs')->insert(['top_garment' => $t, 'bottom_garment' => $b, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->tz);
        parent::tearDown();
    }

    private function customer(): User
    {
        $u = User::create(['name' => 'Hardening Test', 'email' => uniqid('hard').'@example.test', 'password' => bcrypt('secret-pass')]);
        $u->forceFill(['email_verified_at' => now()])->save();
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $u->assignRole('customer');

        return $u;
    }

    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::BYTES);
    }

    private function studioSet(array $topCfg = []): string
    {
        $piece = fn (string $g, array $extra = []) => ['garment' => $g, 'studio_config' => ['garment' => $g, 'colors' => ['body' => '#323C5C']] + $extra];

        return json_encode(['pieces' => ['top' => $piece('Blazer', $topCfg), 'bottom' => $piece('Pantsuit Trousers')]]);
    }

    private function studio(array $over = []): array
    {
        return $over + ['studio_set' => $this->studioSet(), 'size_matrix' => json_encode(['top' => ['M' => 100], 'bottom' => ['M' => 100]]), 'delivery_address' => 'Calamba, Laguna'];
    }

    private function validation(User $u): int
    {
        $path = 'design-refs/hard-'.uniqid().'.png';
        Storage::disk(UploadDisk::name())->put($path, self::BYTES);

        return DB::table('reference_validations')->insertGetId([
            'user_id' => $u->getKey(), 'path' => $path, 'sha256' => hash('sha256', self::BYTES), 'status' => 'accepted', 'reason' => 'test',
            'top_garment' => 'Scrub Top', 'bottom_garment' => 'Scrub Pants', 'prompt_version' => 'set-2', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function upload(User $u, array $over = []): array
    {
        return $over + ['reference_validation_id' => $this->validation($u), 'size_matrix' => json_encode(['top' => ['M' => 100], 'bottom' => ['L' => 100]]), 'delivery_address' => 'Calamba, Laguna'];
    }

    private function orders(User $u): int
    {
        return DB::table('orders')->where('user_id', $u->getKey())->count();
    }

    private function previews(): array
    {
        return Storage::disk(UploadDisk::name())->allFiles('design-previews');
    }

    // Same formulas as OrderController::storeStudioOrder; a change there fails these tests on purpose.
    private function studioKeys(User $u, array $body): array
    {
        $dedupe = 'studio-order:'.$u->getKey().':'.sha1($body['studio_set'].'|'.$body['size_matrix']);

        return [$dedupe, 'order-submit:'.$u->getKey().':studio:'.sha1($dedupe)];
    }

    /** Makes the order's measurement insert fail once armed, which rolls the transaction back. */
    private function failMeasurementInserts(): \Closure
    {
        $armed = true;
        DB::listen(function ($q) use (&$armed) {
            if ($armed && str_starts_with(strtolower(ltrim($q->sql)), 'insert') && str_contains($q->sql, 'measurements')) {
                throw new \RuntimeException('forced failure');
            }
        });

        return function () use (&$armed) { $armed = false; };
    }

    // ── 1. Reserved keys and garment identity ────────────────────────────────────────

    public function test_studio_order_ignores_forged_set_keys_and_takes_the_garment_from_the_server(): void
    {
        $u = $this->customer();
        $forged = ['studioSet' => ['kind' => 'forged', 'pieces' => ['top' => ['preview' => 'design-refs/someone-elses.png']]], 'uniformSet' => ['id' => 'forged'], 'garment' => 'Scrub Top'];
        $body = $this->studio(['studio_set' => $this->studioSet($forged)]);
        $id = $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $body)->assertCreated()->json('order.order_id');

        $cfg = json_decode(DB::table('orders')->where('order_id', $id)->value('studio_config'), true);
        $this->assertSame('set', $cfg['studioSet']['kind']);
        $this->assertNull($cfg['studioSet']['pieces']['top']['preview'], 'no preview path may come from the client');
        $this->assertSame('Blazer', $cfg['garment']);
        $this->assertSame('Blazer', $cfg['studioSet']['pieces']['top']['config']['garment']);
        $this->assertSame('Pantsuit Trousers', $cfg['studioSet']['pieces']['bottom']['config']['garment']);
        $this->assertArrayNotHasKey('uniformSet', $cfg);
        $this->assertArrayNotHasKey('studioSet', $cfg['studioSet']['pieces']['top']['config']);
        $this->assertArrayNotHasKey('uniformSet', $cfg['studioSet']['pieces']['top']['config']);
    }

    public function test_uploaded_reference_order_strips_forged_set_keys_and_takes_the_garment_from_the_validated_reference(): void
    {
        $u = $this->customer();
        $other = DB::table('orders')->insertGetId(['user_id' => $u->getKey(), 'garment_type' => 'Scrub Top', 'quantity_ordered' => 100, 'order_type' => 'direct', 'payment_terms' => 'down', 'status' => 'pending',
            'studio_config' => json_encode(['uniformSet' => ['id' => 'forged']]), 'created_at' => now(), 'updated_at' => now()], 'order_id');
        $cfg = json_encode(['garment' => 'Blazer', 'colors' => ['body' => '#112233'], 'uniformSet' => ['id' => 'forged'], 'studioSet' => ['kind' => 'forged'], 'previewPng' => 'data:image/png;base64,AAAA']);
        $id = $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $this->upload($u, ['studio_config' => $cfg]))->assertCreated()->json('order.order_id');

        $stored = json_decode(DB::table('orders')->where('order_id', $id)->value('studio_config'), true);
        $this->assertSame('Scrub Top', $stored['garment']);
        $this->assertSame('#112233', $stored['colors']['body']);
        foreach (['uniformSet', 'studioSet', 'previewPng'] as $key) {
            $this->assertArrayNotHasKey($key, $stored);
        }
        $this->assertSame([], StudioSet::siblingIds($id), 'a forged set id must not link the new order to the customer\'s other orders');
        $this->assertNotNull($other);
    }

    // ── 5. Delivery address ──────────────────────────────────────────────────────────

    public function test_a_studio_delivery_needs_a_trimmed_address_and_pickup_does_not(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $this->postJson('/api/customer/orders', $this->studio(['delivery_address' => '   ']))->assertStatus(422)->assertJsonValidationErrors('delivery_address');
        $this->postJson('/api/customer/orders', array_diff_key($this->studio(), ['delivery_address' => 1]))->assertStatus(422)->assertJsonValidationErrors('delivery_address');
        $this->postJson('/api/customer/orders', $this->studio(['delivery_method' => 'vfrb_deliver', 'delivery_address' => '']))->assertStatus(422);
        $this->assertSame(0, $this->orders($u));

        $id = $this->postJson('/api/customer/orders', $this->studio(['delivery_address' => '  Calamba, Laguna  ']))->assertCreated()->json('order.order_id');
        $this->assertSame('Calamba, Laguna', DB::table('orders')->where('order_id', $id)->value('delivery_address'));

        $pickup = $this->studio(['studio_set' => $this->studioSet(['note' => 'pickup']), 'delivery_method' => 'pickup', 'delivery_address' => '']);
        $id = $this->postJson('/api/customer/orders', $pickup)->assertCreated()->json('order.order_id');
        $this->assertNull(DB::table('orders')->where('order_id', $id)->value('delivery_address'));
        $this->assertSame('pickup', DB::table('orders')->where('order_id', $id)->value('delivery_method'));
    }

    public function test_an_uploaded_reference_delivery_needs_a_trimmed_address_and_pickup_does_not(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $this->postJson('/api/customer/orders', $this->upload($u, ['delivery_address' => '  ']))->assertStatus(422)->assertJsonValidationErrors('delivery_address');
        $this->postJson('/api/customer/orders', array_diff_key($this->upload($u), ['delivery_address' => 1]))->assertStatus(422);
        $this->assertSame(0, $this->orders($u));

        $id = $this->postJson('/api/customer/orders', $this->upload($u, ['delivery_address' => ' Calamba ']))->assertCreated()->json('order.order_id');
        $this->assertSame('Calamba', DB::table('orders')->where('order_id', $id)->value('delivery_address'));
        $id = $this->postJson('/api/customer/orders', $this->upload($u, ['delivery_method' => 'pickup', 'delivery_address' => '']))->assertCreated()->json('order.order_id');
        $this->assertNull(DB::table('orders')->where('order_id', $id)->value('delivery_address'));
    }

    // ── Order type and payment terms ─────────────────────────────────────────────────
    // Customers always place direct orders that pay a down payment; only a manager can change the type (OTG/subcontract), and the
    // payment terms follow that type. Supplier-fabric (OTG) orders are not created by the customer's request.

    public function test_a_request_cannot_choose_the_order_type_or_payment_terms(): void
    {
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $force = ['order_type' => 'subcontract', 'payment_terms' => 'full', 'status' => 'confirmed'];
        $studio = $this->postJson('/api/customer/orders', $this->studio($force))->assertStatus(422);
        $studio = $this->postJson('/api/customer/orders', $this->studio(['order_type' => 'subcontract', 'payment_terms' => 'full']))->assertCreated()->json('order.order_id');
        $upload = $this->postJson('/api/customer/orders', $this->upload($u, ['order_type' => 'subcontract', 'payment_terms' => 'full']))->assertCreated()->json('order.order_id');
        foreach ([$studio, $upload] as $id) {
            $row = DB::table('orders')->where('order_id', $id)->first();
            $this->assertSame('direct', $row->order_type);
            $this->assertSame('down', $row->payment_terms);
            $this->assertSame('pending', $row->status);
        }
    }

    // ── Promised date ────────────────────────────────────────────────────────────────

    public function test_the_seven_day_minimum_follows_the_application_timezone_at_the_exact_boundary(): void
    {
        $this->assertSame(config('app.timezone'), date_default_timezone_get(), 'the framework applies app.timezone as the process timezone');
        $u = $this->customer();
        $this->actingAs($u, 'sanctum');
        $instant = Carbon::parse('2026-12-03 18:00:00', 'UTC');

        date_default_timezone_set('Asia/Manila');
        Carbon::setTestNow($instant->copy()->setTimezone('Asia/Manila')); // 2026-12-04 02:00 in Manila: the minimum is 2026-12-11
        $this->postJson('/api/customer/orders', $this->studio(['preferred_date' => '2026-12-10']))->assertStatus(422)->assertJsonValidationErrors('preferred_date');
        $this->postJson('/api/customer/orders', $this->studio(['deadline' => '2026-12-10']))->assertStatus(422)->assertJsonValidationErrors('deadline');
        $this->postJson('/api/customer/orders', $this->studio(['preferred_date' => '2026-12-11']))->assertCreated();

        // The duplicate window answers identical designs, so the second success needs a different design.
        date_default_timezone_set('UTC');
        Carbon::setTestNow($instant); // the same instant in UTC is 2026-12-03: the minimum is 2026-12-10
        $this->postJson('/api/customer/orders', $this->studio(['preferred_date' => '2026-12-09', 'delivery_address' => 'Biñan']))->assertStatus(422);
        $this->postJson('/api/customer/orders', $this->studio(['preferred_date' => '2026-12-10', 'delivery_address' => 'Biñan', 'studio_set' => $this->studioSet(['note' => 'utc'])]))->assertCreated();
        $this->assertSame(2, $this->orders($u));
    }

    // ── 3. Duplicate submission and the lock ─────────────────────────────────────────

    public function test_the_lock_outlives_the_old_ten_second_limit_during_a_slow_request_and_is_freed_afterwards(): void
    {
        $u = $this->customer();
        $body = $this->studio();
        [, $lockKey] = $this->studioKeys($u, $body);
        $heldAtEleven = null;
        $armed = true;
        DB::listen(function ($q) use (&$armed, &$heldAtEleven, $lockKey) {
            if ($armed && str_starts_with(strtolower(ltrim($q->sql)), 'insert') && str_contains($q->sql, 'measurements')) {
                $armed = false;
                Carbon::setTestNow(now()->addSeconds(11)); // the request is still running 11 s in
                $probe = Cache::lock($lockKey, 1);
                $heldAtEleven = ! $probe->get();
                if (! $heldAtEleven) {
                    $probe->release();
                }
            }
        });

        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $body)->assertCreated();
        $this->assertTrue($heldAtEleven, 'a 10 s lock would have expired here and let a duplicate in');
        $probe = Cache::lock($lockKey, 1);
        $this->assertTrue($probe->get(), 'the lock is released as soon as the request ends');
        $probe->release();
    }

    public function test_an_identical_submission_gets_the_existing_order_until_the_window_closes(): void
    {
        $u = $this->customer();
        $body = $this->studio();
        $first = $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $body)->assertCreated()->json('order.order_id');

        Carbon::setTestNow(now()->addSeconds(11)); // past the old 10 s lock
        $this->postJson('/api/customer/orders', $body)->assertStatus(409)->assertJsonPath('order_id', $first);
        $this->assertSame(1, $this->orders($u));

        Carbon::setTestNow(now()->addSeconds(121)); // the 120 s answer window has closed: a deliberate reorder is allowed
        $this->postJson('/api/customer/orders', $body)->assertCreated();
        $this->assertSame(2, $this->orders($u));
    }

    public function test_the_finished_order_is_looked_up_once_the_lock_is_held(): void
    {
        $u = $this->customer();
        $body = $this->studio();
        [$dedupe, $lockKey] = $this->studioKeys($u, $body);
        Cache::put($dedupe, 424242, 60); // what a request that waited on the lock finds

        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $body)->assertStatus(409)->assertJsonPath('order_id', 424242);
        $this->assertSame(0, $this->orders($u));
        $probe = Cache::lock($lockKey, 1);
        $this->assertTrue($probe->get(), 'an early return still releases the lock');
        $probe->release();
    }

    public function test_a_submission_is_refused_while_another_one_holds_the_lock(): void
    {
        $u = $this->customer();
        $body = $this->studio();
        [, $lockKey] = $this->studioKeys($u, $body);
        $other = Cache::lock($lockKey, 60);
        $this->assertTrue($other->get());

        $this->actingAs($u, 'sanctum')->postJson('/api/customer/orders', $body)->assertStatus(409);
        $this->assertSame(0, $this->orders($u));
        $other->release();
        $this->postJson('/api/customer/orders', $body)->assertCreated();
    }

    // ── 4. Uploaded preview cleanup ──────────────────────────────────────────────────

    public function test_a_failed_studio_order_leaves_no_order_and_removes_only_its_own_previews(): void
    {
        Storage::disk(UploadDisk::name())->put('design-previews/existing.png', self::BYTES);
        $u = $this->customer();
        $body = $this->studio() + ['piece_previews' => ['top' => $this->png('t.png'), 'bottom' => $this->png('b.png')], 'design_3d_snapshot_file' => $this->png('s.png')];
        $disarm = $this->failMeasurementInserts();

        $this->actingAs($u, 'sanctum')->post('/api/customer/orders', $body, ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertSame(0, $this->orders($u));
        $this->assertSame(['design-previews/existing.png'], $this->previews(), 'the failed request\'s files are gone and the older file is untouched');

        $disarm();
        [, $lockKey] = $this->studioKeys($u, $this->studio());
        $probe = Cache::lock($lockKey, 1);
        $this->assertTrue($probe->get(), 'the lock is released after a failure');
        $probe->release();
        $this->post('/api/customer/orders', $this->studio() + ['piece_previews' => ['top' => $this->png('t.png'), 'bottom' => $this->png('b.png')]], ['Accept' => 'application/json'])->assertCreated();
        $this->assertCount(3, $this->previews());
    }

    public function test_a_failed_uploaded_reference_order_leaves_no_order_and_removes_only_its_own_previews(): void
    {
        Storage::disk(UploadDisk::name())->put('design-previews/existing.png', self::BYTES);
        $u = $this->customer();
        $body = $this->upload($u) + ['design_preview_file' => $this->png('p.png'), 'design_3d_snapshot_file' => $this->png('s.png')];
        $disarm = $this->failMeasurementInserts();

        $this->actingAs($u, 'sanctum')->post('/api/customer/orders', $body, ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertSame(0, $this->orders($u));
        $this->assertNull(DB::table('reference_validations')->where('id', $body['reference_validation_id'])->value('order_id'), 'the reference stays unused so the customer can retry');
        $this->assertSame(['design-previews/existing.png'], $this->previews());
        $this->assertTrue(Storage::disk(UploadDisk::name())->exists(DB::table('reference_validations')->where('id', $body['reference_validation_id'])->value('path')), 'the reference file itself is never deleted');

        $disarm();
        $this->post('/api/customer/orders', $body, ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(1, $this->orders($u));
    }
}
