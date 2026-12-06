<?php

namespace Tests\Support;

use Database\Seeders\CiMaterialsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// The fixed accounts and orders that older tests refer to by id. Written inside the test's own transaction,
// so they are the same on any database and are rolled back afterwards.
trait FixtureActors
{
    protected function seedFixtureActors(): void
    {
        foreach (['manager', 'staff', 'customer'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->fixtureUser(1, 'manager', ['job_function' => 'general']);
        $this->fixtureUser(4, 'staff', ['assigned_stage' => 'sewing', 'job_function' => 'production']);
        foreach ([5, 6] as $id) {
            $this->fixtureUser($id, 'customer', ['client_type' => 'corporate', 'organization_name' => "Fixture Org {$id}"]);
        }

        $this->fixtureOrder(1, 5, 'pattern', 120);
        $this->fixtureOrder(2, 6, 'pending', 100, 'Teal', 'Scrub Top');
        $this->fixtureOrder(8, 5, 'completed', 200, '#4169E1');
        $this->fixtureOrder(9, 5, 'pending', 100, '#87CEEB', 'Polo Shirt', ['garment' => 'Polo Shirt', 'garmentFamily' => 'polo_shirt', 'colors' => ['body' => '#2F6FDB']]);
        foreach (CiMaterialsSeeder::ROWS as [$id, $code, $name, $category, $unit]) {
            DB::table('materials')->updateOrInsert(['material_id' => $id], [
                'material_code' => $code, 'material_name' => $name, 'category' => $category, 'unit' => $unit,
                'quantity_in_stock' => 500, 'reorder_threshold' => 50, 'unit_cost' => 100, 'ai_eligible' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if (DB::table('suppliers')->count() === 0) {
            DB::table('suppliers')->insert(['supplier_name' => 'Fixture Supplier', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->moveSequencesPastFixtures();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // PostgreSQL sequences do not follow explicit ids, so later inserts would collide on an empty database. MySQL does this itself.
    private function moveSequencesPastFixtures(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        foreach (['users' => 'user_id', 'orders' => 'order_id', 'materials' => 'material_id', 'suppliers' => 'supplier_id'] as $table => $key) {
            $seq = DB::selectOne('select pg_get_serial_sequence(?, ?) as s', [$table, $key])->s;
            if ($seq === null) {
                continue;
            }
            $last = (int) DB::selectOne("select last_value from {$seq}")->last_value;
            $max = (int) DB::table($table)->max($key);
            if ($max > $last) {
                DB::selectOne('select setval(?, ?)', [$seq, $max]);
            }
        }
    }

    private function fixtureUser(int $id, string $role, array $extra = []): void
    {
        DB::table('users')->updateOrInsert(['user_id' => $id], $extra + [
            'name' => "Fixture {$role} {$id}", 'email' => "fixture-{$id}@example.test", 'password' => bcrypt('fixture-pass'),
            'email_verified_at' => now(), 'job_function' => 'general', 'assigned_stage' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('model_has_roles')->where('model_type', 'App\\Models\\User')->where('model_id', $id)->delete();
        DB::table('model_has_roles')->insert([
            'role_id' => Role::where('name', $role)->where('guard_name', 'web')->value('id'), 'model_type' => 'App\\Models\\User', 'model_id' => $id,
        ]);
    }

    private function fixtureOrder(int $id, int $userId, string $status, int $qty, string $color = 'Navy', string $garment = 'Polo Shirt', ?array $studio = null): void
    {
        DB::table('orders')->updateOrInsert(['order_id' => $id], [
            'user_id' => $userId, 'garment_type' => $garment, 'color' => $color, 'quantity_ordered' => $qty, 'status' => $status,
            'order_type' => 'direct', 'design_id' => null, 'proposal_status' => null, 'agreed_total' => null, 'promised_date' => null,
            'down_payment_amount' => null, 'down_payment_received_at' => null, 'studio_config' => $studio ? json_encode($studio) : null,
            'target_delivery_date' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // A test database restored from real data may already hold rows for this id; start from a clean order.
        foreach (['order_production_tracking', 'daily_output_logs', 'qc_checklists', 'material_recommendations', 'measurements'] as $table) {
            DB::table($table)->where('order_id', $id)->delete();
        }
    }
}
