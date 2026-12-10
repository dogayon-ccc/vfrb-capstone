<?php

// app/Http/Controllers/Api/SalesTransactionController.php
// VFRB Enterprise — Sales Transactions (payment recording)
//
// SCHEMA VERIFIED against vfrb_db.sql:
//   sales_transactions: transaction_id (PK), order_id, processed_by,
//     amount_total, amount_paid, balance_due,
//     payment_method (bank_transfer only), bank (BDO|Metrobank),
//     payment_terms (full_payment only),
//     payment_date (date), or_number, completion_status (enum: processing|completed|cancelled),
//     notes, date_processed (timestamp)
//
// SalesTransactions.jsx sends:
//   POST: { order_id, amount_paid, payment_method, payment_terms, or_number, notes }
//   GET: returns paginated list with order + customer info
//
// PAYMENT TERMS per interview:
//   OTG/subcontract: Wednesday close → Friday bank transfer (BDO/Metrobank)
//   Direct (schools, hospitals): 80% DP + 20% on delivery
//   No consignment. No individual pieces.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BillingService;
use App\Support\Sql;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SalesTransactionController extends Controller
{
    // ── GET /api/admin/transactions ───────────────────────────────────────────
    // SalesTransactions.jsx list with total summary
    public function index(Request $request)
    {
        $perPage = (int) $request->input('per_page', 20);
        $search = $request->input('search', '');

        $query = $this->withActor()
            ->addSelect('orders.status as order_status', 'orders.color')
            ->orderByDesc('sales_transactions.date_processed');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', Sql::like(), "%{$search}%")
                    ->orWhere('users.organization_name', Sql::like(), "%{$search}%")
                    ->orWhere('sales_transactions.or_number', Sql::like(), "%{$search}%");
            });
        }

        return response()->json($query->paginate($perPage));
    }

    // ── GET /api/admin/transactions/{id} ──────────────────────────────────────
    public function show(int $id)
    {
        $txn = $this->withActor()->where('sales_transactions.transaction_id', $id)->first();

        if (! $txn) {
            return response()->json(['message' => 'Transaction not found.'], 404);
        }

        return response()->json($txn);
    }

    // Official Receipt PDF — proof of payment, distinct from the order invoice.
    public function downloadReceiptPdf(int $id)
    {
        $txn = $this->withActor()->where('sales_transactions.transaction_id', $id)->first();

        if (! $txn) {
            return response()->json(['message' => 'Transaction not found.'], 404);
        }

        $pdf = Pdf::loadView('pdf.receipt', [
            'txn' => (array) $txn,
            'labels' => app(BillingService::class)->labels(),
            'printedAt' => now()->format('F d, Y g:i A'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download("VFRB-Receipt-{$txn->or_number}.pdf");
    }

    // ── POST /api/admin/transactions ──────────────────────────────────────────
    // SalesTransactions.jsx payment form
    // Frontend sends: { order_id, amount_paid, payment_method, payment_terms, or_number, notes }
    // and, ONLY on an order's first-ever payment: amount_total.
    //
    // BUG-005 FIX (Aug 16 2026): sales_transactions has a UNIQUE KEY on
    // order_id (see App\Models\SalesTransaction docblock) — one row per
    // order, updated in place across payments. amount_paid on that row is
    // CUMULATIVE. The order's negotiated total lives on orders.agreed_total
    // (new column), set once on the first payment and read from there
    // (never re-taken from the request) on every payment after that.
    public function store(Request $request)
    {
        $request->validate([
            'order_id' => 'required|integer|exists:orders,order_id',
            'amount_paid' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'payment_method' => 'required|in:bank_transfer',
            'bank' => 'required|in:'.implode(',', BillingService::BANKS),
            'payment_terms' => 'nullable|in:full_payment',
            'or_number' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:1000',
            // Required only for an order's first payment — enforced below,
            // not here, because "required" depends on whether a
            // sales_transactions row already exists for this order.
            'amount_total' => 'nullable|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'reference_no' => 'nullable|string|max:50',
        ]);

        // The order total is a manager decision; staff record payments against it.
        if ($request->filled('amount_total') && ! $request->user()->isManager()) {
            return response()->json(['message' => 'Only an Administrator can set the order total.'], 403);
        }

        $newAmountPaid = (float) $request->input('amount_paid');

        // Locked transaction (race-safe on amount_paid); also writes the payment's RCT receipt.
        $result = app(BillingService::class)->recordPayment(
            (int) $request->input('order_id'),
            $newAmountPaid,
            $request->input('payment_method'),
            $request->input('payment_terms'),
            $request->input('or_number'),
            $request->input('notes'),
            $request->filled('amount_total') ? (float) $request->input('amount_total') : null,
            Auth::id(),
            $request->input('reference_no'),
            $request->input('bank'),
        );

        if (isset($result['error'])) {
            return response()->json($result['error'], 422);
        }
        $order = $result['order'];
        $txn = $result['txn'];
        $balanceDue = $result['balanceDue'];
        if ($balanceDue <= 0) {
            app(DeliveryController::class)->deliverIfPaid((int) $order->order_id);
        }

        // Notify customer of payment recorded
        $now = now();
        DB::table('notifications')->insert([
            'user_id' => $order->user_id,
            'order_id' => $order->order_id,
            'message' => 'Payment of ₱'.number_format($newAmountPaid, 2)." received for Order #{$order->order_id}."
                .($balanceDue > 0 ? ' Balance due: ₱'.number_format($balanceDue, 2).'.' : ' Account settled.'),
            'type' => 'payment',
            'title' => 'Payment Received',
            'is_read' => 0,
            'date_sent' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Cache::forget('dashboard_stats');

        return response()->json(
            $this->withActor()->where('sales_transactions.transaction_id', $txn->transaction_id)->first(),
            $txn->wasRecentlyCreated ? 201 : 200
        );
    }

    // Transaction rows with order, customer, and who recorded the payment and when; a deleted user never hides a row.
    private function withActor()
    {
        return DB::table('sales_transactions')
            ->join('orders', 'sales_transactions.order_id', '=', 'orders.order_id')
            ->join('users', 'orders.user_id', '=', 'users.user_id')
            ->leftJoin('users as staff', 'sales_transactions.processed_by', '=', 'staff.user_id')
            ->select(
                'sales_transactions.*',
                'orders.garment_type',
                'orders.quantity_ordered',
                'users.name as customer_name',
                'users.organization_name',
                DB::raw("COALESCE(staff.name, 'Unknown user') as processed_by_name"),
                DB::raw('COALESCE(sales_transactions.date_processed, sales_transactions.updated_at) as processed_at')
            );
    }
}
