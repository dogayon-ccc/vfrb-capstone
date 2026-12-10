<?php
// app/Http/Controllers/Api/InventoryController.php
//
// FIX v10.1 — One bug corrected:
//
// BUG (500 on GET /api/admin/inventory/logs):
//   Route: GET /api/admin/inventory/logs → InventoryController@logs
//   Method signature: public function logs(int $id)
//   The route passes NO $id — PHP receives null for a typed int parameter → fatal.
//   Inventory.jsx calls /api/admin/inventory/logs as a GLOBAL log feed
//   (all materials, all types, recent 50) for the "Transaction Log" tab.
//
//   FIX: Added allLogs() method (no parameter) for the global feed.
//        The existing logs(int $id) method is kept for per-material log detail.
//        Route must be updated: GET /inventory/logs → allLogs()
//                               GET /materials/{id}/logs → logs($id)
//
// All other methods unchanged. Schema rules enforced:
//   - unit_cost (NOT unit_price)
//   - reorder_threshold (NOT reorder_point)
//   - inventory_logs.type enum: stock_in|stock_out|adjustment|wastage

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Sql;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryController extends Controller
{
    // ── GET /api/admin/inventory (/api/admin/materials) ───────────────────────
    public function index(Request $request)
    {
        // Every write does Cache::forget('materials_list'), which rotates this version token.
        $version = Cache::rememberForever('materials_list', fn () => (string) Str::uuid());
        $key     = "materials_list:{$version}:" . md5($request->getQueryString() ?? '');

        return Cache::remember($key, 300, function () use ($request) {
            $q        = $request->input('search', '');
            $category = $request->input('category', '');
            $lowStock = $request->boolean('low_stock', false);

            $query = DB::table('materials');

            if ($q) {
                $query->where('material_name', Sql::like(), "%{$q}%");
            }
            if ($category) {
                $query->where('category', $category);
            }
            if ($lowStock) {
                $query->whereRaw(\App\Services\ClientMaterialService::lowStockSql());
            }

            $perPage = min((int) $request->input('per_page', 20), 200);
            $items = $query->orderBy('material_name')->paginate($perPage);

            $items->getCollection()->transform(function ($m) {
                $m->low_stock = !\App\Services\ClientMaterialService::isClientOwned($m) && $m->quantity_in_stock <= $m->reorder_threshold;
                return $m;
            });

            return $items;
        });
    }

    // ── GET /api/admin/inventory/export?format=csv|pdf ────────────────────────
    // Stock list only: no costs. Takes the same search/category/low_stock filters as index().
    public function export(Request $request)
    {
        $request->validate(['format' => 'required|in:csv,pdf']);

        $query = DB::table('materials')->select('material_name', 'category', 'unit', 'quantity_in_stock', 'reorder_threshold')
            ->when(\App\Services\ClientMaterialService::ready(), fn ($q) => $q->where('ownership', 'vfrb')); // VFRB stock only
        if ($q = $request->input('search')) {
            $query->where('material_name', Sql::like(), "%{$q}%");
        }
        if ($category = $request->input('category')) {
            $query->where('category', $category);
        }
        if ($request->boolean('low_stock')) {
            $query->whereRaw(\App\Services\ClientMaterialService::lowStockSql());
        }

        $rows = $query->orderBy('material_name')->get()->map(fn ($m) => [
            'name'     => $m->material_name,
            'category' => $m->category,
            'unit'     => $m->unit,
            'stock'    => (float) $m->quantity_in_stock,
            'reorder'  => (float) $m->reorder_threshold,
            'status'   => $m->quantity_in_stock <= 0 ? 'Out of stock'
                : ($m->quantity_in_stock <= $m->reorder_threshold ? 'Low stock' : 'In stock'),
        ]);

        $file = 'VFRB-Inventory-' . now()->format('Y-m-d');

        if ($request->input('format') === 'pdf') {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.inventory', [
                'rows'      => $rows,
                'printedAt' => now()->format('F d, Y g:i A'),
            ])->setPaper('a4', 'portrait')->download("{$file}.pdf");
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads accents correctly
            fputcsv($out, ['Name', 'Category', 'Unit', 'Stock', 'Reorder level', 'Status']);
            foreach ($rows as $r) {
                // A leading = + - @ would run as a formula in Excel; prefix text cells with a quote.
                $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'{$v}" : $v;
                fputcsv($out, array_map($safe, array_values($r)));
            }
            fclose($out);
        }, "{$file}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ── GET /api/admin/materials/{id} ─────────────────────────────────────────
    public function show(int $id)
    {
        $material = DB::table('materials')->where('material_id', $id)->first();
        if (!$material) {
            return response()->json(['message' => 'Material not found.'], 404);
        }

        $logs = DB::table('inventory_logs')
            ->join('users', 'inventory_logs.recorded_by', '=', 'users.user_id')
            ->where('inventory_logs.material_id', $id)
            ->select('inventory_logs.*', 'users.name as recorded_by_name')
            ->orderByDesc('inventory_logs.log_date')
            ->limit(30)
            ->get();

        $material->low_stock = !\App\Services\ClientMaterialService::isClientOwned($material) && $material->quantity_in_stock <= $material->reorder_threshold;
        $material->logs      = $logs;

        return response()->json($material);
    }

    // ── POST /api/admin/materials ─────────────────────────────────────────────
    // Master data only. An opening stock, if given, is booked as the material's
    // first inventory_logs movement so the ledger always explains the quantity.
    private function hasAnySpec(?object $m): bool
    {
        foreach (\App\Support\MaterialSpec::VALUE_FIELDS as $f) { if ($m && ($m->{$f} ?? null) !== null) { return true; } }
        return false;
    }

    /**
     * Technical-spec columns from a manager request (canonical units, provenance, verification). Empty when the request carries none.
     * Any change to a recorded value clears an earlier verification unless spec_verified=true is sent with it.
     * @return array<string,mixed>
     */
    private function specColumns(Request $request, ?object $existing): array
    {
        $request->validate(\App\Support\MaterialSpec::rules());
        $in   = $request->all();
        $norm = \App\Support\MaterialSpec::normalize($in);
        $vals = $norm['values'];
        $errs = $norm['errors'];
        if (array_filter($vals, fn ($v) => $v !== null) && empty($in['spec_source'])) {
            $errs['spec_source'] = 'Say where these specs come from (spec_source).';
        }
        if ($errs) {
            throw \Illuminate\Validation\ValidationException::withMessages(array_map(fn ($m) => [$m], $errs));
        }
        $wantsVerify = array_key_exists('spec_verified', $in);
        if (!$vals && !$wantsVerify) { return []; }
        if (!$vals && $wantsVerify && !$this->hasAnySpec($existing)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['spec_verified' => ['There are no recorded specs to verify.']]);
        }

        $prov = \App\Support\MaterialSpec::provenance($vals, $in, $existing ? json_decode((string) ($existing->spec_provenance ?? ''), true) : null, now()->toIso8601String());
        if (isset($vals['fiber_composition'])) { $vals['fiber_composition'] = json_encode($vals['fiber_composition']); }
        return $vals + [
            'spec_provenance'  => $prov['provenance'] ? json_encode($prov['provenance']) : null,
            'spec_verified_at' => $prov['verified'] ? now() : null,
            'spec_verified_by' => $prov['verified'] ? Auth::id() : null,
        ];
    }

    public function store(Request $request)
    {
        $request->validate([
            'material_code'     => ['nullable', 'string', 'max:20', 'regex:' . \App\Models\Material::CODE_REGEX, 'unique:materials,material_code'],
            'material_name'     => 'required|string|max:100',
            'category'          => 'required|string|max:50',
            'unit'              => 'required|string|max:20',
            'opening_stock'     => 'nullable|numeric|min:0',
            'reorder_threshold' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
            'unit_cost'         => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
            'ownership'         => 'sometimes|in:vfrb,client',
        ]);

        $spec = $this->specColumns($request, null);

        $opening   = (float) $request->input('opening_stock', 0);
        $ownership = \App\Services\ClientMaterialService::ready() ? $request->input('ownership', 'vfrb') : null;
        if ($ownership === 'client' && $opening > 0) {
            return response()->json(['message' => 'Client-supplied materials have no VFRB stock. Record what the client delivers on the order instead.'], 422);
        }

        $id = DB::transaction(function () use ($request, $opening, $ownership, $spec) {
            $id = DB::table('materials')->insertGetId(array_filter([...$spec,
                'material_code'     => $request->input('material_code') ?: \App\Models\Material::nextCode($request->input('category')),
                'material_name'     => $request->input('material_name'),
                'category'          => $request->input('category'),
                'ownership'         => $ownership,
                'unit'              => $request->input('unit'),
                'quantity_in_stock' => $opening,
                'reorder_threshold' => $request->input('reorder_threshold'),
                'unit_cost'         => $request->input('unit_cost'),
                'created_at'        => now(),
                'updated_at'        => now(),
            ], fn ($v) => $v !== null), 'material_id');

            if ($opening > 0) {
                DB::table('inventory_logs')->insert([
                    'material_id' => $id,
                    'recorded_by' => Auth::id(),
                    'type'        => 'stock_in',
                    'change_qty'  => $opening,
                    'reason'      => 'Opening balance (new material)',
                    'log_date'    => now(),
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            }

            return $id;
        });

        Cache::forget('materials_list');
        Cache::forget('dashboard_stats');
        Cache::forget('mrp_alerts');
        Cache::forget('admin_reports_index');

        return response()->json(
            DB::table('materials')->where('material_id', $id)->first(),
            201
        );
    }

    // ── PUT /api/admin/materials/{id} ─────────────────────────────────────────
    public function update(Request $request, int $id)
    {
        $material = DB::table('materials')->where('material_id', $id)->first();
        if (!$material) {
            return response()->json(['message' => 'Material not found.'], 404);
        }

        // Stock is never edited here: it moves only through stock in/out, wastage,
        // PO receipts, production usage and count reconciliation (all logged).
        if ($request->has('quantity_in_stock') && (float) $request->input('quantity_in_stock') !== (float) $material->quantity_in_stock) {
            return response()->json(['message' => 'Stock quantity can\'t be edited in master data. Record a Stock In, Stock Out or Wastage in Inventory, or reconcile a physical count.'], 422);
        }

        $request->validate([
            'material_code'     => ['sometimes', 'nullable', 'string', 'max:20', 'regex:' . \App\Models\Material::CODE_REGEX, "unique:materials,material_code,{$id},material_id"],
            'material_name'     => 'sometimes|string|max:100',
            'category'          => 'sometimes|string|max:50',
            'unit'              => 'sometimes|string|max:20',
            'reorder_threshold' => 'sometimes|numeric|decimal:0,2|min:0|max:99999999.99',
            'unit_cost'         => 'sometimes|numeric|decimal:0,2|min:0|max:99999999.99',
            'ownership'         => 'sometimes|in:vfrb,client',
        ]);

        $ledger = \App\Services\ClientMaterialService::ready();
        if ($ledger && $request->input('ownership') === 'vfrb' && $material->ownership === 'client'
            && DB::table('client_material_ledger')->where('material_id', $id)
                ->selectRaw("SUM(CASE WHEN type = 'received' THEN qty ELSE -qty END) as bal")->value('bal') > 0.0001) {
            return response()->json(['message' => "Orders still hold the client's {$material->material_name}. Return or use it before marking it VFRB-owned."], 422);
        }

        // Changing the unit after stock has moved would silently reinterpret every logged quantity.
        if ($request->filled('unit') && $request->input('unit') !== $material->unit
            && DB::table('inventory_logs')->where('material_id', $id)->exists()) {
            return response()->json(['message' => "The unit can't change after stock movements are recorded ({$material->unit}). Create a new material for the new unit instead."], 422);
        }

        $fields = collect($request->only([
            'material_code', 'material_name', 'category', 'unit',
            'reorder_threshold', 'unit_cost', ...($ledger ? ['ownership'] : []),
        ]))->filter(fn($v) => !is_null($v))->toArray();

        // Spec fields are applied separately: an explicit null clears a value back to "unknown".
        $fields = [...$fields, ...$this->specColumns($request, $material)];
        $fields['updated_at'] = now();

        DB::table('materials')->where('material_id', $id)->update($fields);

        Cache::forget('materials_list');
        Cache::forget('dashboard_stats');
        Cache::forget('mrp_alerts');
        Cache::forget('admin_reports_index');

        $updated = DB::table('materials')->where('material_id', $id)->first();

        if (!\App\Services\ClientMaterialService::isClientOwned($updated) && $updated->quantity_in_stock <= $updated->reorder_threshold) {
            (new \App\Services\LowStockAlert)->notify($updated->material_name, (float) $updated->quantity_in_stock, (float) $updated->reorder_threshold, $updated->unit);
        }

        return response()->json($updated);
    }

    // ── DELETE /api/admin/materials/{id} ──────────────────────────────────────
    // ── DELETE /api/admin/materials/{id} ──────────────────────────────────────
    // AUDIT FIX (2026-08-01): materials with real history (inventory_logs,
    // rfq_requests) can no longer be deleted — see migration
    // 2026_08_01_000002_fix_material_fk_cascade_deletes.php, which changed
    // those two FKs from CASCADE to RESTRICT. Checked here first so staff get
    // a clear, actionable message instead of a raw SQL constraint error.
    // (material_usage_rates.material_id is deliberately left CASCADE — it's
    // configuration, not a log; nothing worth preserving there.)
    public function destroy(int $id)
    {
        $material = DB::table('materials')->where('material_id', $id)->first();
        if (!$material) {
            return response()->json(['message' => 'Material not found.'], 404);
        }

        $hasLogs = DB::table('inventory_logs')->where('material_id', $id)->exists();
        $hasRfqs = DB::table('rfq_requests')->where('material_id', $id)->exists();

        if ($hasLogs || $hasRfqs) {
            return response()->json([
                'message' => "\"{$material->material_name}\" has recorded history ("
                    . implode(' and ', array_filter([
                        $hasLogs ? 'stock movement logs' : null,
                        $hasRfqs ? 'RFQ requests' : null,
                    ]))
                    . ') and can\'t be deleted — that would destroy the audit trail. '
                    . 'Set its stock to 0 and stop using it in new orders instead.',
            ], 422);
        }

        $deleted = DB::table('materials')->where('material_id', $id)->delete();
        if (!$deleted) {
            return response()->json(['message' => 'Material not found.'], 404);
        }

        Cache::forget('materials_list');
        Cache::forget('dashboard_stats');
        Cache::forget('mrp_alerts');
        Cache::forget('admin_reports_index');

        return response()->json(['message' => 'Material deleted.']);
    }

    // ── POST /api/admin/materials/{id}/stock-in  (URL-bound id)
    // ── POST /api/admin/inventory/stock-in       (no {id} — Inventory.jsx sends
    //         material_id in the body instead: axios.post(`/api/admin/inventory/
    //         stock-${type}`, { material_id, quantity, reason }) )
    // FIX (Aug 27 2026): $id was previously required, so the id-less route always
    // 500'd before this method body ran. Now optional, falls back to the body.
    public function stockIn(Request $request, ?int $id = null)
    {
        $materialId = $id ?? (int) $request->input('material_id');
        return $this->adjustStock($request, $materialId, 'stock_in');
    }

    // ── POST /api/admin/materials/{id}/stock-out  (URL-bound id)
    // ── POST /api/admin/inventory/stock-out       (no {id} — see stockIn() note)
    public function stockOut(Request $request, ?int $id = null)
    {
        $materialId = $id ?? (int) $request->input('material_id');
        return $this->adjustStock($request, $materialId, 'stock_out');
    }

    // ── POST /api/admin/materials/{id}/adjust ─────────────────────────────────
    public function adjust(Request $request, int $id)
    {
        $type = $request->input('type', 'adjustment');
        if (!in_array($type, ['adjustment', 'wastage'])) {
            return response()->json(['message' => 'Invalid type. Use: adjustment | wastage'], 422);
        }
        return $this->adjustStock($request, $id, $type);
    }

    // ── GET /api/admin/inventory/client-stock ─────────────────────────────────
    // Inventory.jsx "Client-supplied" tab: per open order, what the client owes, VFRB holds and must return.
    public function clientStock(\App\Services\ClientMaterialService $svc)
    {
        return response()->json([
            'ready'  => \App\Services\ClientMaterialService::ready(),
            'orders' => $svc->openOrders(),
        ]);
    }

    // ── GET /api/admin/inventory/logs  ← FIX: new method, no $id parameter ───
    // Global transaction log for Inventory.jsx "Transaction Log" tab.
    // Returns the 50 most recent inventory_logs entries across all materials.
    // Joins materials table to provide material_name and unit for display.
    public function allLogs(Request $request)
    {
        $perPage = (int) $request->input('per_page', 50);

        $logs = DB::table('inventory_logs as il')
            ->join('materials as m', 'm.material_id', '=', 'il.material_id')
            ->join('users as u', 'u.user_id', '=', 'il.recorded_by')
            ->select(
                'il.log_id',
                'il.material_id',
                'il.type',
                'il.change_qty',
                'il.reason',
                'il.log_date',
                'il.created_at',
                'u.name as recorded_by_name',
                // Nest material info so Inventory.jsx l.material?.material_name works
                DB::raw(Sql::jsonObject([
                    'material_id'   => 'm.material_id',
                    'material_name' => 'm.material_name',
                    'unit'          => 'm.unit',
                    'category'      => 'm.category',
                ]) . ' as material')
            )
            ->orderByDesc('il.log_date')
            ->orderByDesc('il.log_id')
            ->paginate($perPage);

        // Decode the JSON material object so it arrives as an object, not a string
        $logs->getCollection()->transform(function ($row) {
            $row->material = json_decode($row->material);
            return $row;
        });

        return response()->json($logs);
    }

    // ── GET /api/admin/materials/{id}/logs ────────────────────────────────────
    // Per-material log (used by show() and Materials.jsx detail drawer).
    // This method REQUIRES $id — only called from /materials/{id}/logs route.
    public function logs(int $id)
    {
        $logs = DB::table('inventory_logs')
            ->join('users', 'inventory_logs.recorded_by', '=', 'users.user_id')
            ->where('inventory_logs.material_id', $id)
            ->select('inventory_logs.*', 'users.name as recorded_by_name')
            ->orderByDesc('inventory_logs.log_date')
            ->paginate(20);

        return response()->json($logs);
    }

    // ── Private: shared stock adjustment ─────────────────────────────────────
    private function adjustStock(Request $request, int $id, string $type): \Illuminate\Http\JsonResponse
    {
        $material = DB::table('materials')->where('material_id', $id)->first();
        if (!$material) {
            return response()->json(['message' => 'Material not found.'], 404);
        }
        if (\App\Services\ClientMaterialService::isClientOwned($material)) {
            return response()->json(['message' => "{$material->material_name} is client-supplied, so it isn't VFRB stock. Record deliveries, wastage and returns on the order (Client materials)."], 422);
        }

        $request->validate([
            'quantity'  => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'reason'    => 'nullable|string|max:255',
            'issued_to' => 'nullable|string|max:120', // stock-out accountability: department or employee who received it
        ]);

        // No extra column: the recipient is stored at the front of the audit note.
        $reason   = trim((string) $request->input('reason'));
        $issuedTo = $type === 'stock_out' ? trim((string) $request->input('issued_to')) : '';
        if ($issuedTo !== '') {
            $reason = mb_substr("Issued to: {$issuedTo}" . ($reason !== '' ? " — {$reason}" : ''), 0, 255);
        }
        $reason = $reason !== '' ? $reason : null;

        $qty   = (float) $request->input('quantity');
        $delta = in_array($type, ['stock_out', 'wastage']) ? -abs($qty) : abs($qty);

        // Locked transaction — was a read-modify-write race, concurrent
        // adjustments on the same material could silently lose one.
        $newStock = DB::transaction(function () use ($id, $delta, $type, $reason) {
            $locked = DB::table('materials')->where('material_id', $id)->lockForUpdate()->first();
            if (! $locked) {
                return ['gone' => true];
            }
            // A removal larger than the stock is refused (nothing written), so the log always reconciles with the stock.
            if ($locked->quantity_in_stock + $delta < 0) {
                return ['short' => (float) $locked->quantity_in_stock];
            }
            $stock  = $locked->quantity_in_stock + $delta;

            DB::table('materials')->where('material_id', $id)->update([
                'quantity_in_stock' => $stock,
                'updated_at'        => now(),
            ]);

            DB::table('inventory_logs')->insert([
                'material_id' => $id,
                'recorded_by' => Auth::id(),
                'type'        => $type,
                'change_qty'  => $delta,
                'reason'      => $reason,
                'log_date'    => now(),
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            return $stock;
        });

        if (is_array($newStock) && isset($newStock['gone'])) {
            return response()->json(['message' => 'Material not found.'], 404);
        }
        if (is_array($newStock)) {
            $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
            return response()->json([
                'message' => "Only {$fmt($newStock['short'])} {$material->unit} in stock; cannot remove {$fmt($qty)}.",
                'quantity_in_stock' => $newStock['short'],
            ], 422);
        }

        // Routine stock-in/out are already in inventory_logs; only manual corrections are audited.
        if (in_array($type, ['adjustment', 'wastage'], true)) {
            AuditLog::record('inventory_adjusted', 'materials', $id);
        }

        Cache::forget('materials_list');
        Cache::forget('dashboard_stats');
        Cache::forget('mrp_alerts');
        Cache::forget('admin_reports_index');

        $isLowStock = $newStock <= $material->reorder_threshold;
        if ($isLowStock) {
            (new \App\Services\LowStockAlert)->notify($material->material_name, $newStock, $material->reorder_threshold, $material->unit);
        }

        return response()->json([
            'message'           => ucfirst(str_replace('_', ' ', $type)) . ' recorded.',
            'material_id'       => $id,
            'quantity_in_stock' => $newStock,
            'low_stock'         => $isLowStock,
        ]);
    }

    // ratesIndex()/ratesUpsert()/ratesDestroy() removed Aug 28 2026 — no
    // formula/BOM exists in this system anymore (locked design decision).
    // These were the CRUD backing MaterialRates.jsx (also deleted) and fed
    // AIController::computeDeterministicQty() (also removed). The
    // material_usage_rates table and its columns are intentionally left in
    // the DB — just no code path reads or writes them now.
}
