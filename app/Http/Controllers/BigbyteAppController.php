<?php

namespace App\Http\Controllers;

use DB;
use Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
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
    private $completedStatuses = ['delivered', 'rejected', 'cancelled', 'pickedup'];

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function orderHistory()
    {
        $user = Auth::user();
        $canDeleteCompletedOrders = $user && isset($user->role) && $user->role === 'admin';
        $canOverrideOrderPrices = $user && isset($user->role) && in_array($user->role, ['admin', 'branch_manager'], true);
        try {
            $tablesReady = $this->orderHistorySchemaReady();
        } catch (\Exception $error) {
            return $this->orderPageFailure('order-history schema check', $error);
        }
        $canOverrideOrderPrices = $canOverrideOrderPrices && $tablesReady &&
            Schema::hasColumn('botkeeping_orders', 'price_override');
        $pendingOrders = null;
        $ongoingOrders = null;
        $completedOrders = null;
        $itemsByOrder = array();
        $ordersLoadError = false;

        if ($tablesReady) {
            try {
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
                        $this->normalizeOrderHistoryRecord($order);
                        $orderIds[] = $order->firestore_order_id;
                    }
                }

                if (!empty($orderIds)) {
                    $itemsQuery = DB::table('botkeeping_order_items')
                        ->whereIn('firestore_order_id', $orderIds);
                    if (Schema::hasColumn('botkeeping_order_items', 'id')) {
                        $itemsQuery->orderBy('id', 'asc');
                    }
                    $items = $itemsQuery->get();

                    foreach ($items as $item) {
                        $this->normalizeOrderHistoryItem($item);
                        if (!isset($itemsByOrder[$item->firestore_order_id])) {
                            $itemsByOrder[$item->firestore_order_id] = array();
                        }
                        $itemsByOrder[$item->firestore_order_id][] = $item;
                    }
                }
            } catch (\Exception $error) {
                Log::error(
                    'Bigbyte app order history could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString()
                );
                $tablesReady = false;
                $ordersLoadError = true;
            }
        }

        return $this->renderOrderPage('bigbyte-app.order-history', compact(
            'tablesReady',
            'pendingOrders',
            'ongoingOrders',
            'completedOrders',
            'itemsByOrder',
            'canDeleteCompletedOrders',
            'canOverrideOrderPrices',
            'ordersLoadError'
        ));
    }

    public function appOrders()
    {
        try {
            $tablesReady = $this->orderHistorySchemaReady();
        } catch (\Exception $error) {
            return $this->orderPageFailure('app-orders schema check', $error);
        }
        $pendingOrders = null;
        $itemsByOrder = array();
        $ordersLoadError = false;

        if ($tablesReady) {
            try {
                $pendingOrders = DB::table('botkeeping_orders')
                    ->whereIn('status', $this->pendingStatuses)
                    ->orderBy('ordered_at', 'desc')
                    ->orderBy('order_number', 'desc')
                    ->paginate(25, ['*'], 'appOrdersPage');

                $orderIds = array();
                foreach ($pendingOrders as $order) {
                    $this->normalizeOrderHistoryRecord($order);
                    $orderIds[] = $order->firestore_order_id;
                }

                if (!empty($orderIds)) {
                    $itemsQuery = DB::table('botkeeping_order_items')
                        ->whereIn('firestore_order_id', $orderIds);
                    if (Schema::hasColumn('botkeeping_order_items', 'id')) {
                        $itemsQuery->orderBy('id', 'asc');
                    }
                    foreach ($itemsQuery->get() as $item) {
                        $this->normalizeOrderHistoryItem($item);
                        if (!isset($itemsByOrder[$item->firestore_order_id])) {
                            $itemsByOrder[$item->firestore_order_id] = array();
                        }
                        $itemsByOrder[$item->firestore_order_id][] = $item;
                    }
                }
            } catch (\Exception $error) {
                Log::error(
                    'Bigbyte app pending orders could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString()
                );
                $tablesReady = false;
                $ordersLoadError = true;
            }
        }

        return $this->renderOrderPage('bigbyte-app.app-orders', compact(
            'tablesReady',
            'pendingOrders',
            'itemsByOrder',
            'ordersLoadError'
        ));
    }

    public function showOrder($orderId)
    {
        try {
            $tablesReady = $this->orderHistorySchemaReady();
        } catch (\Exception $error) {
            return $this->orderPageFailure('order-detail schema check', $error);
        }
        if (!$tablesReady) {
            abort(503, 'The Botkeeping order tables are incomplete. Apply the order migrations and retry.');
        }

        try {
            $order = DB::table('botkeeping_orders')
                ->where('firestore_order_id', $orderId)
                ->first();
        } catch (\Exception $error) {
            return $this->orderPageFailure('order-detail query', $error);
        }
        if (!$order) {
            abort(404);
        }
        $this->normalizeOrderHistoryRecord($order);

        try {
            $itemsQuery = DB::table('botkeeping_order_items')
                ->where('firestore_order_id', $orderId);
            if (Schema::hasColumn('botkeeping_order_items', 'id')) {
                $itemsQuery->orderBy('id', 'asc');
            }
            $items = $itemsQuery->get();
        } catch (\Exception $error) {
            return $this->orderPageFailure('order-detail items query', $error);
        }
        foreach ($items as $item) {
            $this->normalizeOrderHistoryItem($item);
        }

        return $this->renderOrderPage('bigbyte-app.order-show', compact('order', 'items'), 'order detail rendering');
    }

    private function renderOrderPage($view, array $data, $context = 'order page rendering')
    {
        try {
            return response(view($view, $data)->render());
        } catch (\Exception $error) {
            return $this->orderPageFailure($context, $error);
        }
    }

    private function orderPageFailure($context, \Exception $error)
    {
        $reference = 'order-page-' . date('Ymd-His') . '-' . substr(sha1(uniqid(mt_rand(), true)), 0, 8);
        Log::error(
            'Bigbyte app ' . $context . ' failed [' . $reference . ']: ' .
            $error->getMessage() . "\n" . $error->getTraceAsString()
        );
        $errorDetail = '<p><strong>Error:</strong> ' . htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><small>' . htmlspecialchars($error->getFile() . ':' . $error->getLine(), ENT_QUOTES, 'UTF-8') . '</small></p>';

        $content = '<!doctype html><html><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width, initial-scale=1">' .
            '<title>Orders unavailable</title></head>' .
            '<body style="margin:0;background:#ecf0f5;font:14px Arial,sans-serif;color:#333">' .
            '<main style="max-width:760px;margin:40px auto;padding:24px;background:#fff;border-top:3px solid #3c8dbc">' .
            '<h2 style="margin-top:0">Orders could not be displayed</h2>' .
            '<p>The order page failed while loading. The error was recorded in the Laravel log.</p>' .
            $errorDetail .
            '<p>Reference: <strong>' . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '</strong></p>' .
            '<p><a href="' . htmlspecialchars(url('bigbyte-app/app-orders'), ENT_QUOTES, 'UTF-8') . '">Return to App Orders</a></p>' .
            '</main></body></html>';

        return response($content, 500, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function orderHistorySchemaReady()
    {
        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items')) {
            return false;
        }

        $requiredColumns = [
            'botkeeping_orders' => [
                'firestore_order_id',
                'status',
                'ordered_at',
                'order_number',
            ],
            'botkeeping_order_items' => ['firestore_order_id'],
        ];
        foreach ($requiredColumns as $table => $columns) {
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function normalizeOrderHistoryRecord($order)
    {
        $defaults = [
            'firestore_order_id' => '',
            'order_number' => 0,
            'customer_name' => 'Customer',
            'customer_email' => '',
            'customer_phone' => '',
            'fulfillment' => '',
            'payment_method' => '',
            'delivery_address' => '',
            'customer_note' => '',
            'total' => 0,
            'status' => 'unknown',
            'ordered_at' => null,
            'order_source' => 'online',
            'delivery_fee_amount' => null,
            'delivery_quote_url' => '',
            'delivery_payment_proof_url' => '',
            'payment_proof_url' => '',
            'cancellation_note' => '',
        ];
        foreach ($defaults as $field => $default) {
            if (!isset($order->{$field})) {
                $order->{$field} = $default;
            }
        }

        return $order;
    }

    private function normalizeOrderHistoryItem($item)
    {
        $defaults = [
            'firestore_order_id' => '',
            'product_name' => 'Item details unavailable',
            'quantity' => 0,
            'unit_price' => 0,
            'line_total' => 0,
        ];
        foreach ($defaults as $field => $default) {
            if (!isset($item->{$field})) {
                $item->{$field} = $default;
            }
        }

        return $item;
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

    public function stockRequests()
    {
        try {
            $tablesReady = Schema::hasTable('botkeeping_stock_requests') && Schema::hasTable('products');
        } catch (\Exception $error) {
            return $this->orderPageFailure('stock-requests schema check', $error);
        }

        $pendingRequests = null;
        $approvedRequests = null;
        $rejectedRequests = null;
        $requestsLoadError = false;
        $pendingCount = 0;
        $approvedCount = 0;
        $rejectedCount = 0;
        $adminStockHistoryReady = false;
        $adminStockAdditions = null;
        if ($tablesReady) {
            try {
                $pendingRequests = DB::table('botkeeping_stock_requests as sr')
                    ->leftJoin('products as p', 'p.id', '=', 'sr.product_id')
                    ->select('sr.*', 'p.inventory_status')
                    ->where('sr.status', 'pending')
                    ->orderBy('sr.created_at', 'desc')
                    ->paginate(25, ['*'], 'pendingReqPage');

                $approvedRequests = DB::table('botkeeping_stock_requests as sr')
                    ->leftJoin('products as p', 'p.id', '=', 'sr.product_id')
                    ->select('sr.*', 'p.inventory_status')
                    ->where('sr.status', 'approved')
                    ->orderBy('sr.created_at', 'desc')
                    ->paginate(25, ['*'], 'approvedReqPage');

                $rejectedRequests = DB::table('botkeeping_stock_requests as sr')
                    ->leftJoin('products as p', 'p.id', '=', 'sr.product_id')
                    ->select('sr.*', 'p.inventory_status')
                    ->where('sr.status', 'rejected')
                    ->orderBy('sr.created_at', 'desc')
                    ->paginate(25, ['*'], 'rejectedReqPage');

                $pendingCount = $pendingRequests->total();
                $approvedCount = $approvedRequests->total();
                $rejectedCount = $rejectedRequests->total();
            } catch (\Exception $error) {
                Log::error('Bigbyte app stock requests could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString());
                $tablesReady = false;
                $requestsLoadError = true;
            }
        }

        if ($tablesReady) {
            try {
                $adminStockHistoryReady = Schema::hasTable('product_batches') &&
                    Schema::hasColumn('product_batches', 'added_by_role');
                if ($adminStockHistoryReady) {
                    $adminStockQuery = DB::table('product_batches as pb')
                        ->join('products as p', 'p.id', '=', 'pb.product_id')
                        ->select(
                            'pb.id', 'pb.original_qty', 'pb.batch_code', 'pb.expiry_date',
                            'pb.note', 'pb.received_date', 'pb.created_at', 'pb.added_by_name',
                            'pb.added_by_role', 'p.name as product_name'
                        )
                        ->whereIn('pb.added_by_role', ['admin', 'branch_manager']);
                    if (Schema::hasTable('product_variants') &&
                        Schema::hasColumn('product_batches', 'variant_id')) {
                        $adminStockQuery->leftJoin('product_variants as pv', 'pv.id', '=', 'pb.variant_id')
                            ->addSelect('pv.variant_name');
                    } else {
                        $adminStockQuery->addSelect(DB::raw('NULL as variant_name'));
                    }
                    $adminStockAdditions = $adminStockQuery
                        ->orderBy('pb.created_at', 'desc')
                        ->paginate(25, ['*'], 'adminStockPage');
                }
            } catch (\Exception $error) {
                Log::error('Bigbyte app admin stock history could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString());
                $adminStockHistoryReady = false;
                $adminStockAdditions = null;
            }
        }

        return $this->renderOrderPage('bigbyte-app.stock-requests', compact('tablesReady', 'pendingRequests', 'approvedRequests', 'rejectedRequests', 'requestsLoadError', 'pendingCount', 'approvedCount', 'rejectedCount', 'adminStockHistoryReady', 'adminStockAdditions'), 'stock requests rendering');
    }

    public function approveStockRequest($id)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'admin') {
            abort(403);
        }
        if (!Schema::hasTable('botkeeping_stock_requests') || !Schema::hasTable('products') || !Schema::hasTable('inventories') || !Schema::hasTable('product_batches')) {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Stock request tables are missing. Run migrations first.');
        }

        try {
            DB::transaction(function () use ($id) {
                $row = DB::table('botkeeping_stock_requests')->where('id', $id)->lockForUpdate()->first();
                if (!$row) {
                    throw new \RuntimeException('Stock request not found.');
                }
                if ((string) $row->status !== 'pending') {
                    throw new \RuntimeException('Only pending stock requests can be approved.');
                }

                $product = \App\Product::find((int) $row->product_id);
                if (!$product) {
                    throw new \RuntimeException('Requested product no longer exists.');
                }
                if ((string) $product->inventory_status !== 'Active') {
                    throw new \RuntimeException('Only active products can receive stock.');
                }

                $batchCode = trim((string) $row->batch_code);
                if ($batchCode !== '' && \App\ProductBatch::where('product_id', $row->product_id)->where('batch_code', $batchCode)->exists()) {
                    throw new \RuntimeException('That batch code already exists for this product.');
                }

                $receivedDate = date('Y-m-d');
                $inventory = new \App\Inventory();
                $inventory->pro_id = (int) $row->product_id;
                $inventory->added_qty = (int) $row->quantity;
                $inventory->date = $receivedDate;
                $inventory->save();

                $batch = \App\ProductBatch::create([
                    'product_id' => (int) $row->product_id,
                    'inventory_id' => $inventory->id,
                    'batch_code' => $batchCode !== '' ? $batchCode : 'pending',
                    'original_qty' => (int) $row->quantity,
                    'expiry_date' => $row->expiry_date ?: null,
                    'received_date' => $receivedDate,
                    'note' => $row->batch_note ?: null,
                ]);
                if ($batchCode === '') {
                    $batch->batch_code = 'B-' . str_pad($batch->id, 3, '0', STR_PAD_LEFT);
                    $batch->save();
                }

                $user = Auth::user();
                DB::table('botkeeping_stock_requests')->where('id', $id)->update([
                    'status' => 'approved',
                    'reviewed_by' => $user ? $user->id : null,
                    'reviewed_by_name' => $user ? $user->name : null,
                    'reviewed_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        } catch (\RuntimeException $error) {
            return redirect('bigbyte-app/stock-requests')->with('error', $error->getMessage());
        } catch (\Exception $error) {
            Log::error('Stock request approve failed: ' . $error->getMessage());
            return redirect('bigbyte-app/stock-requests')->with('error', 'Could not approve the stock request.');
        }

        return redirect('bigbyte-app/stock-requests')->with('success', 'Stock request approved and inventory updated.');
    }

    public function overrideStockRequest($id)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'admin') {
            abort(403);
        }
        if (!Schema::hasTable('botkeeping_stock_requests') ||
            !Schema::hasColumn('botkeeping_stock_requests', 'override_changes')) {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Run the latest migrations before overriding stock requests.');
        }

        $validator = \Illuminate\Support\Facades\Validator::make(request()->all(), [
            'quantity' => 'required|integer|min:1|max:1000000',
            // Laravel 5.2 does not implement the later `nullable` rule; these
            // non-implicit rules already skip empty optional values.
            'batch_code' => 'max:50',
            'expiry_date' => 'date',
            'batch_note' => 'max:255',
        ]);
        if ($validator->fails()) {
            return redirect('bigbyte-app/stock-requests')->withErrors($validator)->withInput();
        }

        $row = DB::table('botkeeping_stock_requests')->where('id', (int) $id)->first();
        if (!$row) {
            abort(404);
        }
        if ((string) $row->status !== 'pending') {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Only pending stock requests can be overridden.');
        }

        $input = request()->all();
        $before = [
            'quantity' => (int) $row->quantity,
            'batch_code' => trim((string) $row->batch_code) ?: null,
            'expiry_date' => $row->expiry_date,
            'batch_note' => trim((string) $row->batch_note) ?: null,
        ];
        $after = [
            'quantity' => (int) $input['quantity'],
            'batch_code' => trim((string) request()->input('batch_code', '')) ?: null,
            'expiry_date' => request()->input('expiry_date') ?: null,
            'batch_note' => trim((string) request()->input('batch_note', '')) ?: null,
        ];
        if ($before == $after) {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Change at least one request detail to save an override.');
        }

        $overriddenAt = date('Y-m-d H:i:s');
        $audit = !empty($row->override_changes) ? json_decode($row->override_changes, true) : [];
        if (!is_array($audit)) {
            $audit = [];
        }
        $history = isset($audit['history']) && is_array($audit['history']) ? $audit['history'] : [];
        $history[] = ['by' => $user->name, 'at' => $overriddenAt, 'before' => $before, 'after' => $after];
        DB::table('botkeeping_stock_requests')->where('id', (int) $id)->where('status', 'pending')->update(array_merge($after, [
            'overridden_by_name' => $user->name,
            'overridden_at' => $overriddenAt,
            'override_changes' => json_encode(['before' => $before, 'after' => $after, 'history' => $history]),
            'updated_at' => $overriddenAt,
        ]));

        return redirect('bigbyte-app/stock-requests')->with('success', 'Stock request updated. The override was saved with your name and timestamp.');
    }

    public function rejectStockRequest($id)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'admin') {
            abort(403);
        }
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Stock request table is missing.');
        }
        $row = DB::table('botkeeping_stock_requests')->where('id', $id)->first();
        if (!$row) {
            abort(404);
        }
        if ((string) $row->status !== 'pending') {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Only pending stock requests can be rejected.');
        }
        $user = Auth::user();
        DB::table('botkeeping_stock_requests')->where('id', $id)->update([
            'status' => 'rejected',
            'reviewed_by' => $user ? $user->id : null,
            'reviewed_by_name' => $user ? $user->name : null,
            'reviewed_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return redirect('bigbyte-app/stock-requests')->with('success', 'Stock request rejected.');
    }

    public function sales()
    {
        try {
            $tablesReady = Schema::hasTable('botkeeping_orders') && Schema::hasTable('botkeeping_order_items');
            $posTablesReady = Schema::hasTable('p_o_s_sales');
        } catch (\Exception $error) {
            return $this->orderPageFailure('sales schema check', $error);
        }

        $orders = null;
        $posSales = null;
        $ordersItems = array();
        $ordersLoadError = false;
        $posLoadError = false;
        $currentYear = (int) date('Y');
        $appMonthlyRevenue = array_fill(0, 12, 0.0);
        $posMonthlyRevenue = array_fill(0, 12, 0.0);
        $salesMetrics = [
            'total_revenue' => 0.0,
            'total_orders' => 0,
            'delivered' => ['count' => 0, 'revenue' => 0.0],
            'pickedup' => ['count' => 0, 'revenue' => 0.0],
        ];
        $nonSalesMetrics = [
            'cancelled' => ['count' => 0, 'revenue' => 0.0],
            'rejected' => ['count' => 0, 'revenue' => 0.0],
        ];
        $posMetrics = [
            'total_revenue' => 0.0,
            'total_orders' => 0,
            'outstanding' => 0.0,
            'statuses' => [
                'Paid' => ['count' => 0, 'revenue' => 0.0],
                'Unpaid' => ['count' => 0, 'revenue' => 0.0],
                'Balanced' => ['count' => 0, 'revenue' => 0.0],
                'Other' => ['count' => 0, 'revenue' => 0.0],
            ],
        ];

        if ($tablesReady) {
            try {
                $orders = DB::table('botkeeping_orders')
                    ->whereIn('status', ['delivered', 'rejected', 'cancelled', 'pickedup'])
                    ->orderBy('ordered_at', 'desc')
                    ->paginate(25, ['*'], 'salesPage');

                $metrics = DB::table('botkeeping_orders')
                    ->whereIn('status', ['delivered', 'rejected', 'cancelled', 'pickedup'])
                    ->get(['status', 'total', 'fulfillment']);

                foreach ($metrics as $m) {
                    $total = (float) ($m->total ?: 0);
                    $status = strtolower((string) ($m->status ?: 'unknown'));
                    $fulfillment = strtolower((string) ($m->fulfillment ?: ''));
                    $isPickup = $fulfillment === 'pickup';

                    if ($status === 'delivered' && $isPickup) {
                        $bucket = 'pickedup';
                    } else {
                        $bucket = $status;
                    }

                    if (isset($salesMetrics[$bucket])) {
                        $salesMetrics['total_revenue'] += $total;
                        $salesMetrics['total_orders']++;
                        $salesMetrics[$bucket]['count']++;
                        $salesMetrics[$bucket]['revenue'] += $total;
                    } elseif (isset($nonSalesMetrics[$bucket])) {
                        $nonSalesMetrics[$bucket]['count']++;
                        $nonSalesMetrics[$bucket]['revenue'] += $total;
                    }
                }

                $orderIds = array();
                foreach ($orders as $order) {
                    $orderIds[] = $order->firestore_order_id;
                }

                if (!empty($orderIds)) {
                    $itemsQuery = DB::table('botkeeping_order_items')
                        ->whereIn('firestore_order_id', $orderIds);
                    if (Schema::hasColumn('botkeeping_order_items', 'id')) {
                        $itemsQuery->orderBy('id', 'asc');
                    }
                    $items = $itemsQuery->get();

                    foreach ($items as $item) {
                        if (!isset($ordersItems[$item->firestore_order_id])) {
                            $ordersItems[$item->firestore_order_id] = array();
                        }
                        $ordersItems[$item->firestore_order_id][] = $item;
                    }
                }

                $monthlyRows = DB::table('botkeeping_orders')
                    ->select(DB::raw('MONTH(ordered_at) as sale_month'), DB::raw('SUM(total) as revenue'))
                    ->whereRaw('YEAR(ordered_at) = ?', [$currentYear])
                    ->whereIn('status', ['delivered', 'pickedup'])
                    ->groupBy(DB::raw('MONTH(ordered_at)'))
                    ->get();
                foreach ($monthlyRows as $monthlyRow) {
                    $monthIndex = (int) $monthlyRow->sale_month - 1;
                    if ($monthIndex >= 0 && $monthIndex < 12) {
                        $appMonthlyRevenue[$monthIndex] = (float) $monthlyRow->revenue;
                    }
                }
            } catch (\Exception $error) {
                Log::error('Bigbyte app sales could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString());
                $tablesReady = false;
                $ordersLoadError = true;
                $salesMetrics = [
                    'total_revenue' => 0.0,
                    'total_orders' => 0,
                    'delivered' => ['count' => 0, 'revenue' => 0.0],
                    'pickedup' => ['count' => 0, 'revenue' => 0.0],
                ];
                $nonSalesMetrics = [
                    'cancelled' => ['count' => 0, 'revenue' => 0.0],
                    'rejected' => ['count' => 0, 'revenue' => 0.0],
                ];
                $appMonthlyRevenue = array_fill(0, 12, 0.0);
            }
        }

        if ($posTablesReady) {
            try {
                $posQuery = DB::table('p_o_s_sales as pos');
                if (Schema::hasTable('customers')) {
                    $posQuery->leftJoin('customers as customer', 'customer.id', '=', 'pos.customer_id')
                        ->select(
                            'pos.*',
                            'customer.first_name as customer_first_name',
                            'customer.last_name as customer_last_name',
                            'customer.business_name as customer_business_name'
                        );
                } else {
                    $posQuery->select('pos.*');
                }
                $posSales = $posQuery->orderBy('pos.sales_date', 'desc')
                    ->orderBy('pos.id', 'desc')
                    ->paginate(25, ['*'], 'posSalesPage');

                $posRows = DB::table('p_o_s_sales')->get(['status', 'amount_due', 'amt_balance']);
                foreach ($posRows as $posRow) {
                    $amount = (float) ($posRow->amount_due ?: 0);
                    $balance = (float) ($posRow->amt_balance ?: 0);
                    $status = isset($posRow->status) ? ucfirst(strtolower(trim((string) $posRow->status))) : 'Other';
                    if (!isset($posMetrics['statuses'][$status])) {
                        $status = 'Other';
                    }
                    $posMetrics['total_orders']++;
                    $posMetrics['total_revenue'] += $amount;
                    $posMetrics['statuses'][$status]['count']++;
                    $posMetrics['statuses'][$status]['revenue'] += $amount;
                    if ($status !== 'Paid') {
                        $posMetrics['outstanding'] += max(0, $balance);
                    }
                }

                $monthlyRows = DB::table('p_o_s_sales')
                    ->select(DB::raw('MONTH(sales_date) as sale_month'), DB::raw('SUM(amount_due) as revenue'))
                    ->whereRaw('YEAR(sales_date) = ?', [$currentYear])
                    ->groupBy(DB::raw('MONTH(sales_date)'))
                    ->get();
                foreach ($monthlyRows as $monthlyRow) {
                    $monthIndex = (int) $monthlyRow->sale_month - 1;
                    if ($monthIndex >= 0 && $monthIndex < 12) {
                        $posMonthlyRevenue[$monthIndex] = (float) $monthlyRow->revenue;
                    }
                }
            } catch (\Exception $error) {
                Log::error('Bigbyte POS sales could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString());
                $posTablesReady = false;
                $posLoadError = true;
                $posSales = null;
                $posMetrics = [
                    'total_revenue' => 0.0,
                    'total_orders' => 0,
                    'outstanding' => 0.0,
                    'statuses' => [
                        'Paid' => ['count' => 0, 'revenue' => 0.0],
                        'Unpaid' => ['count' => 0, 'revenue' => 0.0],
                        'Balanced' => ['count' => 0, 'revenue' => 0.0],
                        'Other' => ['count' => 0, 'revenue' => 0.0],
                    ],
                ];
                $posMonthlyRevenue = array_fill(0, 12, 0.0);
            }
        }

        $combinedMetrics = [
            'total_revenue' => $salesMetrics['total_revenue'] + $posMetrics['total_revenue'],
            'total_orders' => $salesMetrics['total_orders'] + $posMetrics['total_orders'],
            'app_revenue' => $salesMetrics['total_revenue'],
            'app_orders' => $salesMetrics['total_orders'],
            'pos_revenue' => $posMetrics['total_revenue'],
            'pos_orders' => $posMetrics['total_orders'],
        ];
        $monthLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        return $this->renderOrderPage('bigbyte-app.sales', compact(
            'tablesReady', 'posTablesReady', 'orders', 'posSales', 'ordersItems',
            'ordersLoadError', 'posLoadError', 'salesMetrics', 'nonSalesMetrics',
            'posMetrics', 'combinedMetrics', 'appMonthlyRevenue', 'posMonthlyRevenue',
            'monthLabels', 'currentYear'
        ), 'sales rendering');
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

    public function overrideOrderPrice(\Illuminate\Http\Request $request, $orderId)
    {
        $user = Auth::user();
        if (!$user || !isset($user->role) || !in_array($user->role, ['admin', 'branch_manager'], true)) {
            abort(403);
        }

        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderId) ||
            !Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items') ||
            !Schema::hasColumn('botkeeping_orders', 'price_override')) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Price override is not available. Confirm the order migrations are applied.');
        }

        $value = trim((string) $request->input('override_total', ''));
        if ($value !== '' && (!is_numeric($value) || (float) $value < 0 || (float) $value > 9999999999.99)) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Enter a valid non-negative price, or leave it blank to use the item total.');
        }

        try {
            $result = DB::transaction(function () use ($orderId, $value) {
                $order = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                if (!in_array($order->status, ['approved', 'item_photo_sent'], true)) {
                    throw new \RuntimeException('The order total can only be changed before payment begins.');
                }

                $baseTotal = round((float) DB::table('botkeeping_order_items')
                    ->where('firestore_order_id', $orderId)
                    ->sum('line_total'), 2);
                $override = $value === '' ? null : round((float) $value, 2);
                $total = $override === null ? $baseTotal : $override;

                DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->update([
                        'total' => $total,
                        'price_override' => $override,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);

                return ['total' => $total, 'overridden' => $override !== null];
            });
        } catch (\RuntimeException $error) {
            return redirect('bigbyte-app/order-history')->with('error', $error->getMessage());
        } catch (\Exception $error) {
            Log::error('Bigbyte app order price override failed: ' . $error->getMessage());
            return redirect('bigbyte-app/order-history')
                ->with('error', 'The order total could not be updated. Refresh and try again.');
        }

        return redirect('bigbyte-app/order-history')->with(
            'success',
            $result['overridden'] ? 'Order total updated.' : 'Price override cleared; the item total is restored.'
        );
    }

    public function deleteCompletedOrder($orderId)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderId) ||
            !Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items')) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'The completed order could not be found.');
        }

        $order = DB::table('botkeeping_orders')
            ->where('firestore_order_id', $orderId)
            ->first();
        if (!$order) {
            abort(404);
        }
        if (!in_array($order->status, $this->completedStatuses, true)) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Only completed, rejected, or cancelled orders can be deleted.');
        }

        $orderNumber = $order->order_number;
        try {
            DB::transaction(function () use ($orderId) {
                $lockedOrder = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->lockForUpdate()
                    ->first();

                if (!$lockedOrder || !in_array($lockedOrder->status, $this->completedStatuses, true)) {
                    throw new \RuntimeException('The order is no longer completed. Refresh the order list and try again.');
                }

                DB::table('botkeeping_order_items')
                    ->where('firestore_order_id', $orderId)
                    ->delete();

                DB::table('botkeeping_orders')
                    ->where('id', $lockedOrder->id)
                    ->delete();
            });
        } catch (\RuntimeException $error) {
            return redirect('bigbyte-app/order-history')
                ->with('error', $error->getMessage());
        }

        File::deleteDirectory(storage_path('app/order-media/' . $orderId));

        return redirect('bigbyte-app/order-history')
            ->with('success', 'Completed order #' . $orderNumber . ' was deleted. Its stock ledger entries were kept.');
    }
}
