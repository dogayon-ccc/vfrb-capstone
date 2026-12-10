<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// One row per proposal sent for an order (revision 1, 2, ...), with optional itemized lines. Every amount is typed in by VFRB staff;
// orders.agreed_total stays the approved total that invoices read. No foreign key to users: ids are kept for audit only.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_quotations')) {
            Schema::create('order_quotations', function (Blueprint $t) {
                $t->bigIncrements('quotation_id');
                $t->unsignedBigInteger('order_id');
                $t->unsignedInteger('revision');
                $t->string('quotation_number', 40)->unique();
                $t->string('status', 12)->default('sent'); // sent | accepted | declined | superseded
                $t->string('billable_unit', 8)->nullable(); // set | piece | mixed; null when no lines were itemized
                $t->decimal('subtotal', 12, 2);
                $t->decimal('discount_amount', 12, 2)->default(0);
                $t->decimal('total', 12, 2);
                $t->text('note')->nullable();
                $t->date('valid_until')->nullable();
                $t->date('promised_date')->nullable();
                $t->unsignedBigInteger('prepared_by')->nullable();
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('responded_at')->nullable();
                $t->timestamps();
                $t->unique(['order_id', 'revision']);
                $t->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('order_quotation_lines')) {
            Schema::create('order_quotation_lines', function (Blueprint $t) {
                $t->bigIncrements('line_id');
                $t->unsignedBigInteger('quotation_id')->index();
                $t->unsignedInteger('position');
                $t->string('description', 200);
                $t->string('unit', 8); // set | piece
                $t->unsignedInteger('qty');
                $t->decimal('unit_price', 12, 2);
                $t->decimal('line_total', 12, 2);
                $t->foreign('quotation_id')->references('quotation_id')->on('order_quotations')->cascadeOnDelete();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.order_quotations ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE public.order_quotation_lines ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_quotation_lines');
        Schema::dropIfExists('order_quotations');
    }
};
