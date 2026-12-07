<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// One row per piece per inspection. A piece is identified by order_id + piece_no (1..pieces on the order).
// A re-test after rework adds a new row; the newest row for a piece is its current result.
// check_id has no foreign key: qc_checklists.check_id is signed on some hosts, unsigned on others.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('qc_piece_results')) {
            return;
        }
        Schema::create('qc_piece_results', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('check_id')->index();
            $t->unsignedBigInteger('order_id');
            $t->unsignedInteger('piece_no');
            $t->string('result', 4);
            $t->string('defect_code', 20)->nullable();
            $t->timestamps();
            $t->index(['order_id', 'piece_no']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.qc_piece_results ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('qc_piece_results');
    }
};
