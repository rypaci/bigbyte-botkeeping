<?php

namespace App\Http\Controllers;

use DB;
use Illuminate\Support\Facades\Schema;

class BigbyteAppController extends Controller
{
    private $outgoingStatuses = [
        'submitted',
        'approved',
        'item_photo_sent',
        'payment_submitted',
        'payment_received',
        'out_for_delivery',
    ];

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function orderHistory()
    {
        $tablesReady = Schema::hasTable('botkeeping_orders') &&
            Schema::hasTable('botkeeping_order_items');
        $outgoingOrders = null;
        $completedOrders = null;
        $itemsByOrder = array();

        if ($tablesReady) {
            $outgoingOrders = DB::table('botkeeping_orders')
                ->whereIn('status', $this->outgoingStatuses)
                ->orderBy('ordered_at', 'desc')
                ->orderBy('order_number', 'desc')
                ->paginate(25, ['*'], 'outgoingPage');

            $completedOrders = DB::table('botkeeping_orders')
                ->where('status', 'delivered')
                ->orderBy('ordered_at', 'desc')
                ->orderBy('order_number', 'desc')
                ->paginate(25, ['*'], 'completedPage');

            $orderIds = array();
            foreach ([$outgoingOrders, $completedOrders] as $orders) {
                foreach ($orders as $order) {
                    $orderIds[] = $order->firestore_order_id;
                }
            }

            if (!empty($orderIds)) {
                $items = DB::table('botkeeping_order_items')
                    ->whereIn('firestore_order_id', $orderIds)
                    ->orderBy('id', 'asc')
                    ->get();

                foreach ($items as $item) {
                    if (!isset($itemsByOrder[$item->firestore_order_id])) {
                        $itemsByOrder[$item->firestore_order_id] = array();
                    }
                    $itemsByOrder[$item->firestore_order_id][] = $item;
                }
            }
        }

        return view('bigbyte-app.order-history', compact(
            'tablesReady',
            'outgoingOrders',
            'completedOrders',
            'itemsByOrder'
        ));
    }
}
