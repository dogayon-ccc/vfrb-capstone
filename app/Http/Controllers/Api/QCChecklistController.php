<?php
// app/Http/Controllers/Api/QCChecklistController.php
// VFRB Enterprise — QC Checklist
//
// SCHEMA VERIFIED against vfrb_db.sql:
//   qc_checklists: check_id (PK), order_id, checked_by,
//     chest_cm, length_cm, sleeve_cm, waist_cm, shoulder_cm,
//     stitching_ok, color_ok, size_ok, label_ok, finish_ok, button_ok,
//     passed (tinyint default 0),
//     notes, items_checked, items_passed, items_failed, checked_at
//
// QC RULE (VFRB confirmed Dec 2026): every piece is inspected. A batch passes only when no piece failed and every
//   check (stitching, colour, size/fit, labels, finish, buttons) is ok. A measurement more than 1 inch off spec (either
//   direction) fails the piece: it is redone and inspected again. Passing pieces in a batch always count. The order
//   leaves QC when all its pieces have passed.
//
// QCChecklist.jsx sends:
//   { stitching_ok, color_ok, size_ok, label_ok, finish_ok, button_ok,
//     chest_cm, length_cm, sleeve_cm, waist_cm, shoulder_cm,
//     items_checked, items_passed, items_failed, notes }
//
// Response: { checklist, passed, pass_rate }

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class QCChecklistController extends Controller
{
    // Inspection checks. button_ok is optional: left unanswered (no fasteners) it is stored NULL and does not block a pass; answered Fail it does.
    const MEASURE_DEV_FIELDS = ['chest_dev_in' => 'Chest', 'length_dev_in' => 'Length', 'sleeve_dev_in' => 'Sleeve',
                                'waist_dev_in' => 'Waist', 'shoulder_dev_in' => 'Shoulder'];
    const CHECK_LABELS = ['stitching_ok' => 'Stitching', 'color_ok' => 'Color match', 'size_ok' => 'Size / fit',
                          'label_ok' => 'Labels', 'finish_ok' => 'Finish', 'button_ok' => 'Buttons / zip'];

    // ── GET /api/admin/orders/{orderId}/qc ────────────────────────────────────
    // DailyOutputLog.jsx loads the latest checklist when the QC stage is selected
    public function show(int $orderId)
    {
        $order = DB::table('orders')->where('order_id', $orderId)->first();
        if (!$order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $checklist = DB::table('qc_checklists')
            ->leftJoin('users', 'qc_checklists.checked_by', '=', 'users.user_id')
            ->where('qc_checklists.order_id', $orderId)
            ->select('qc_checklists.*', DB::raw("COALESCE(users.name, 'Unknown user') as checked_by_name"))
            ->orderByDesc('qc_checklists.checked_at')
            ->first();

        return response()->json([
            'checklist'  => $checklist,
            'order_status' => $order->status,
            'qc_required'  => $order->qc_required,
            'progress'     => \App\Services\ProductionStageService::qcProgress($orderId),
            'tolerance_in' => \App\Services\ProductionStageService::QC_TOLERANCE_INCHES,
        ]);
    }

    // ── POST /api/admin/orders/{orderId}/qc ───────────────────────────────────
    // QCChecklist.jsx submits the checklist
    public function store(Request $request, int $orderId)
    {
        $request->validate([
            'items_checked'  => 'required|integer|min:1',
            // FIX (Task A, Aug 31 2026): items_passed/items_failed had no
            // upper bound tied to items_checked — a checker could submit
            // items_checked=10, items_passed=500 and it would validate
            // fine, inflating pass_rate past 100% and letting `passed`
            // flip to true on bad data. lte:items_checked closes both
            // halves of this (passed count and failed count each can't
            // exceed the sample size). Deliberately NOT requiring
            // items_passed + items_failed === items_checked — partial/
            // in-progress counts during a QC pass are a real workflow
            // per QCChecklist.jsx, not a data-entry error.
            'items_passed'   => 'required|integer|min:0|lte:items_checked',
            'items_failed'   => 'required|integer|min:0|lte:items_checked',
            'stitching_ok'   => 'nullable|boolean',
            'color_ok'       => 'nullable|boolean',
            'size_ok'        => 'nullable|boolean',
            'label_ok'       => 'nullable|boolean',
            'finish_ok'      => 'nullable|boolean',
            'button_ok'      => 'nullable|boolean',
            'chest_cm'       => 'nullable|numeric|min:0',
            'length_cm'      => 'nullable|numeric|min:0',
            'sleeve_cm'      => 'nullable|numeric|min:0',
            'waist_cm'       => 'nullable|numeric|min:0',
            'shoulder_cm'    => 'nullable|numeric|min:0',
            'notes'          => 'nullable|string|max:1000',
            // Signed deviation from the size spec, in inches (+ over, - under). Optional.
            'chest_dev_in'    => 'nullable|numeric|between:-99,99',
            'length_dev_in'   => 'nullable|numeric|between:-99,99',
            'sleeve_dev_in'   => 'nullable|numeric|between:-99,99',
            'waist_dev_in'    => 'nullable|numeric|between:-99,99',
            'shoulder_dev_in' => 'nullable|numeric|between:-99,99',
        ]);

        $itemsChecked = (int) $request->input('items_checked');
        $itemsPassed  = (int) $request->input('items_passed',  0);
        $itemsFailed  = (int) $request->input('items_failed',  0);

        // 100% inspection: each inspected piece either passed or failed.
        if ($itemsPassed + $itemsFailed !== $itemsChecked) {
            return response()->json(['message' => 'Passed plus failed pieces must equal the pieces inspected.',
                'errors' => ['items_checked' => ['Passed plus failed must equal inspected.']]], 422);
        }
        $passRate = $itemsPassed / $itemsChecked;

        // A measurement more than the tolerance off spec fails the size check; the piece is redone.
        $tol = \App\Services\ProductionStageService::QC_TOLERANCE_INCHES;
        $overTolerance = [];
        foreach (self::MEASURE_DEV_FIELDS as $field => $label) {
            $dev = $request->input($field);
            if ($dev !== null && $dev !== '' && abs((float) $dev) > $tol) {
                $overTolerance[] = $label . ' ' . ((float) $dev > 0 ? '+' : '') . round((float) $dev, 2) . ' in';
            }
        }
        $sizeOk = $request->boolean('size_ok', false) && ! $overTolerance;

        // button_ok is optional: unanswered (no fasteners) it is stored NULL and does not block.
        $boolChecks = [
            $request->boolean('stitching_ok', false),
            $request->boolean('color_ok',     false),
            $sizeOk,
            $request->boolean('label_ok',     false),
            $request->boolean('finish_ok',    false),
            $request->input('button_ok') === null ? true : $request->boolean('button_ok'),
        ];
        $allBoolsPassed = ! in_array(false, $boolChecks, true);
        $failedChecks   = array_keys(array_filter(self::CHECK_LABELS, fn ($label, $key) => ! ($key === 'button_ok' && $request->input($key) === null)
            && ! ($key === 'size_ok' ? $sizeOk : $request->boolean($key, false)), ARRAY_FILTER_USE_BOTH));

        // A failed check means at least one piece failed it. Passing pieces in the same batch still count.
        if (! $allBoolsPassed && $itemsFailed < 1) {
            return response()->json(['message' => 'A failed check or an over-tolerance measurement needs at least one failed piece. Count the pieces that failed.',
                'errors' => ['items_failed' => ['Count at least one failed piece.']]], 422);
        }
        $passed = ($itemsFailed === 0 && $allBoolsPassed) ? 1 : 0;

        $notes = $request->input('notes');
        if ($request->filled('chest_dev_in') || $request->filled('length_dev_in') || $request->filled('sleeve_dev_in') || $request->filled('waist_dev_in') || $request->filled('shoulder_dev_in')) {
            $devs = [];
            foreach (self::MEASURE_DEV_FIELDS as $field => $label) {
                if ($request->input($field) !== null && $request->input($field) !== '') {
                    $devs[] = $label . ' ' . ((float) $request->input($field) > 0 ? '+' : '') . round((float) $request->input($field), 2);
                }
            }
            $notes = trim(($notes ? $notes . "\n" : '') . 'Measurement deviation (in): ' . implode(', ', $devs) . '.');
        }

        // Stage check, insert and qc_passed_at under one order-row lock, so a stage change cannot slip between them.
        // Only at the QC stage; an early pass would otherwise release the QC hold later (qcBlocked reads the latest checklist).
        $saved = DB::transaction(function () use ($request, $orderId, $passed, $itemsChecked, $itemsPassed, $itemsFailed, $sizeOk, $notes) {
            $order = DB::table('orders')->where('order_id', $orderId)->lockForUpdate()->first();
            if (!$order) {
                return response()->json(['message' => 'Order not found.'], 404);
            }
            if ($order->status !== 'qc') {
                return response()->json(['message' => "Order is at stage '{$order->status}', not 'qc'."], 422);
            }

            // Passed pieces can never exceed the pieces the order still needs: a piece is counted as passed once.
            $before = \App\Services\ProductionStageService::qcProgress($orderId);
            if ($itemsPassed > $before['remaining']) {
                if ($before['remaining'] === 0) {
                    return response()->json(['message' => "QC is already complete: all {$before['required']} pieces have passed inspection, so there is nothing left to inspect on order #{$orderId}.",
                        'qc_complete' => true,
                        'errors' => ['items_passed' => ['Every piece on this order has already passed inspection.']]], 422);
                }

                return response()->json(['message' => "Only {$before['remaining']} piece(s) still need to pass inspection; {$itemsPassed} were counted as passed.",
                    'errors' => ['items_passed' => ['More pieces passed than the order has left to inspect.']]], 422);
            }

            $id = DB::table('qc_checklists')->insertGetId([
                'order_id'     => $orderId,
                'checked_by'   => Auth::id(),
                'chest_cm'     => $request->input('chest_cm'),
                'length_cm'    => $request->input('length_cm'),
                'sleeve_cm'    => $request->input('sleeve_cm'),
                'waist_cm'     => $request->input('waist_cm'),
                'shoulder_cm'  => $request->input('shoulder_cm'),
                'stitching_ok' => $request->boolean('stitching_ok', false) ? 1 : 0,
                'color_ok'     => $request->boolean('color_ok',     false) ? 1 : 0,
                'size_ok'      => $sizeOk ? 1 : 0,
                'label_ok'     => $request->boolean('label_ok',     false) ? 1 : 0,
                'finish_ok'    => $request->boolean('finish_ok',    false) ? 1 : 0,
                'button_ok'    => $request->input('button_ok') === null ? null : ($request->boolean('button_ok') ? 1 : 0),
                'passed'       => $passed,
                'items_checked'=> $itemsChecked,
                'items_passed' => $itemsPassed,
                'items_failed' => $itemsFailed,
                'notes'        => $notes,
                'checked_at'   => now(),
                'created_at'   => now(),
                'updated_at'   => now(),
            ], 'check_id');

            if ($passed && \App\Services\ProductionStageService::qcProgress($orderId)['remaining'] === 0) {
                DB::table('orders')
                    ->where('order_id', $orderId)
                    ->update(['qc_passed_at' => now(), 'updated_at' => now()]);
            }

            return [$order, $id];
        });
        if ($saved instanceof \Illuminate\Http\JsonResponse) {
            return $saved;
        }
        [$order, $id] = $saved;

        $checklist = DB::table('qc_checklists')->where('check_id', $id)->first();

        $progress = \App\Services\ProductionStageService::qcProgress($orderId);
        $qcMessage = $passed
            ? "QC batch passed on order #{$orderId} ({$itemsPassed}/{$itemsChecked} pieces). {$progress['passed']}/{$progress['required']} pieces inspected and passed."
            : "QC found problems on order #{$orderId}: {$itemsFailed} piece(s) to redo. {$progress['remaining']} piece(s) still need to pass inspection.";
        $managerIds = DB::table('model_has_roles')->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('roles.name', 'manager')->pluck('model_has_roles.model_id');
        $now = now();
        foreach ($managerIds as $uid) {
            DB::table('notifications')->insert([
                'user_id' => $uid, 'order_id' => $orderId, 'message' => $qcMessage, 'type' => 'order_update',
                'is_read' => 0, 'date_sent' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        \App\Support\EmailNotify::users($managerIds, new \App\Notifications\PortalMailNotification(
            ($passed ? 'QC batch passed' : 'QC rework needed') . " on order #{$orderId}", [$qcMessage], 'Open order', "/admin/orders/{$orderId}"));

        // A pass after every QC piece was logged moves the order to Pressing now (no dummy re-log needed).
        $release = $passed ? (new \App\Services\ProductionStageService())->releaseQcHold($orderId) : ['advanced' => false, 'new_stage' => $order->status, 'message' => null];
        $checklist->checked_by_name = Auth::user()?->name;

        $rework = $failedChecks ? ': ' . implode(', ', array_map(fn ($k) => self::CHECK_LABELS[$k], $failedChecks)) . ' failed' : '';
        if ($overTolerance) {
            $rework .= ($rework ? '. ' : ': ') . 'Over the ' . $tol . ' inch tolerance (' . implode(', ', $overTolerance) . ')';
        }

        return response()->json([
            'checklist'        => $checklist,
            'passed'           => (bool) $passed,
            'pass_rate'        => round($passRate * 100, 1),
            'qc_complete'      => $progress['remaining'] === 0,
            'pieces_passed'    => $progress['passed'],
            'pieces_required'  => $progress['required'],
            'pieces_remaining' => $progress['remaining'],
            'pieces_failed_total' => $progress['failed_total'],
            'over_tolerance'   => $overTolerance,
            'advanced'         => $release['advanced'],
            'new_stage'        => $release['new_stage'],
            'message'          => $passed
                ? ($release['message'] ?? ($progress['remaining'] === 0
                    ? 'QC passed on every piece. The order moves to Pressing once all QC pieces are logged.'
                    : "Batch passed. {$progress['remaining']} piece(s) still need inspection."))
                : "Rework needed{$rework}. Redo the failed pieces and inspect them again.",
        ], 201);
    }

    // ── GET /api/admin/qc-checklists ──────────────────────────────────────────
    // QCChecklist.jsx history (read-only): every submitted checklist, newest first, with who recorded it and when.
    public function index(Request $request)
    {
        $request->validate([
            'order_id' => 'nullable|integer',
            'result'   => 'nullable|in:passed,failed',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $q = DB::table('qc_checklists')
            ->join('orders', 'orders.order_id', '=', 'qc_checklists.order_id')
            ->leftJoin('users', 'users.user_id', '=', 'qc_checklists.checked_by')
            ->select('qc_checklists.*', 'orders.garment_type', 'orders.status as order_status',
                DB::raw("COALESCE(users.name, 'Unknown user') as checked_by_name"))
            ->orderByDesc('qc_checklists.checked_at')->orderByDesc('qc_checklists.check_id');
        if ($request->filled('order_id')) $q->where('qc_checklists.order_id', (int) $request->input('order_id'));
        if ($request->filled('result'))   $q->where('qc_checklists.passed', $request->input('result') === 'passed' ? 1 : 0);
        return response()->json($q->paginate((int) $request->input('per_page', 25)));
    }
}