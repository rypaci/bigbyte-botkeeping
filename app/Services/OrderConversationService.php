<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderConversationService
{
    private $statusMessages = [
        'submitted' => 'Order submitted and waiting for farm operator approval.',
        'approved' => 'Order approved.',
        'rejected' => 'Order declined.',
        'item_photo_sent' => 'The farm sent the item photo.',
        'payment_submitted' => 'Payment proof submitted.',
        'payment_received' => 'Payment confirmed.',
        'delivery_fee_requested' => 'Delivery fee requested.',
        'delivery_payment_submitted' => 'Delivery fee payment proof submitted.',
        'delivery_payment_received' => 'Delivery fee payment confirmed.',
        'out_for_delivery' => 'Order is out for delivery.',
        'delivered' => 'Order marked as delivered.',
        'cancelled' => 'Order cancelled.',
    ];

    public function recordStatusTransition(
        $orderId,
        $orderSource,
        $previousStatus,
        $nextStatus,
        $customerUid,
        $approverUid,
        $actorUid
    ) {
        if ($orderSource === 'walk_in' ||
            (string) $previousStatus === (string) $nextStatus ||
            !Schema::hasTable('botkeeping_order_messages') ||
            empty($customerUid) || empty($actorUid)) {
            return;
        }

        $recipientUid = (string) $actorUid === (string) $customerUid
            ? $approverUid
            : $customerUid;
        if ((string) $recipientUid === (string) $actorUid) {
            $recipientUid = null;
        }
        $body = isset($this->statusMessages[$nextStatus])
            ? $this->statusMessages[$nextStatus]
            : 'Order status changed to ' . ucwords(str_replace('_', ' ', (string) $nextStatus)) . '.';
        $now = date('Y-m-d H:i:s');

        DB::table('botkeeping_order_messages')->insert([
            'order_id' => $orderId,
            'sender_uid' => '__order_status__',
            'recipient_uid' => $recipientUid ?: null,
            'sender_name' => 'Order update',
            'body' => $body,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
