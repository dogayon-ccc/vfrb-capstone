<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// Revisioned quotations. Every price is typed by VFRB staff; this class only multiplies and adds those typed amounts, in whole centavos.
class QuotationService
{
    /** "1250.50" or 1250.5 -> 125050. Callers validate at most 2 decimals first. */
    public static function cents(string|int|float $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * @param  array<int, array{description:string, unit?:?string, qty:int, unit_price:string|int|float}>  $lines
     * @return array{lines: array, billable_unit: string, subtotal: int, discount: int, total: int}
     */
    public static function price(array $lines, string $defaultUnit, string|int|float|null $discount): array
    {
        $out = [];
        $subtotal = 0;
        foreach (array_values($lines) as $i => $l) {
            $unit = $l['unit'] ?? $defaultUnit;
            $lineCents = (int) $l['qty'] * self::cents($l['unit_price']);
            $subtotal += $lineCents;
            $out[] = ['position' => $i + 1, 'description' => trim($l['description']), 'unit' => $unit, 'qty' => (int) $l['qty'],
                'unit_price' => self::money(self::cents($l['unit_price'])), 'line_total' => self::money($lineCents)];
        }
        $units = array_unique(array_column($out, 'unit'));

        return ['lines' => $out, 'billable_unit' => count($units) === 1 ? $units[0] : 'mixed', 'subtotal' => $subtotal,
            'discount' => $discount === null ? 0 : self::cents($discount), 'total' => $subtotal - ($discount === null ? 0 : self::cents($discount))];
    }

    /** Null when the quoted quantity reconciles with the order, otherwise a message. Mixed-unit quotes are not checked. */
    public static function reconcileError(array $priced, int $orderId, int $quantityOrdered): ?string
    {
        if ($priced['billable_unit'] === 'mixed') {
            return null;
        }
        $billable = array_sum(array_column($priced['lines'], 'qty'));
        $pieces = ProductionStageService::physicalPieces($orderId);
        $allowed = array_unique([$quantityOrdered, $pieces]);
        if (in_array($billable, $allowed, true)) {
            return null;
        }

        return "The lines bill {$billable} {$priced['billable_unit']}(s) but the order has {$quantityOrdered} ordered unit(s) and {$pieces} physical piece(s). Itemize the whole order once.";
    }

    /** Stores the next revision and supersedes the previous open one. Call inside the order's lock. Returns the new quotation_id. */
    public static function record(int $orderId, ?array $priced, int $totalCents, ?string $note, ?string $promised, ?string $validUntil, ?int $actor): int
    {
        DB::table('order_quotations')->where('order_id', $orderId)->where('status', 'sent')->update(['status' => 'superseded', 'updated_at' => now()]);
        $revision = (int) DB::table('order_quotations')->where('order_id', $orderId)->max('revision') + 1;
        $id = DB::table('order_quotations')->insertGetId([
            'order_id' => $orderId, 'revision' => $revision,
            'quotation_number' => sprintf('QT-%04d-R%d', $orderId, $revision), 'status' => 'sent',
            'billable_unit' => $priced['billable_unit'] ?? null,
            'subtotal' => self::money($priced['subtotal'] ?? $totalCents), 'discount_amount' => self::money($priced['discount'] ?? 0), 'total' => self::money($totalCents),
            'note' => $note, 'valid_until' => $validUntil, 'promised_date' => $promised, 'prepared_by' => $actor, 'approved_by' => $actor,
            'created_at' => now(), 'updated_at' => now(),
        ], 'quotation_id');
        foreach ($priced['lines'] ?? [] as $l) {
            DB::table('order_quotation_lines')->insert(['quotation_id' => $id] + $l);
        }

        return $id;
    }

    public static function respond(int $orderId, string $status): void
    {
        DB::table('order_quotations')->where('order_id', $orderId)->where('status', 'sent')->update(['status' => $status, 'responded_at' => now(), 'updated_at' => now()]);
    }

    /** Quotations of an order, newest first, each with its lines. */
    public static function history(int $orderId): array
    {
        $rows = DB::table('order_quotations')->where('order_id', $orderId)->orderByDesc('revision')->get();
        $lines = DB::table('order_quotation_lines')->whereIn('quotation_id', $rows->pluck('quotation_id'))->orderBy('position')->get()->groupBy('quotation_id');

        return $rows->map(fn ($q) => (array) $q + ['lines' => ($lines[$q->quotation_id] ?? collect())->map(fn ($l) => (array) $l)->all()])->all();
    }
}
