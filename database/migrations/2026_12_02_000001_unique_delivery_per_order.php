<?php
// One delivery record per order was only enforced in code. Adds the unique index; refuses to run (changing nothing) if duplicates exist.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'delivery_tracking_order_id_unique';

    public function up(): void
    {
        if (Schema::hasIndex('delivery_tracking', self::INDEX)) {
            return;
        }

        $dupes = DB::table('delivery_tracking')->select('order_id')->groupBy('order_id')->havingRaw('COUNT(*) > 1')->pluck('order_id');
        if ($dupes->isNotEmpty()) {
            throw new RuntimeException('delivery_tracking has more than one row for order(s) '.$dupes->implode(', ').'. Merge or remove the extra rows, then run the migration again.');
        }

        Schema::table('delivery_tracking', fn ($t) => $t->unique('order_id', self::INDEX));
    }

    public function down(): void
    {
        if (Schema::hasIndex('delivery_tracking', self::INDEX)) {
            Schema::table('delivery_tracking', fn ($t) => $t->dropUnique(self::INDEX));
        }
    }
};
