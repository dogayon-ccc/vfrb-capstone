<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// payment_receipts.bank: the bank that received the transfer (BDO or Metrobank); old receipts stay NULL.
// qc_piece_results: who inspected the piece, an optional free-text defect note, and the optional
// component (top/bottom) and size the inspector entered for it.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_receipts', 'bank')) {
            Schema::table('payment_receipts', fn (Blueprint $t) => $t->string('bank', 20)->nullable()->after('payment_method'));
        }
        Schema::table('qc_piece_results', function (Blueprint $t) {
            if (! Schema::hasColumn('qc_piece_results', 'inspected_by')) {
                $t->unsignedBigInteger('inspected_by')->nullable()->after('defect_code');
                $t->string('notes', 255)->nullable()->after('inspected_by');
                $t->string('component', 20)->nullable()->after('notes');
                $t->string('size_label', 20)->nullable()->after('component');
            }
        });
    }

    public function down(): void
    {
        Schema::table('qc_piece_results', fn (Blueprint $t) => $t->dropColumn(['inspected_by', 'notes', 'component', 'size_label']));
        Schema::table('payment_receipts', fn (Blueprint $t) => $t->dropColumn('bank'));
    }
};
