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
use App\Support\EmailNotify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Support\PaymentPolicy;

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
            'total' => 'required|numeric|gt:0|max:99999999.99', // orders.agreed_total is decimal(10,2)
            'proposal_note' => 'required|string|min:10|max:5000',
        ], [
            'proposal_note.required' => 'Add a note for the customer: fabric availability, any cheaper or better alternative, and the reason for the date and total.',
        ]);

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

        $stale = DB::transaction(function () use ($id, $promised, $request) {
            $fresh = DB::table('orders')->where('order_id', $id)->lockForUpdate()->first();
            if (! $fresh || $fresh->status !== 'pending' || ($fresh->proposal_status ?? null) === 'accepted') {
                return true;
            }
            DB::table('orders')->where('order_id', $id)->update([
                'promised_date' => $promised,
                'agreed_total' => $request->input('total'),
                'proposal_note' => $request->input('proposal_note'),
                'proposal_status' => 'pending',
                'updated_at' => now(),
            ]);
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

        return response()->json(['message' => "Proposal sent for order #{$id}.", 'order' => DB::table('orders')->where('order_id', $id)->first()]);
    }

    // ── POST /api/admin/orders/{id}/down-payment ──────────────────────────────
    // Manager: records the down payment; production cannot start before this.
    public function recordDownPayment(Request $request, int $id)
    {
        $order = DB::table('orders')->where('order_id', $id)->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        if (PaymentPolicy::fullOnDelivery()) {
            return response()->json(['message' => 'VFRB no longer takes down payments. Payment is recorded in full once the order is delivered.'], 422);
        }
        $request->validate([
            'down_payment_amount' => 'required|numeric|min:0.01',
            'payment_method' => 'nullable|in:cash,gcash,ewallet,bank_transfer',
            'reference_no' => 'nullable|string|max:50',
        ]);

        if ($blocked = $this->setBlock($order)) {
            return $blocked;
        }
        if (in_array($order->status, ['completed', 'cancelled'], true)) {
            return response()->json(['message' => "Order #{$id} is {$order->status}; a down payment can no longer be recorded."], 422);
        }
        if (! empty($order->down_payment_received_at)) {
            return response()->json(['message' => "The down payment for order #{$id} was already recorded."], 422);
        }
        if ($order->status === 'pending') {
            return response()->json(['message' => "Order #{$id} is still pending; record the down payment after the customer accepts the proposal."], 422);
        }

        // Direct/bulk orders: at least 80% down, 20% on delivery. Subcontract orders
        // have no down payment: they are invoiced per delivery and paid after delivery.
        if ($order->order_type === 'subcontract') {
            return response()->json(['message' => "Subcontract order #{$id} is paid after delivery; no down payment is recorded."], 422);
        }
        if ($order->agreed_total === null) {
            return response()->json(['message' => "Set the order total (send a proposal) before recording a payment for order #{$id}."], 422);
        }
        $total = round((float) $order->agreed_total, 2);
        $amount = round((float) $request->input('down_payment_amount'), 2);
        $min = round($total * 0.8, 2);
        if ($amount < $min || $amount > $total) {
            $err = 'Direct orders need at least 80% down: between ₱'.number_format($min, 2).' and ₱'.number_format($total, 2).'.';

            return response()->json(['message' => $err, 'errors' => ['down_payment_amount' => [$err]]], 422);
        }

        $already = DB::transaction(function () use ($request, $id, $amount) {
            // Re-read under a lock so two simultaneous submits record one payment, one audit row and one receipt.
            $fresh = DB::table('orders')->where('order_id', $id)->lockForUpdate()->first();
            if (! $fresh || ! empty($fresh->down_payment_received_at)) {
                return true;
            }
            DB::table('orders')->where('order_id', $id)->update([
                'down_payment_amount' => $request->input('down_payment_amount'),
                'down_payment_received_at' => now(),
                'updated_at' => now(),
            ]);
            AuditLog::record('order_down_payment_received', 'orders', $id);

            // Receipt only when no payment was logged for this order yet, so a manual entry is never doubled.
            if (! DB::table('sales_transactions')->where('order_id', $id)->exists()) {
                app(BillingService::class)->recordPayment($id, $amount, $request->input('payment_method', 'bank_transfer'), 'down_payment',
                    null, 'Down payment', null, (int) $request->user()->user_id, $request->input('reference_no'));
            }

            return false;
        });
        if ($already) {
            return response()->json(['message' => "The down payment for order #{$id} was already recorded."], 422);
        }
        $this->notifyCustomer($order->user_id, $id, "VFRB received your down payment for order #{$id}.");
        (new ProductionStageService)->startProduction($id);

        return response()->json(['message' => "Down payment recorded for order #{$id}.", 'order' => DB::table('orders')->where('order_id', $id)->first()]);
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
        AuditLog::record('order_status_changed', 'orders', $id);

        $stockNote = app(MaterialShortageService::class)->summary($id);
        // Orders paid at delivery (all of them under full_on_delivery, subcontract always) go straight into production.
        $subcontract = ! PaymentPolicy::downPaymentRequired($order);
        (new ProductionStageService)->startProduction($id);
        $managerIds = $this->notifyManagers($id, "Customer accepted the proposal for order #{$id}. ".($subcontract ? 'Production started; payment is due in full at delivery.' : 'Order confirmed; waiting for the down payment.').($stockNote ? " {$stockNote}" : ''));
        EmailNotify::users($managerIds, new PortalMailNotification(
            "Proposal accepted: order #{$id}", [$subcontract ? "The customer accepted the proposal for order #{$id}. Production has started; payment is due in full at delivery." : "The customer accepted the proposal for order #{$id}. Record the down payment before production starts."],
            'Open order', "/admin/orders/{$id}"));
        EmailNotify::users([$order->user_id], new OrderStatusNotification($id, 'confirmed'));

        Cache::forget('dashboard_stats');

        return response()->json(['message' => $subcontract ? "Order #{$id} confirmed. Production has started." : "Order #{$id} confirmed. Production starts once VFRB receives the down payment.", 'order' => OrderController::clientMoney(OrderController::clientStatus(DB::table('orders')->where('order_id', $id)->first()))]);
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
