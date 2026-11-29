<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\DB;

// Messages and notifications an order's controllers send to the customer and to managers.
trait NotifiesOrderParties
{
    private function postOrderMessage(int $orderId, int $senderId, string $body): void
    {
        DB::table('order_messages')->insert([
            'order_id' => $orderId,
            'sender_id' => $senderId,
            'body' => $body,
            'is_read' => 0,
            'sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────
    private function notifyManagers(int $orderId, string $message): array
    {
        $now = now();
        $managers = DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('roles.name', 'manager')
            ->pluck('model_has_roles.model_id');

        foreach ($managers as $uid) {
            DB::table('notifications')->insert([
                'user_id' => $uid,
                'order_id' => $orderId,
                'message' => $message,
                'type' => 'order',
                'is_read' => 0,
                'date_sent' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $managers->all();
    }

    private function notifyCustomer(int $userId, int $orderId, string $message): void
    {
        $now = now();
        DB::table('notifications')->insert([
            'user_id' => $userId,
            'order_id' => $orderId,
            'message' => $message,
            'type' => 'order',
            'is_read' => 0,
            'date_sent' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
