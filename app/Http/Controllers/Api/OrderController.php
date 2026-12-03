<?php

// app/Http/Controllers/Api/OrderController.php
// VFRB Enterprise — Orders CRUD
//
// SCHEMA VERIFIED against vfrb_db.sql:
//   orders: order_id (PK), user_id, design_id, status (enum 11),
//     order_type (enum: direct|subcontract|bulk|rush),
//     payment_method, payment_terms, down_payment_amount,
//     quantity_ordered, sizing_type (enum: standard|custom),
//     target_delivery_date, negotiated_delivery_date,
//     discount_pct, notes, client_design_notes,
//     client_design_ref_file (path), ai_recommendation_status,
//     po_reference, color, garment_type, collar_type, sleeve_type,
//     pocket_type, studio_config (json), qc_required, qc_passed_at
//
//   measurements: measurement_id, user_id, order_id, type, size_label,
//     neck, chest, waist, hip, sleeve_length
//
//   material_recommendations (customer view = MaterialRecommendation::CUSTOMER_COLUMNS; no quantity columns)
//
// DELETED FOREVER: material_formulas, order_size_breakdown — zero references here.
//
// OrderWizard.jsx sends multipart/form-data with:
//   garment_type, collar_type, sleeve_type, color, order_type,
//   quantity_ordered, deadline (→ target_delivery_date), po_reference,
//   special_notes, sizing_type, sizes (JSON string), measurements (JSON string),
//   custom_qty, client_design_notes, studio_config (JSON string), design_ref_file
//
// Response: { order: { order_id, ... } }  — OrderWizard navigates to /customer/orders/{id}

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BlocksUnorderableSets;
use App\Http\Controllers\Concerns\NotifiesOrderParties;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RoleMiddleware;
use App\Models\AuditLog;
use App\Models\MaterialRecommendation;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderStatusNotification;
use App\Notifications\PortalMailNotification;
use App\Services\MaterialShortageService;
use App\Services\ProductionStageService;
use App\Support\EmailNotify;
use App\Support\FileUrl;
use App\Support\OrderStatusLabel;
use App\Support\SetOrder;
use App\Support\SafeRemoteImage;
use App\Support\SetPairs;
use App\Support\StudioGarments;
use App\Support\StudioSet;
use App\Support\UploadDisk;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class OrderController extends Controller
{
    // One submission can store up to three 5 MB images and write the order; the function limit is 60 s (vercel.json maxDuration).
    // The lock must outlive that whole request, and `finally` frees it earlier. A crashed request is blocked for at most this long.
    private const SUBMIT_LOCK_SECONDS = 60;

    // How long an identical Studio submission is answered with the order it already created.
    private const STUDIO_DEDUPE_SECONDS = 120;

    use NotifiesOrderParties;
    use BlocksUnorderableSets;

    // Direct/bulk: 80% down at confirmation; subcontract: paid in full after delivery.
    private static function paymentTermsFor(string $orderType): string
    {
        return $orderType === 'subcontract' ? 'full' : 'down';
    }

    // Mirrors SettingsController::logoDisk() exactly (Task B, Aug 31 2026) —
    // design_ref_file uploads were hardcoded to the local 'public' disk,
    // which Railway wipes on every redeploy (per DEPLOYMENT.md's ephemeral-
    // filesystem note). Cloudinary preferred when configured, 's3' as a
    // secondary fallback if that's ever finished, 'public' local-dev-only
    // as the last resort — same three-way priority, not a new mechanism.
    private function designRefDisk(): string
    {
        return UploadDisk::name();
    }

    // Drops keys only the server may write and stamps the server-validated garment, so a client config cannot forge set links or identity.
    private static function cleanDesignConfig(mixed $cfg, ?string $garment = null): array
    {
        $cfg = is_array($cfg) ? $cfg : [];
        unset($cfg['previewPng'], $cfg['uniformSet'], $cfg['studioSet']);
        if ($garment !== null) {
            $cfg['garment'] = $garment;
        }

        return $cfg;
    }

    // Stores one uploaded image and records its path, so a failed request removes exactly the files it created.
    private function storeUpload(Request $request, string $key, array &$created): ?string
    {
        $file = $request->file($key);
        if (! $file) {
            return null;
        }
        $path = $file->store('design-previews', $this->designRefDisk());
        if ($path === false) {
            throw new \RuntimeException('The design preview could not be stored.');
        }

        return $created[] = $path;
    }

    private function discardUploads(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                Storage::disk($this->designRefDisk())->delete($path);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    // Deliveries need somewhere to go; pickup does not.
    private function missingAddressResponse(Request $request): ?\Illuminate\Http\JsonResponse
    {
        if ($request->input('delivery_method') === 'pickup' || trim((string) $request->input('delivery_address')) !== '') {
            return null;
        }
        $msg = 'Enter where VFRB should deliver, or choose pickup.';

        return response()->json(['message' => $msg, 'errors' => ['delivery_address' => [$msg]]], 422);
    }

    // Resolves a stored design_ref_file path into a real, loadable URL on
    // whatever disk is currently configured. Matches SettingsController's
    // read-time resolution for logo_url — same known simplification: a
    // file uploaded under a since-changed disk config would resolve wrong.
    // Not solved here since SettingsController doesn't solve it either;
    // consistent with the existing convention rather than a new one.
    private function resolveDesignRefUrl($rawPath): ?string
    {
        if (! $rawPath) {
            return null;
        }

        return FileUrl::for($this->designRefDisk(), $rawPath);
    }

    // Resolves the Design Studio preview image for one order. Orders created
    // before 2026_09_16 have no preview file and still carry the base64
    // previewPng inside studio_config, so fall back to that rather than
    // showing them as having no design.
    private function resolveDesignPreviewUrl($order): ?string
    {
        if (! empty($order->client_design_preview_file)) {
            return $this->resolveDesignRefUrl($order->client_design_preview_file);
        }

        $cfg = is_array($order->studio_config)
            ? $order->studio_config
            : json_decode($order->studio_config ?? '', true);

        return $cfg['previewPng'] ?? null;
    }

    // ── GET /api/customer/orders ──────────────────────────────────────────────
    // Orders.jsx + Messages.jsx + AIMaterials.jsx: paginated order list
    // Supports ?status=active to filter in-production orders
    public function customerIndex(Request $request)
    {
        $userId = Auth::id();
        $status = $request->input('status', '');
        $perPage = (int) $request->input('per_page', 20);

        $query = DB::table('orders')
            ->where('user_id', $userId)
            ->orderByDesc('created_at');

        if ($status === 'active') {
            $query->whereNotIn('status', ['completed', 'cancelled']);
        } elseif ($status) {
            // Comma-separated statuses: ?status=pattern,cutting,sewing
            $statuses = array_map('trim', explode(',', $status));
            $query->whereIn('status', $statuses);
        }

        $page = $query->paginate($perPage);
        $page->getCollection()->transform(fn ($o) => self::clientMoney(self::clientStatus($o)));

        return response()->json($page);
    }

    // Clients see pending / confirmed / in_production / completed / cancelled; stage names stay inside VFRB.
    public static function clientStatus($o)
    {
        if (isset($o->status) && ! in_array($o->status, ['pending', 'confirmed', 'completed', 'cancelled'], true)) {
            $o->status = 'in_production';
        }

        return $o;
    }

    // Customers never receive money, payment or QC fields; payments are recorded by VFRB once received.
    public static function clientMoney($o)
    {
        // The customer accepts or declines a quoted total, so that one figure is shown while a proposal is open or accepted; no other money field is.
        $quoted = in_array($o->proposal_status ?? null, ['pending', 'accepted'], true) && ($o->agreed_total ?? null) !== null ? round((float) $o->agreed_total, 2) : null;
        unset($o->agreed_total, $o->discount_rate, $o->discount_pct, $o->down_payment_amount, $o->payment_method, $o->payment_terms, $o->qc_required, $o->qc_passed_at);
        $o->proposal_total = $quoted;

        return $o;
    }

    // ── GET /api/customer/orders/{id} ─────────────────────────────────────────
    // OrderDetail.jsx: { order, recommendations, production_stages }
    public function customerShow(int $id)
    {
        $order = DB::table('orders')
            ->where('order_id', $id)
            ->where('user_id', Auth::id())
            ->first();

        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $order = self::clientMoney(self::clientStatus($order));

        // Decode studio_config JSON for the frontend color zones
        if ($order->studio_config) {
            $order->studio_config = json_decode($order->studio_config, true);
        }

        // FIX (Task B, Aug 31 2026): was returning the raw stored path,
        // leaving fileUrl.js's getStorageUrl() to guess how to build a
        // loadable URL from it — worked by luck when everything lived on
        // the local 'public' disk, breaks the moment designRefDisk()
        // resolves to 'cloudinary'. Resolve it here instead, same as
        // SettingsController does for logo_url.
        $order->client_design_ref_file = $this->resolveDesignRefUrl($order->client_design_ref_file);
        $order->design_preview_url = $this->resolveDesignPreviewUrl($order);
        $order->design_3d_snapshot_url = $this->resolveDesignRefUrl($order->client_design_3d_snapshot_file ?? null);
        $order->size_matrix = $this->sizeMatrix($id);

        // Attach AI recommendations
        $recommendations = DB::table('material_recommendations')
            ->where('order_id', $id)
            ->orderBy('display_order')
            ->get(MaterialRecommendation::CUSTOMER_COLUMNS)
            ->each(fn ($r) => $r->ai_note = MaterialRecommendation::customerNote($r->ai_note, $r->category));

        $recSource = Schema::hasColumn('material_recommendations', 'rec_source')
            ? DB::table('material_recommendations')->where('order_id', $id)->value('rec_source') : null;

        return response()->json([
            'order' => $order,
            'recommendations' => $recommendations,
            'recommendation_source' => in_array($recSource, ['ai', 'catalog_default'], true) ? $recSource : null,
            'production_stages' => (object) [], // hidden from clients
        ]);
    }

    // {top:{S:10,..}, bottom:{..}} for set orders; null for legacy orders whose size rows carry no piece.
    private function sizeMatrix(int $id): ?array
    {
        $rows = DB::table('measurements')->where('order_id', $id)->whereNotNull('piece')->orderBy('measurement_id')->get(['piece', 'size_label', 'qty']);
        if ($rows->isEmpty()) {
            return null;
        }
        $out = ['top' => [], 'bottom' => []];
        foreach ($rows as $r) {
            $out[$r->piece][$r->size_label] = (int) $r->qty;
        }

        return $out;
    }

    // ── POST /api/customer/orders ─────────────────────────────────────────────
    // OrderWizard.jsx sends multipart/form-data
    public function customerStore(Request $request)
    {
        // FIX (Sept 22 2026 — design-gate audit): client_design_notes was
        // 'nullable' here while OrderWizard.jsx's own validate() has
        // *always* required it (15+ chars, Step 0) before letting the
        // customer past Step 1. That made the requirement frontend-only —
        // a direct POST to this endpoint (curl/Postman/a modified client)
        // could create an order with a garment_type and a quantity and
        // nothing describing what to actually make. Mirroring the
        // frontend's own rule here, not inventing a stricter one: both
        // real submission paths (Studio-prefilled notes in the mount
        // effect, or manually typed) already clear 15 chars, so this
        // closes the bypass without changing behavior for any real
        // customer. It does NOT require studio_config or design_ref_file
        // specifically — the frontend never required either of those on
        // their own, only the description, so making that a new hard
        // requirement here would be a scope decision beyond "close the
        // bypass," not a bug fix.
        //
        // Also added: 'deadline' => 'after:today'. Nothing — frontend or
        // backend — previously rejected a past date; the <input
        // type="date"> has no min attribute and validate() never checks
        // it. A blank/omitted deadline is still fine (nullable); a
        // supplied one must be in the future.
        // Date, total, status and down payment are VFRB's to set (via propose / down-payment), never the customer's.
        $blocked = array_values(array_filter(Order::MANAGER_ONLY_FIELDS, fn ($f) => $request->has($f)));
        if ($blocked) {
            return response()->json([
                'message' => 'Only VFRB can set the promised date, total, status or down payment. Remove: '.implode(', ', $blocked).'.',
                'errors' => array_fill_keys($blocked, ['Only VFRB can set this field.']),
            ], 422);
        }

        if ($request->filled('reference_validation_id')) {
            return $this->storeSetOrder($request);
        }
        if ($request->filled('studio_set')) {
            return $this->storeStudioOrder($request);
        }
        // Every new order is a validated complete set. Historical single-piece orders stay readable; no flag re-opens this path.
        return response()->json(['message' => 'Upload a complete uniform-set reference and enter top and bottom sizes to place an order.', 'errors' => ['reference_validation_id' => ['A validated uniform-set reference is required.']]], 422);
    }

    // ── Complete uniform set: one parent order, one top matrix, one bottom matrix ──
    // The reference verdict comes from reference_validations (written by the server), never from the request.
    private function storeSetOrder(Request $request)
    {
        $minDate = now()->addDays((int) config('vfrb.min_promised_days', 7))->toDateString();
        $request->validate([
            'reference_validation_id' => 'required|integer',
            'size_matrix' => 'required|string',
            'quantity_ordered' => 'nullable|integer',
            'fabric_type' => 'nullable|string|max:100',
            'delivery_address' => 'nullable|string|max:1000',
            'delivery_method' => 'nullable|in:vfrb_deliver,pickup',
            'color' => 'nullable|string|max:50',
            'preferred_date' => 'nullable|date|after_or_equal:'.$minDate,
            'deadline' => 'nullable|date|after_or_equal:'.$minDate,
            'po_reference' => 'nullable|string|max:100',
            'client_design_notes' => 'nullable|string|max:2000',
            'special_notes' => 'nullable|string|max:2000',
            'studio_config' => 'nullable|string',
            'design_preview_file' => 'nullable|file|mimes:png|max:5120',
            'design_3d_snapshot_file' => 'nullable|file|mimes:png|max:5120',
        ]);

        if ($missing = $this->missingAddressResponse($request)) {
            return $missing;
        }

        [$matrix, $err] = SetOrder::normalise($request->input('size_matrix'));
        $err ??= $matrix ? SetOrder::check($matrix) : null;
        if (! $err && $request->filled('quantity_ordered') && (int) $request->input('quantity_ordered') !== array_sum($matrix['top'])) {
            $err = 'The quantity does not match the size matrices.';
        }
        if (! $err && $request->filled('studio_config') && ! is_array(json_decode($request->input('studio_config'), true))) {
            $err = 'The saved design could not be read. Re-open it in Design Studio and try again.';
        }
        if ($err) {
            return response()->json(['message' => $err, 'errors' => ['size_matrix' => [$err]]], 422);
        }

        $val = DB::table('reference_validations')->where('id', $request->input('reference_validation_id'))->where('user_id', Auth::id())->first();
        if (! $val || ! in_array($val->status, SetOrder::ORDERABLE, true) || $val->order_id || ! $val->top_garment || ! $val->bottom_garment) {
            return response()->json(['message' => 'This reference is not confirmed as a complete uniform set. Upload it again or wait for VFRB review.'], 422);
        }
        $bytes = null;
        try {
            $bytes = Storage::disk(UploadDisk::name())->get($val->path);
        } catch (\Throwable) {
        }
        if (! SetPairs::approved($val->top_garment, $val->bottom_garment)) {
            return response()->json(['message' => 'This top and bottom are not an approved VFRB set. VFRB will review it.'], 422);
        }
        if (! is_string($bytes) || ! hash_equals($val->sha256, hash('sha256', $bytes))) {
            return response()->json(['message' => 'The uploaded reference could not be re-checked. Please upload it again.'], 422);
        }

        $lock = Cache::lock('order-submit:'.Auth::id().':set:'.$val->id, self::SUBMIT_LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json(['message' => 'Your previous order submission is still being processed. Please wait a moment before trying again.'], 409);
        }

        $studioConfig = null;
        if ($request->filled('studio_config')) {
            $studioConfig = json_encode(self::cleanDesignConfig(json_decode($request->input('studio_config'), true), $val->top_garment));
        }
        $sets = array_sum($matrix['top']);

        $stored = [];
        try {
            $previewPath = $this->storeUpload($request, 'design_preview_file', $stored);
            $snapshotPath = Schema::hasColumn('orders', 'client_design_3d_snapshot_file') ? $this->storeUpload($request, 'design_3d_snapshot_file', $stored) : null;

            $orderId = DB::transaction(function () use ($request, $val, $matrix, $sets, $previewPath, $snapshotPath, $studioConfig) {
                $fresh = DB::table('reference_validations')->where('id', $val->id)->lockForUpdate()->first();
                if ($fresh->order_id) {
                    abort(422, 'This reference was already used for an order.');
                }
                $orderId = DB::table('orders')->insertGetId(($snapshotPath ? ['client_design_3d_snapshot_file' => $snapshotPath] : []) + [
                    'user_id' => Auth::id(),
                    'garment_type' => $val->top_garment.' + '.$val->bottom_garment,
                    'color' => $request->input('color'),
                    'quantity_ordered' => $sets,
                    'order_type' => 'direct',
                    'payment_terms' => self::paymentTermsFor('direct'),
                    'sizing_type' => 'standard',
                    'target_delivery_date' => $request->input('preferred_date') ?: $request->input('deadline'),
                    'fabric_type' => $request->input('fabric_type'),
                    'delivery_address' => $request->input('delivery_method') === 'pickup' ? null : trim((string) $request->input('delivery_address')),
                    'delivery_method' => $request->input('delivery_method') ?: 'vfrb_deliver',
                    'po_reference' => $request->input('po_reference'),
                    'client_design_notes' => $request->input('client_design_notes'),
                    'client_design_ref_file' => $val->path,
                    'reference_validation_id' => $val->id,
                    'client_design_preview_file' => $previewPath,
                    'studio_config' => $studioConfig,
                    'status' => 'pending',
                    'ai_recommendation_status' => 'not_requested',
                    'qc_required' => 1,
                    'notes' => $request->input('special_notes'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ], 'order_id');

                DB::table('reference_validations')->where('id', $val->id)->update(['order_id' => $orderId, 'updated_at' => now()]);
                foreach ($matrix as $piece => $row) {
                    foreach ($row as $size => $qty) {
                        if ($qty > 0) {
                            DB::table('measurements')->insert(['order_id' => $orderId, 'user_id' => Auth::id(), 'type' => 'standard',
                                'size_label' => $size, 'piece' => $piece, 'qty' => $qty, 'created_at' => now(), 'updated_at' => now()]);
                        }
                    }
                }
                $managerIds = $this->notifyManagers($orderId, "New uniform-set order #$orderId submitted by customer ({$sets} sets).");
                EmailNotify::users($managerIds, new PortalMailNotification(
                    "New VFRB order #{$orderId}", ["A customer submitted set order #{$orderId} ({$sets} sets). It is waiting for review and confirmation."],
                    'Review order', "/admin/orders/{$orderId}"));

                return $orderId;
            });

            Cache::forget('dashboard_stats');
            $order = DB::table('orders')->where('order_id', $orderId)->first();
            if ($order->studio_config) {
                $order->studio_config = json_decode($order->studio_config, true);
            }

            return response()->json(['order' => self::clientMoney(self::clientStatus($order))], 201);
        } catch (\Throwable $e) {
            $this->discardUploads($stored);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    // ── Design Studio order: one parent order, no uploaded reference ──────────────
    // A two-piece set (top + bottom, pair must be on approved_set_pairs) or one full-length garment (dress, coverall).
    // The server never accepts a client-supplied reference id here; the pair and each garment's role are decided from server lists.
    private function storeStudioOrder(Request $request)
    {
        $minDate = now()->addDays((int) config('vfrb.min_promised_days', 7))->toDateString();
        $request->validate([
            'studio_set' => 'required|string|max:600000',
            'size_matrix' => 'required|string',
            'quantity_ordered' => 'nullable|integer',
            'fabric_type' => 'nullable|string|max:100',
            'delivery_address' => 'nullable|string|max:1000',
            'delivery_method' => 'nullable|in:vfrb_deliver,pickup',
            'color' => 'nullable|string|max:50',
            'preferred_date' => 'nullable|date|after_or_equal:'.$minDate,
            'deadline' => 'nullable|date|after_or_equal:'.$minDate,
            'po_reference' => 'nullable|string|max:100',
            'client_design_notes' => 'nullable|string|max:2000',
            'special_notes' => 'nullable|string|max:2000',
            'piece_previews' => 'nullable|array',
            'piece_previews.*' => 'file|mimes:png|max:5120',
            'design_3d_snapshot_file' => 'nullable|file|mimes:png|max:5120',
        ]);
        if ($missing = $this->missingAddressResponse($request)) {
            return $missing;
        }
        $fail = fn (string $field, string $msg) => response()->json(['message' => $msg, 'errors' => [$field => [$msg]]], 422);

        $set = json_decode($request->input('studio_set'), true);
        $pieces = is_array($set) && is_array($set['pieces'] ?? null) ? $set['pieces'] : [];
        $keys = array_keys($pieces);
        sort($keys);
        $slots = $keys === ['bottom', 'top'] ? SetOrder::PIECES : ($keys === SetOrder::SINGLE ? SetOrder::SINGLE : null);
        if (! $slots) {
            return $fail('studio_set', 'Send the top and bottom of a uniform set, or one full-length garment.');
        }

        $garments = [];
        $configs = [];
        foreach ($slots as $slot) {
            $piece = is_array($pieces[$slot] ?? null) ? $pieces[$slot] : [];
            $garment = $piece['garment'] ?? null;
            $role = is_string($garment) ? StudioGarments::role($garment) : null;
            if ($role !== $slot) {
                return $fail('studio_set', $role === 'full' && $slot !== 'full'
                    ? 'A full-length garment is ordered on its own, not as part of a two-piece set.'
                    : "The {$slot} is not a garment VFRB offers for that part.");
            }
            if (! is_array($piece['studio_config'] ?? null)) {
                return $fail('studio_set', 'The saved design could not be read. Re-open it in Design Studio and try again.');
            }
            $garments[$slot] = $garment;
            $configs[$slot] = self::cleanDesignConfig($piece['studio_config'], $garment);
        }

        [$matrix, $err] = SetOrder::normalise($request->input('size_matrix'), $slots);
        $err ??= $matrix ? SetOrder::check($matrix) : null;
        if (! $err && $request->filled('quantity_ordered') && (int) $request->input('quantity_ordered') !== array_sum($matrix[$slots[0]])) {
            $err = 'The quantity does not match the size matrices.';
        }
        if ($err) {
            return $fail('size_matrix', $err);
        }
        if ($slots === SetOrder::PIECES && ! SetPairs::approved($garments['top'], $garments['bottom'])) {
            return $fail('studio_set', 'This top and bottom are not an approved VFRB set yet. Choose another pairing or contact VFRB.');
        }

        $dedupe = 'studio-order:'.Auth::id().':'.sha1($request->input('studio_set').'|'.$request->input('size_matrix'));
        $lock = Cache::lock('order-submit:'.Auth::id().':studio:'.sha1($dedupe), self::SUBMIT_LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json(['message' => 'Your previous order submission is still being processed. Please wait a moment before trying again.'], 409);
        }

        $stored = [];
        try {
            // Checked only once the lock is held, so a request that waited sees the order the first one finished.
            if ($existing = Cache::get($dedupe)) {
                return response()->json(['message' => "You already submitted this design as order #{$existing}.", 'order_id' => $existing], 409);
            }

            $pieceData = [];
            foreach ($slots as $slot) {
                $pieceData[$slot] = ['garment' => $garments[$slot], 'config' => $configs[$slot], 'preview' => $this->storeUpload($request, "piece_previews.$slot", $stored)];
            }
            $snapshotPath = Schema::hasColumn('orders', 'client_design_3d_snapshot_file') ? $this->storeUpload($request, 'design_3d_snapshot_file', $stored) : null;
            // Legacy readers use the top-level config (the first piece); studioSet keeps every piece. It is assigned last: only the server writes it.
            $studioConfig = $configs[$slots[0]];
            $studioConfig['studioSet'] = ['kind' => count($slots) === 2 ? 'set' : 'single', 'pieces' => $pieceData];
            $studioConfig = json_encode($studioConfig);
            $qty = array_sum($matrix[$slots[0]]);
            $label = count($slots) === 2 ? 'uniform-set order' : 'order';

            $orderId = DB::transaction(function () use ($request, $matrix, $slots, $garments, $pieceData, $studioConfig, $snapshotPath, $qty, $label) {
                $orderId = DB::table('orders')->insertGetId(($snapshotPath ? ['client_design_3d_snapshot_file' => $snapshotPath] : []) + [
                    'user_id' => Auth::id(),
                    'garment_type' => implode(' + ', $garments),
                    'color' => $request->input('color'),
                    'quantity_ordered' => $qty,
                    'order_type' => 'direct',
                    'payment_terms' => self::paymentTermsFor('direct'),
                    'sizing_type' => 'standard',
                    'target_delivery_date' => $request->input('preferred_date') ?: $request->input('deadline'),
                    'fabric_type' => $request->input('fabric_type'),
                    'delivery_address' => $request->input('delivery_method') === 'pickup' ? null : trim((string) $request->input('delivery_address')),
                    'delivery_method' => $request->input('delivery_method') ?: 'vfrb_deliver',
                    'po_reference' => $request->input('po_reference'),
                    'client_design_notes' => $request->input('client_design_notes'),
                    'client_design_ref_file' => null,
                    'reference_validation_id' => null,
                    'client_design_preview_file' => $pieceData[$slots[0]]['preview'],
                    'studio_config' => $studioConfig,
                    'status' => 'pending',
                    'ai_recommendation_status' => 'not_requested',
                    'qc_required' => 1,
                    'notes' => $request->input('special_notes'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ], 'order_id');

                foreach ($matrix as $piece => $row) {
                    foreach ($row as $size => $n) {
                        if ($n > 0) {
                            DB::table('measurements')->insert(['order_id' => $orderId, 'user_id' => Auth::id(), 'type' => 'standard',
                                'size_label' => $size, 'piece' => $piece, 'qty' => $n, 'created_at' => now(), 'updated_at' => now()]);
                        }
                    }
                }
                $managerIds = $this->notifyManagers($orderId, "New {$label} #$orderId submitted by customer ({$qty} sets).");
                EmailNotify::users($managerIds, new PortalMailNotification(
                    "New VFRB order #{$orderId}", ["A customer submitted Design Studio {$label} #{$orderId} ({$qty}). It is waiting for review and confirmation."],
                    'Review order', "/admin/orders/{$orderId}"));

                return $orderId;
            });

            Cache::put($dedupe, $orderId, self::STUDIO_DEDUPE_SECONDS);
            Cache::forget('dashboard_stats');
            $order = DB::table('orders')->where('order_id', $orderId)->first();
            $order->studio_config = json_decode($order->studio_config, true);

            return response()->json(['order' => self::clientMoney(self::clientStatus($order))], 201);
        } catch (\Throwable $e) {
            $this->discardUploads($stored);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    // ── GET /api/customer/dashboard ───────────────────────────────────────────
    // CustomerDashboard.jsx KPI stats
    public function customerDashboard()
    {
        $userId = Auth::id();

        $totalOrders = DB::table('orders')->where('user_id', $userId)->count();
        $inProduction = DB::table('orders')
            ->where('user_id', $userId)
            ->whereNotIn('status', ['pending', 'completed', 'cancelled'])
            ->count();
        $completedOrders = DB::table('orders')
            ->where('user_id', $userId)
            ->where('status', 'completed')
            ->count();

        return response()->json([
            'total_orders' => $totalOrders,
            'in_production' => $inProduction,
            'completed_orders' => $completedOrders,
        ]);
    }

    // ── GET /api/admin/orders ─────────────────────────────────────────────────
    // Orders.jsx, QCChecklist.jsx, ProductionTracking.jsx, SalesTransactions.jsx
    // Supports ?status=qc, ?status=pattern,cutting,sewing, ?per_page=50
    public function adminIndex(Request $request)
    {
        $status = $request->input('status', '');
        $perPage = min((int) $request->input('per_page', 20), 100);

        $query = DB::table('orders')
            ->join('users', 'orders.user_id', '=', 'users.user_id')
            ->select(
                'orders.*',
                'users.name as customer_name',
                'users.organization_name',
                'users.contact_number as customer_contact',
                'users.client_type'
            )
            ->orderByDesc('orders.created_at');

        if ($status) {
            if ($status === 'production') {
                $statuses = ['pattern', 'segregation', 'cutting', 'sewing', 'qc', 'pressing', 'packing'];
            } else {
                $statuses = array_map('trim', explode(',', $status));
            }
            $query->whereIn('orders.status', $this->stationStatuses($request, $statuses));
        }

        $result = $query->paginate($perPage);

        // Legacy orders (pre-2026_09_16) carry a base64 previewPng inside
        // studio_config. This list never renders it, so drop it from the
        // payload — 20 rows per page of ~150-500KB each otherwise.
        $result->getCollection()->transform(function ($o) {
            if ($o->studio_config) {
                $cfg = json_decode($o->studio_config, true);
                unset($cfg['previewPng']);
                $o->studio_config = $cfg;
            }
            $o->design_preview_url = $o->client_design_preview_file
                ? $this->resolveDesignRefUrl($o->client_design_preview_file)
                : null;

            return $o;
        });

        return response()->json($result);
    }

    // A station only sees production orders at its own stage or still upstream of it.
    private function stationStatuses(Request $request, array $statuses): array
    {
        $stage = $request->user()->assigned_stage;
        if (! $stage || RoleMiddleware::roleOf($request) !== 'staff') {
            return $statuses;
        }
        $stages = ProductionStageService::productionStages();
        $later = array_slice($stages, array_search($stage, $stages, true) + 1);

        return array_values(array_diff($statuses, $later));
    }

    // ── GET /api/admin/orders/{id} ────────────────────────────────────────────
    // Invoice.jsx (and other admin detail pages) expect order.user.*,
    // order.recommendations[] (with nested .material for stock lookups),
    // and order.transactions[] for the payment summary. None of these were
    // ever attached before — Invoice.jsx's BOM table and Payment Summary
    // silently rendered empty/zeroed no matter what was in the database.
    public function adminShow(int $id)
    {
        $order = $this->buildOrderDetail($id);
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $tracking = DB::table('order_production_tracking')
            ->where('order_id', $id)->get()->keyBy('stage');

        return response()->json([
            'order' => $order,
            'tracking' => $tracking,
        ]);
    }

    // GET /api/admin/orders/{id}/spec-sheet: price-free design spec sheet built from studio_config.
    public function adminSpecSheet(int $id)
    {
        return $this->specSheet($id, null);
    }

    // GET /api/customer/orders/{id}/spec-sheet: same sheet, own orders only.
    public function customerSpecSheet(int $id)
    {
        return $this->specSheet($id, Auth::id());
    }

    private function specSheet(int $id, ?int $userId)
    {
        $order = DB::table('orders')
            ->join('users', 'orders.user_id', '=', 'users.user_id')
            ->where('orders.order_id', $id)
            ->when($userId, fn ($q) => $q->where('orders.user_id', $userId))
            ->first(['orders.order_id', 'orders.status', 'orders.quantity_ordered', 'orders.sizing_type', 'orders.studio_config',
                'orders.client_design_preview_file', 'users.name as customer_name', 'users.organization_name']);
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        if ($userId) {
            $order->status = OrderStatusLabel::for($order->status);
        }
        $cfg = json_decode($order->studio_config ?? '', true);
        if (! is_array($cfg)) {
            return response()->json(['message' => 'This order has no Design Studio design.'], 422);
        }

        $layers = [];
        foreach (['Front' => 'frontOverlays', 'Back' => 'backOverlays'] as $face => $key) {
            foreach ((array) ($cfg[$key] ?? []) as $o) {
                if (! is_array($o) || empty($o['__logo']) && empty($o['__text'])) {
                    continue;
                }
                $sx = (float) ($o['scaleX'] ?? 1);
                $sy = (float) ($o['scaleY'] ?? 1);
                $layers[] = [
                    'face' => $face,
                    'kind' => ! empty($o['__text']) ? 'Text' : (! empty($o['__artwork']) ? 'Artwork' : 'Logo'),
                    'text' => $o['text'] ?? null,
                    'font' => $o['fontFamily'] ?? null,
                    'fill' => is_string($o['fill'] ?? null) ? strtoupper($o['fill']) : null,
                    'x' => round((float) ($o['left'] ?? 0)),
                    'y' => round((float) ($o['top'] ?? 0)),
                    'w' => round((float) ($o['width'] ?? 0) * $sx),
                    'h' => round((float) ($o['height'] ?? 0) * $sy),
                    'angle' => round((float) ($o['angle'] ?? 0)),
                    'img' => empty($o['__text']) ? $this->pdfImage($o['src'] ?? null) : null,
                ];
            }
        }

        $pdf = Pdf::loadView('pdf.spec-sheet', [
            'order' => $order,
            'cfg' => $cfg,
            'zones' => array_filter((array) ($cfg['colors'] ?? []), fn ($hex) => is_string($hex) && $hex !== ''),
            'layers' => $layers,
            'sizes' => DB::table('measurements')->where('order_id', $id)->orderBy('measurement_id')->get(['type', 'size_label', 'qty']),
            'preview' => $this->pdfImage($order->client_design_preview_file ? $this->resolveDesignRefUrl($order->client_design_preview_file) : ($cfg['previewPng'] ?? null)),
            'printedAt' => now()->format('F d, Y g:i A'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download("VFRB-Spec-Sheet-ORD-{$id}.pdf");
    }

    // dompdf has remote loading off, so images are embedded here. SafeRemoteImage blocks SSRF (host allowlist, public IPs only, no redirects).
    private function pdfImage(?string $src): ?string
    {
        return SafeRemoteImage::dataUrl($src);
    }

    // ── GET /api/admin/orders/{id}/invoice-pdf ────────────────────────────────
    // Real, downloadable invoice — barryvdh/laravel-dompdf was already in
    // composer.json but wired to ZERO routes before this. Reuses the exact
    // same data buildOrderDetail() feeds to the on-screen Invoice.jsx, so the
    // PDF and the screen can never silently disagree with each other.
    public function downloadInvoicePdf(int $id)
    {
        $order = $this->buildOrderDetail($id);
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        // Blade view uses array access ($order['field']) — flatten the
        // mixed stdClass/array structure buildOrderDetail() returns.
        $orderArray = json_decode(json_encode($order), true);

        $pdf = Pdf::loadView('pdf.invoice', [
            'order' => $orderArray,
            'printedAt' => now()->format('F d, Y g:i A'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download("VFRB-Invoice-ORD-{$id}.pdf");
    }

    // ── Shared order-detail builder ────────────────────────────────────────────
    // Used by adminShow() (JSON) and downloadInvoicePdf() (PDF) — one query
    // path, so the two views of the same order can't drift apart.
    private function buildOrderDetail(int $id)
    {
        $order = DB::table('orders')
            ->join('users', 'orders.user_id', '=', 'users.user_id')
            ->where('orders.order_id', $id)
            ->select('orders.*', 'users.name as customer_name',
                'users.organization_name',
                'users.email as customer_email',
                'users.contact_number as customer_contact')
            ->first();

        if (! $order) {
            return null;
        }

        if ($order->studio_config) {
            $order->studio_config = json_decode($order->studio_config, true);
        }

        // FIX (Task B, Aug 31 2026): same resolution as customerShow() —
        // this one feeds BOTH adminShow() and downloadInvoicePdf() (see
        // this method's own header comment), so fixing it here covers the
        // admin order-detail screen and the printed invoice in one place.
        $order->client_design_ref_file = $this->resolveDesignRefUrl($order->client_design_ref_file);
        $order->design_preview_url = $this->resolveDesignPreviewUrl($order);
        $order->design_3d_snapshot_url = $this->resolveDesignRefUrl($order->client_design_3d_snapshot_file ?? null);

        // Nested `user` object — Invoice.jsx / invoice.blade.php read
        // order.user.{name, organization_name, email, contact_number}.
        $order->user = [
            'name' => $order->customer_name,
            'organization_name' => $order->organization_name,
            'email' => $order->customer_email,
            'contact_number' => $order->customer_contact,
        ];

        // BOM — material_recommendations left-joined to materials so the
        // "In Stock" column has real numbers instead of always 0.
        $order->recommendations = DB::table('material_recommendations')
            ->leftJoin('materials', 'material_recommendations.material_id', '=', 'materials.material_id')
            ->where('material_recommendations.order_id', $id)
            ->orderBy('material_recommendations.display_order')
            ->select(
                'material_recommendations.*',
                'materials.material_name as linked_material_name',
                'materials.unit as material_unit',
                'materials.quantity_in_stock as material_quantity_in_stock'
            )
            ->get()
            ->map(function ($rec) {
                $rec->material = [
                    'material_name' => $rec->linked_material_name,
                    'unit' => $rec->material_unit,
                    'quantity_in_stock' => $rec->material_quantity_in_stock,
                ];

                return $rec;
            });

        // Payment history — Invoice.jsx / invoice.blade.php read
        // order.transactions[0] for amount_paid / amount_total / balance_due.
        $order->transactions = DB::table('sales_transactions')
            ->where('order_id', $id)
            ->orderByDesc('date_processed')
            ->get();

        // Customer-submitted size breakdown (measurements.order_id, size_label, qty).
        // Read-only; lets admin review what was actually ordered per size.
        $order->measurements = DB::table('measurements')
            ->where('order_id', $id)
            ->orderBy('measurement_id')
            ->get(['measurement_id', 'type', 'size_label', 'qty', 'neck', 'chest', 'waist', 'hip', 'sleeve_length']);

        return $order;
    }

    private const ADMIN_STATUS_TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['cancelled'],
    ];

    // ── PATCH /api/admin/orders/{id} ─────────────────────────────────────────
    // Admin updates order status (confirm, cancel)
    public function adminUpdate(Request $request, int $id)
    {
        $order = DB::table('orders')->where('order_id', $id)->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        // Every field this endpoint changes is a manager decision (review & confirm, cancel with a reason).
        if ($request->hasAny(['status', 'agreed_total', 'negotiated_delivery_date', 'notes', 'order_type']) && ! $request->user()->isManager()) {
            return response()->json(['message' => 'Only an Administrator can change the order status, total, delivery date or review notes.'], 403);
        }

        $request->validate([
            'status' => 'sometimes|in:pending,confirmed,pattern,segregation,cutting,sewing,qc,pressing,packing,completed,cancelled',
            'negotiated_delivery_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'agreed_total' => 'nullable|numeric|min:0',
            'order_type' => 'sometimes|in:direct,subcontract,bulk',
        ]);

        if (in_array($order->status, ['completed', 'cancelled'], true)) {
            return response()->json(['message' => "Order #{$id} is {$order->status} and can no longer be changed."], 409);
        }

        $target = $request->input('status');
        if ($target !== null && $target !== $order->status
            && ! in_array($target, self::ADMIN_STATUS_TRANSITIONS[$order->status] ?? [], true)) {
            return response()->json(['message' => "A {$order->status} order cannot be set to {$target} here. Use the production steps to advance it."], 422);
        }

        // The customer sees the cancel reason, so one is required.
        if ($target === 'cancelled' && $order->status !== 'cancelled' && ! $request->filled('notes')) {
            return response()->json(['message' => 'Give a reason for cancelling; the customer will see it.', 'errors' => ['notes' => ['A cancel reason is required.']]], 422);
        }
        // The payment rule follows order_type, so it is fixed once the down payment is in.
        if ($request->filled('order_type') && $request->input('order_type') !== $order->order_type && ! empty($order->down_payment_received_at)) {
            return response()->json(['message' => 'The order source cannot change after the down payment is recorded.'], 422);
        }
        if ($target === 'confirmed' && $order->status !== 'confirmed'
            && ($err = Order::promisedDateError($order->promised_date ?? null))) {
            return response()->json(['message' => $err], 422);
        }

        // `notes` is the manager's message to the customer (sent with the status change below); orders.notes keeps the customer's own notes.
        $fields = collect($request->only(['status', 'negotiated_delivery_date', 'order_type']))
            ->filter(fn ($v) => ! is_null($v))
            ->reject(fn ($v, $k) => $k === 'status' && $v === $order->status)
            ->toArray();
        if (isset($fields['order_type'])) {
            $fields['payment_terms'] = self::paymentTermsFor($fields['order_type']);
        }

        // agreed_total is write-once: later changes go through payments.
        if ($request->filled('agreed_total') && $order->agreed_total === null) {
            $fields['agreed_total'] = $request->input('agreed_total');
        }

        $fields['updated_at'] = now();
        DB::table('orders')->where('order_id', $id)->update($fields);

        if (isset($fields['status'])) {
            AuditLog::record('order_status_changed', 'orders', $id);
        }
        if (isset($fields['agreed_total'])) {
            AuditLog::record('order_total_set', 'orders', $id);
        }

        if (isset($fields['status'])) {
            $statusMessage = $fields['status'] === 'cancelled' && $request->filled('notes')
                ? "Your order #{$id} was cancelled. Reason: {$request->input('notes')}"
                : "Your order #{$id} status has been updated to ".OrderStatusLabel::for($fields['status']).'.'
                    .($fields['status'] === 'confirmed' && $request->filled('notes') ? " Note from VFRB: {$request->input('notes')}" : '');
            // Production stages (pattern ... packing) are never sent to the client.
            if (in_array($fields['status'], ['confirmed', 'completed', 'cancelled'], true)) {
                $this->notifyCustomer($order->user_id, $id, $statusMessage);
            }
            if ($fields['status'] === 'cancelled') {
                $this->postOrderMessage($id, $request->user()->user_id, "Order cancelled by VFRB. Reason: {$request->input('notes')}");
            }

            // Real email (Aug 25 2026) — deliberately restricted to only
            // these two statuses, not every value the enum allows. A
            // manager manually setting a production stage through this
            // same endpoint is covered separately by
            // StageAdvancedNotification (ProductionController), so this
            // doesn't send a duplicate email for what's functionally the
            // same underlying event.
            //
            // Wrapped in try/catch deliberately: the order status change
            // above already succeeded in the database by this point. If
            // Mailtrap/mail sending has a hiccup, that should never surface
            // as a failed order-confirm action to the manager — email is
            // best-effort here, not a blocking dependency of the real
            // business action.
            if (in_array($fields['status'], ['confirmed', 'cancelled'], true)) {
                try {
                    $customer = User::find($order->user_id);
                    if ($customer) {
                        $customer->notify(new OrderStatusNotification(
                            $id,
                            $fields['status'],
                            $fields['status'] === 'cancelled' ? $request->input('notes') : null,
                        ));
                    }
                } catch (\Throwable $e) {
                    \Log::warning("OrderStatusNotification failed for order #{$id}: ".$e->getMessage());
                }
            }

            if ($fields['status'] === 'confirmed') {
                StudioSet::confirmPendingSiblings($id);
            }
        }
        (new ProductionStageService)->startProduction($id);

        Cache::forget('dashboard_stats');

        $response = (array) DB::table('orders')->where('order_id', $id)->first();
        if (($fields['status'] ?? null) === 'confirmed') {
            $response['material_warnings'] = app(MaterialShortageService::class)->forOrder($id);
        }

        return response()->json($response);
    }

    // ── Distinct garment types actually in use ──────────────────────────────
    // GET /api/admin/orders/garment-types
    // FIX (Aug 1 2026 audit): garment_type is a free-text varchar, not an
    // enum — old seeded orders use 'polo_shirt' snake_case, current
    // OrderWizard.jsx submits 'Polo Shirt' Title Case. A staff member typing
    // a rate's garment_type by hand could easily set a value that matches
    // neither. This returns the real distinct values currently in the
    // orders table so the rate-management UI can offer a dropdown of values
    // that actually exist, instead of free text.
    public function garmentTypes()
    {
        $types = DB::table('orders')
            ->whereNotNull('garment_type')
            ->distinct()
            ->orderBy('garment_type')
            ->pluck('garment_type');

        return response()->json(['garment_types' => $types]);
    }
}
