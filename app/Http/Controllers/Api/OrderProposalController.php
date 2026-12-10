<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BlocksUnorderableSets;
use App\Http\Controllers\Concerns\NotifiesOrderParties;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Notifications\OrderStatusNotification;
use App\Notifications\PortalMailNotification;
use App\Services\BillingService;
use App\Services\MaterialShortageService;
use App\Services\ProductionStageService;
use App\Services\QuotationService;
use App\Support\EmailNotify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// The proposal exchange (VFRB proposes a delivery date and total, the customer accepts or declines) and the down payment that follows.
class OrderProposalController extends Controller
{
    use BlocksUnorderableSets;
    use NotifiesOrderParties;

    // ── GET /api/admin/orders/{id}/suggested-date?lead_days= ──────────────────
    // Manager: suggested promised date from config('vfrb.lead_days_per_100'); lead_days overrides it.
    public function suggestedDate(Request $request, int $id)
    {
        $request->validate(['lead_days' => 'nullable|integer|min:1|max:365']);
        $order = DB::table('orders')->where('order_id', $id)->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $lead = $request->filled('lead_days') ? (int) $request->input('lead_days') : (int) config('vfrb.lead_days_per_100', 14);

        return response()->json([
            'suggested_promised_date' => Order::suggestedPromisedDate((int) $order->quantity_ordered, $lead)->toDateString(),
            'lead_days_per_100' => $lead,
        ]);
    }

    // ── POST /api/admin/orders/{id}/propose ───────────────────────────────────
    // Manager: proposes promised_date + total with a note (fabric availability, cheaper/better alternative, reason).
    public function propose(Request $request, int $id)
    {
        $order = DB::table('orders')->where('order_id', $id)->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $request->validate([
            'promised_date' => 'nullable|date|after:today',
            'lead_days' => 'nullable|integer|min:1|max:365',
            'total' => 'required_without:lines|nullable|numeric|gt:0|max:99999999.99', // orders.agreed_total is decimal(10,2)
            'proposal_note' => 'required|string|min:10|max:5000',
            'billable_unit' => 'nullable|in:set,piece',
            'lines' => 'nullable|array|min:1|max:30',
            'lines.*.description' => 'required_with:lines|string|min:2|max:200',
            'lines.*.unit' => 'nullable|in:set,piece',
            'lines.*.qty' => 'required_with:lines|integer|min:1|max:100000',
            'lines.*.unit_price' => 'required_with:lines|numeric|decimal:0,2|gt:0|max:99999999.99',
            'discount_amount' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'valid_until' => 'nullable|date|after:today',
        ], [
            'proposal_note.required' => 'Add a note for the customer: fabric availability, any cheaper or better alternative, and the reason for the date and total.',
        ]);

        // Itemized quote: the server adds the typed lines; a typed total must agree. Without lines the manual total works as before.
        $priced = null;
        $totalAmount = $request->input('total');
        if ($request->filled('lines')) {
            $priced = QuotationService::price($request->input('lines'), $request->input('billable_unit', 'piece'), $request->input('discount_amount'));
            if ($priced['discount'] > $priced['subtotal']) {
                return response()->json(['message' => 'The discount cannot be larger than the subtotal.', 'errors' => ['discount_amount' => ['The discount cannot be larger than the subtotal.']]], 422);
            }
            if ($priced['total'] < 1 || $priced['total'] > 9999999999) {
                return response()->json(['message' => 'The approved total must be above 0 and at most 99,999,999.99.', 'errors' => ['lines' => ['The approved total must be above 0 and at most 99,999,999.99.']]], 422);
            }
            if ($request->filled('total') && QuotationService::cents($request->input('total')) !== $priced['total']) {
                $m = 'The total you typed does not match the lines: they add up to '.QuotationService::money($priced['total']).'.';

                return response()->json(['message' => $m, 'errors' => ['total' => [$m]]], 422);
            }
            if ($err = QuotationService::reconcileError($priced, $id, (int) $order->quantity_ordered)) {
                return response()->json(['message' => $err, 'errors' => ['lines' => [$err]]], 422);
            }
            $totalAmount = QuotationService::money($priced['total']);
        } elseif ($request->filled('discount_amount') || $request->filled('billable_unit')) {
            return response()->json(['message' => 'A discount or billable unit needs itemized lines.', 'errors' => ['lines' => ['Add the quotation lines.']]], 422);
        }

        if ($blocked = $this->setBlock($order)) {
            return $blocked;
        }
        if ($order->status !== 'pending') {
            return response()->json(['message' => "Order #{$id} is {$order->status}; proposals can only be sent for pending orders."], 422);
        }
        if (($order->proposal_status ?? null) === 'accepted') {
            return response()->json(['message' => "The customer already accepted a proposal for order #{$id}."], 422);
        }

        $promised = $request->input('promised_date')
            ?: ($order->target_delivery_date ? substr((string) $order->target_delivery_date, 0, 10) : null)
            ?: Order::suggestedPromisedDate((int) $order->quantity_ordered, $request->filled('lead_days') ? (int) $request->input('lead_days') : null)->toDateString();

        if ($err = Order::promisedDateError($promised)) {
            return response()->json(['message' => $err, 'errors' => ['promised_date' => [$err]]], 422);
        }

        $stale = DB::transaction(function () use ($id, $promised, $request, $priced, $totalAmount) {
            $fresh = DB::table('orders')->where('order_id', $id)->lockForUpdate()->first();
            if (! $fresh || $fresh->status !== 'pending' || ($fresh->proposal_status ?? null) === 'accepted') {
                return true;
            }
            DB::table('orders')->where('order_id', $id)->update([
                'promised_date' => $promised,
                'agreed_total' => $totalAmount,
                'proposal_note' => $request->input('proposal_note'),
                'proposal_status' => 'pending',
                'updated_at' => now(),
            ]);
            QuotationService::record($id, $priced, QuotationService::cents($totalAmount), $request->input('proposal_note'), $promised, $request->input('valid_until'), Auth::id());
            AuditLog::record('order_proposal_sent', 'orders', $id);

            return false;
        });
        if ($stale) {
            return response()->json(['message' => "Order #{$id} changed while you were writing the proposal (the customer may have just accepted). Reload the order."], 422);
        }

        // The proposal is already committed; a notification or cache failure must not report it as unsent.
        try {
            $this->notifyCustomer($order->user_id, $id, "VFRB sent a proposal for order #{$id}: delivery by {$promised}. Please accept or decline.");
            EmailNotify::users([$order->user_id], new PortalMailNotification(
                "Proposal for your VFRB order #{$id}",
                ["Promised delivery date: {$promised}", "Note from VFRB: {$request->input('proposal_note')}", 'Please accept or decline the proposal in the portal.'],
                'Review proposal', "/orders/{$id}"));
            Cache::forget('dashboard_stats');
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => "Proposal sent for order #{$id}.", 'order' => DB::table('orders')->where('order_id', $id)->first(), 'quotation' => QuotationService::history($id)[0] ?? null]);
    }

    // ── GET /api/admin/orders/{id}/quotations ─────────────────────────────────
    // Manager/owner: every revision with lines, newest first, plus how the order's billed quantity compares with its physical pieces.
    public function quotations(int $id)
    {
        $order = DB::table('orders')->where('order_id', $id)->first(['order_id', 'quantity_ordered', 'agreed_total']);
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        return response()->json([
            'order_id' => $id,
            'quantity_ordered' => (int) $order->quantity_ordered,
            'physical_pieces' => ProductionStageService::physicalPieces($id),
            'approved_total' => $order->agreed_total,
            'quotations' => QuotationService::history($id),
        ]);
    }

    // ── GET /api/customer/orders/{id}/quotation ───────────────────────────────
    // The customer's own latest quotation with lines. Staff identities and internal notes stay out.
    public function customerQuotation(int $id)
    {
        $order = DB::table('orders')->where('order_id', $id)->where('user_id', Auth::id())->first(['order_id']);
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        $q = QuotationService::history($id)[0] ?? null;
        if (! $q) {
            return response()->json(['quotation' => null]);
        }

        return response()->json(['quotation' => collect($q)->only(['quotation_number', 'revision', 'status', 'billable_unit', 'subtotal', 'discount_amount', 'total', 'note', 'valid_until', 'promised_date', 'lines'])
            ->put('lines', array_map(fn ($l) => collect($l)->only(['position', 'description', 'unit', 'qty', 'unit_price', 'line_total'])->all(), $q['lines']))->all()]);
    }

    // ── POST /api/customer/orders/{id}/accept ─────────────────────────────────
    public function customerAcceptProposal(int $id)
    {
        $order = $this->customerProposalOrder($id);
        if ($order instanceof JsonResponse) {
            return $order;
        }
        if ($blocked = $this->setBlock($order)) {
            return $blocked;
        }
        $open = DB::table('order_quotations')->where('order_id', $id)->where('status', 'sent')->first();
        if ($open && $open->valid_until && substr((string) $open->valid_until, 0, 10) < now()->toDateString()) {
            return response()->json(['message' => "Quotation {$open->quotation_number} expired on ".substr((string) $open->valid_until, 0, 10).'. Please message VFRB for a new proposal.'], 422);
        }
        // Confirmation happens now, so the 7-day rule is checked against today.
        if ($err = Order::promisedDateError($order->promised_date)) {
            return response()->json(['message' => $err.' Please message VFRB for a new date.'], 422);
        }

        // One write claims the exact proposal the customer saw: a double click, or VFRB re-proposing a moment earlier, changes nothing here.
        $claimed = DB::table('orders')->where('order_id', $id)->where('user_id', Auth::id())
            ->where('status', 'pending')->where('proposal_status', 'pending')
            ->where('agreed_total', $order->agreed_total)->where('promised_date', $order->promised_date)
            ->update(['proposal_status' => 'accepted', 'status' => 'confirmed', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return response()->json(['message' => "The proposal for order #{$id} changed or was already answered. Please review it again."], 422);
        }
        QuotationService::respond($id, 'accepted');
        AuditLog::record('order_status_changed', 'orders', $id);

        $stockNote = app(MaterialShortageService::class)->summary($id);
        // Every order goes straight into production on acceptance; payment is due in full at delivery.
        (new ProductionStageService)->startProduction($id);
        $managerIds = $this->notifyManagers($id, "Customer accepted the proposal for order #{$id}. Production started; payment is due in full at delivery.".($stockNote ? " {$stockNote}" : ''));
        EmailNotify::users($managerIds, new PortalMailNotification(
            "Proposal accepted: order #{$id}", ["The customer accepted the proposal for order #{$id}. Production has started; payment is due in full at delivery."],
            'Open order', "/admin/orders/{$id}"));
        EmailNotify::users([$order->user_id], new OrderStatusNotification($id, 'confirmed'));

        Cache::forget('dashboard_stats');

        return response()->json(['message' => "Order #{$id} confirmed. Production has started.", 'order' => OrderController::clientMoney(OrderController::clientStatus(DB::table('orders')->where('order_id', $id)->first()))]);
    }

    // ── POST /api/customer/orders/{id}/decline { reason } ─────────────────────
    public function customerDeclineProposal(Request $request, int $id)
    {
        $request->validate(['reason' => 'required|string|min:5|max:2000'], [
            'reason.required' => 'Tell VFRB why you are declining so they can send a better proposal.',
        ]);
        $order = $this->customerProposalOrder($id);
        if ($order instanceof JsonResponse) {
            return $order;
        }

        $claimed = DB::table('orders')->where('order_id', $id)->where('user_id', Auth::id())
            ->where('status', 'pending')->where('proposal_status', 'pending')
            ->update(['proposal_status' => 'declined', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return response()->json(['message' => "The proposal for order #{$id} was already answered."], 422);
        }
        QuotationService::respond($id, 'declined');
        AuditLog::record('order_proposal_declined', 'orders', $id);

        // Kept in the order's message thread so the customer and VFRB both see the reason.
        $this->postOrderMessage($id, Auth::id(), "Proposal declined. Reason: {$request->input('reason')}");
        $managerIds = $this->notifyManagers($id, "Customer declined the proposal for order #{$id}. Reason: {$request->input('reason')}");
        EmailNotify::users($managerIds, new PortalMailNotification(
            "Proposal declined: order #{$id}", ["The customer declined the proposal for order #{$id}.", "Reason: {$request->input('reason')}"],
            'Open order', "/admin/orders/{$id}"));

        return response()->json(['message' => 'Proposal declined. VFRB has been told your reason.', 'order' => OrderController::clientMoney(OrderController::clientStatus(DB::table('orders')->where('order_id', $id)->first()))]);
    }

    // ── POST /api/customer/orders/{id}/message { body } ───────────────────────
    // Same thread, ownership check and staff notifications as MessageController::customerStore.
    public function customerProposalMessage(Request $request, int $id)
    {
        $request->merge(['order_id' => $id]);

        return app(MessageController::class)->customerStore($request);
    }

    // Owned, pending order with a pending proposal — or the 404/422 response to return.
    private function customerProposalOrder(int $id)
    {
        $order = DB::table('orders')->where('order_id', $id)->where('user_id', Auth::id())->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        if ($order->status !== 'pending' || ($order->proposal_status ?? null) !== 'pending') {
            return response()->json(['message' => "There is no open proposal for order #{$id}."], 422);
        }

        return $order;
    }
}
