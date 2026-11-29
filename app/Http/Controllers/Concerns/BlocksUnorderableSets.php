<?php

namespace App\Http\Controllers\Concerns;

use App\Support\SetOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

trait BlocksUnorderableSets
{
    // Quote and payment steps stop if the stored reference verdict is no longer orderable.
    private function setBlock(object $order): ?JsonResponse
    {
        $val = empty($order->reference_validation_id) ? null : DB::table('reference_validations')->where('id', $order->reference_validation_id)->first();
        $msg = SetOrder::blockedMessage($order, $val);

        return $msg ? response()->json(['message' => $msg], 422) : null;
    }
}
