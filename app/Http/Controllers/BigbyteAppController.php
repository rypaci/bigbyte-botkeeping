<?php

namespace App\Http\Controllers;

use DB;
use Auth;
use Illuminate\Support\Facades\Schema;

class BigbyteAppController extends Controller
{
    private $ongoingStatuses = [
        'approved',
        'item_photo_sent',
        'payment_submitted',
        'payment_received',
        'delivery_fee_requested',
        'delivery_payment_submitted',
        'delivery_payment_received',
        'out_for_delivery',
    ];
    private $pendingStatuses = ['submitted'];
    private $completedStatuses = ['delivered', 'rejected', 'cancelled'];

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function orderHistory()
    {
        $tablesReady = Schema::hasTable('botkeeping_orders') &&
            Schema::hasTable('botkeeping_order_items') &&
            Schema::hasColumn('botkeeping_orders', 'order_source');
        $pendingOrders = null;
        $ongoingOrders = null;
        $completedOrders = null;
        $itemsByOrder = array();

        if ($tablesReady) {
            $pendingOrders = DB::table('botkeeping_orders')
                ->where('status', 'submitted')
                ->orderBy('ordered_at', 'desc')
                ->orderBy('order_number', 'desc')
                ->paginate(25, ['*'], 'pendingPage');

            $ongoingOrders = DB::table('botkeeping_orders')
                ->whereIn('status', $this->ongoingStatuses)
                ->orderBy('ordered_at', 'desc')
                ->orderBy('order_number', 'desc')
                ->paginate(25, ['*'], 'ongoingPage');

            $completedOrders = DB::table('botkeeping_orders')
                ->whereIn('status', $this->completedStatuses)
                ->orderBy('ordered_at', 'desc')
                ->orderBy('order_number', 'desc')
                ->paginate(25, ['*'], 'completedPage');

            $orderIds = array();
            foreach ([$pendingOrders, $ongoingOrders, $completedOrders] as $orders) {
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
            'pendingOrders',
            'ongoingOrders',
            'completedOrders',
            'itemsByOrder'
        ));
    }

    public function showOrder($orderId)
    {
        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items')) {
            abort(404);
        }

        $order = DB::table('botkeeping_orders')
            ->where('firestore_order_id', $orderId)
            ->first();
        if (!$order) {
            abort(404);
        }

        $items = DB::table('botkeeping_order_items')
            ->where('firestore_order_id', $orderId)
            ->orderBy('id', 'asc')
            ->get();

        return view('bigbyte-app.order-show', compact('order', 'items'));
    }

    public function orderPhoto($orderId, $kind)
    {
        $photoColumns = [
            'payment' => 'payment_proof_url',
            'delivery_quote' => 'delivery_quote_url',
            'delivery_payment' => 'delivery_payment_proof_url',
        ];
        if (!isset($photoColumns[$kind]) ||
            !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderId) ||
            !Schema::hasTable('botkeeping_orders')) {
            abort(404);
        }

        $order = DB::table('botkeeping_orders')
            ->where('firestore_order_id', $orderId)
            ->first();
        if (!$order) {
            abort(404);
        }

        $photoUrl = $order->{$photoColumns[$kind]};
        $fileName = basename((string) parse_url((string) $photoUrl, PHP_URL_PATH));
        if (!preg_match('/^' . $kind . '_[a-f0-9]{24}\.[a-z0-9]{1,10}$/', $fileName)) {
            abort(404);
        }

        $path = storage_path('app/order-media/' . $orderId . '/' . $fileName);
        if (!is_file($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function cancelOrder($orderId)
    {
        if (!Schema::hasTable('botkeeping_orders')) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'The Bigbyte app order table is not available.');
        }

        $order = DB::table('botkeeping_orders')
            ->where('firestore_order_id', $orderId)
            ->first();
        if (!$order) {
            abort(404);
        }

        $cancelableStatuses = array_merge($this->pendingStatuses, $this->ongoingStatuses);
        if (!in_array($order->status, $cancelableStatuses, true)) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Only pending or ongoing orders can be cancelled.');
        }

        $cancelledAt = date('Y-m-d H:i:s');
        $updated = DB::table('botkeeping_orders')
            ->where('firestore_order_id', $orderId)
            ->whereIn('status', $cancelableStatuses)
            ->update([
                'status' => 'cancelled',
                'cancelled_at' => $cancelledAt,
                'cancelled_by' => (string) Auth::id(),
                'cancellation_note' => 'Cancelled from Botkeeping.',
                'updated_at' => $cancelledAt,
            ]);
        if ($updated !== 1) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'This order changed before it could be cancelled. Refresh the order list and try again.');
        }

        return redirect('bigbyte-app/order-history')
            ->with('success', 'Order #' . $order->order_number . ' was cancelled.');
    }
}
