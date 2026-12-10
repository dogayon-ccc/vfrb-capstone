<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// On Supabase an RLS-less public table is readable through the API roles. PostgreSQL only; MySQL has no RLS.
class NewTablesHaveRlsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_tables_added_after_the_rls_sweep_have_rls_enabled(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row-level security exists on PostgreSQL only.');
        }
        $this->assertTestDatabase();

        foreach (['material_spec_requirements', 'reference_validations', 'approved_set_pairs', 'qc_piece_results', 'order_quotations', 'order_quotation_lines'] as $table) {
            $this->assertTrue(
                (bool) DB::selectOne('SELECT relrowsecurity AS on_ FROM pg_class WHERE oid = to_regclass(?)', ["public.{$table}"])->on_,
                "{$table} must have row-level security enabled."
            );
        }
    }
}
