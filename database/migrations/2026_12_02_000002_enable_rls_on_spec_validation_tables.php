<?php

// Tables created after 2026_11_02_000001 start with RLS off. Same rule as the older tables: RLS on, no policies, so Laravel (table owner) is unaffected
// and the anon/authenticated API roles see no rows. PostgreSQL only; a table that does not exist yet is skipped.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['material_spec_requirements', 'reference_validations', 'approved_set_pairs'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            if (DB::selectOne('SELECT to_regclass(?) AS oid', ["public.{$table}"])?->oid !== null) {
                DB::statement("ALTER TABLE public.{$table} ENABLE ROW LEVEL SECURITY");
            }
        }
    }

    // RLS is a security setting, so a rollback must not turn it off.
    public function down(): void
    {
        //
    }
};
