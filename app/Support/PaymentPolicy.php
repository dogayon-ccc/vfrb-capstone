<?php

namespace App\Support;

// One place that says how VFRB is paid, so every gate asks the same question.
final class PaymentPolicy
{
    public static function fullOnDelivery(): bool
    {
        return config('vfrb.payment_policy', 'full_on_delivery') !== 'legacy_down_payment';
    }

    // Production waits for a down payment only under the legacy rule, and never for subcontract orders.
    public static function downPaymentRequired(object $order): bool
    {
        return ! self::fullOnDelivery() && ($order->order_type ?? null) !== 'subcontract';
    }
}
