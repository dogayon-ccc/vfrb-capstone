<?php

return [
    // Working days of lead time per 100 pieces, used for the suggested promised date.
    // PLACEHOLDER: VFRB must confirm this number. Admin can override it per order (lead_days).
    'lead_days_per_100' => (int) env('VFRB_LEAD_DAYS_PER_100', 14),

    // Every order: the promised date must be at least this many days after confirmation (no rush orders).
    'min_promised_days' => 7,

    // full_on_delivery: no down payment, one full payment once the order is packed (VFRB, Dec 2026).
    // legacy_down_payment: the old 80% down rule for direct orders. Switch only by setting VFRB_PAYMENT_POLICY.
    'payment_policy' => env('VFRB_PAYMENT_POLICY', 'full_on_delivery'),
];
