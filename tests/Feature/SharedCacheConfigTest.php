<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// Delivery idempotency keys and delivery locks live in the cache. On Vercel every request can run on a different
// serverless instance, so the deployed cache store must be shared (database) and its two tables must exist.
class SharedCacheConfigTest extends TestCase
{
    public function test_vercel_pins_the_shared_database_cache_store(): void
    {
        $vercel = json_decode(file_get_contents(base_path('vercel.json')), true);

        $this->assertSame('database', $vercel['env']['CACHE_STORE'] ?? null, 'a per-instance store (array/file) would let a retried delivery apply twice');
    }

    public function test_the_default_store_is_database_and_its_lock_tables_exist(): void
    {
        $this->assertSame('database', config('cache.stores.database.driver'));
        $this->assertTrue(Schema::hasTable(config('cache.stores.database.table')), 'cache table missing');
        $this->assertTrue(Schema::hasTable(config('cache.stores.database.lock_table') ?: 'cache_locks'), 'cache_locks table missing');
    }
}
