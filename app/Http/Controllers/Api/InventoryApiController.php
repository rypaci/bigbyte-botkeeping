<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\AllImages;
use App\Inventory;
use App\Product;
use App\ProductBatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class InventoryApiController extends Controller
{
    /**
     * Return Botkeeping inventory to a signed-in Firebase administrator.
     * Firebase verifies the ID token and the caller's admin profile; this
     * Laravel server remains the only part of the app that queries MySQL.
     */
    public function index(Request $request)
    {
        $auth = $this->firebaseAdmin($request, ['admin', 'customer', 'subscriber']);

        if ($auth['status'] === 401) {
            return $this->json([
                'message' => $auth['message'] ?? 'Sign in again to view inventory.',
            ], 401);
        }
        if ($auth['status'] === 403) {
            return $this->json([
                'message' => $auth['message'] ?? 'Administrator access is required.',
            ], 403);
        }
        if ($auth['status'] !== 200) {
            return $this->json([
                'message' => $auth['message'] ?? 'Could not verify the app account.',
            ], 503);
        }

        $orderDeductionSql = Schema::hasTable('inventory_order_deductions')
            ? '(SELECT COALESCE(SUM(od.quantity), 0) FROM inventory_order_deductions od WHERE od.product_id = prod.id)'
            : '0';

        $products = DB::table('products as prod')
            ->leftJoin('vendors', 'vendors.id', '=', 'prod.vendor_id')
            ->select(
                'prod.id',
                'prod.name',
                'prod.vendor_id',
                'prod.cost_price',
                'prod.price as selling_price',
                'prod.stock_threshold',
                'prod.sr_priority as sku',
                'prod.inventory_status',
                'vendors.first_name',
                'vendors.middle_name',
                'vendors.last_name',
                'vendors.company_name',
                'vendors.individual',
                DB::raw('(SELECT COALESCE(SUM(inv.added_qty), 0) FROM inventories inv WHERE inv.pro_id = prod.id) as total_added_qty'),
                DB::raw('(SELECT COALESCE(SUM(wr.container_qty + wr.others_qty), 0) FROM water_refillings wr WHERE wr.pro_id = prod.id) + (SELECT COALESCE(SUM(ps.qty), 0) FROM p_o_s_soldstocks ps WHERE ps.product_id = prod.id) + ' . $orderDeductionSql . ' as sold_qty')
            )
            ->orderBy('prod.name', 'ASC')
            ->orderBy('prod.sr_priority', 'ASC')
            ->get();

        $productIds = array_map(function ($product) {
            return $product->id;
        }, $products);
        $imageUrls = AllImages::where('keys', 'prod_img')
            ->whereIn('foreign_id', $productIds)
            ->orderBy('id', 'ASC')
            ->get()
            ->groupBy('foreign_id')
            ->map(function ($images) {
                $imageName = $images->first()->image_name;
                return $imageName ? url('public/uploads/images/' . $imageName) : null;
            });

        $data = [];
        $totals = [
            'cost_price' => 0,
            'selling_price' => 0,
            'profit' => 0,
            'total_profit' => 0,
        ];

        foreach ($products as $product) {
            $cost = (float) $product->cost_price;
            $selling = (float) $product->selling_price;
            $unitProfit = $selling - $cost;
            $sold = (int) $product->sold_qty;
            $added = (int) $product->total_added_qty;
            $supplier = $this->vendorName($product);

            $data[] = [
                'id' => (int) $product->id,
                'name' => $product->name,
                'vendor_id' => (int) $product->vendor_id,
                'supplier' => $supplier,
                'cost_price' => $cost,
                'selling_price' => $selling,
                'profit' => $unitProfit,
                'total_profit' => $sold * $unitProfit,
                'stock_remaining' => $added - $sold,
                'stock_threshold' => (int) $product->stock_threshold,
                'sku' => (string) $product->sku,
                'status' => $product->inventory_status,
                'image_url' => $imageUrls->get($product->id),
            ];

            $totals['cost_price'] += $cost;
            $totals['selling_price'] += $selling;
            $totals['profit'] += $unitProfit;
            $totals['total_profit'] += $sold * $unitProfit;
        }

        return $this->json([
            'data' => $data,
            'totals' => $totals,
            'vendors' => $this->vendorOptions(),
        ]);
    }

    public function update(Request $request, $id)
    {
        if ($failure = $this->authorizationFailure($request)) {
            return $failure;
        }

        $product = Product::find($id);
        if (!$product) {
            return $this->json(['message' => 'Product not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|max:255',
            'vendor_id' => 'required|integer|exists:vendors,id',
            'cost_price' => 'required|numeric|min:0|max:99999999.99',
            'selling_price' => 'required|numeric|min:0|max:99999999.99',
            'stock_threshold' => 'required|integer|min:0',
            'sku' => 'max:255',
            'status' => 'required|in:Active,Inactive',
        ]);

        if ($validator->fails()) {
            return $this->json([
                'message' => 'Check the product details and try again.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $product->name = trim($request->input('name'));
        $product->vendor_id = $request->input('vendor_id');
        $product->cost_price = $request->input('cost_price');
        $product->price = $request->input('selling_price');
        $product->stock_threshold = $request->input('stock_threshold');
        $product->sr_priority = $request->input('sku', '');
        $product->inventory_status = $request->input('status');
        $product->save();

        return $this->json(['message' => 'Product updated in Botkeeping.']);
    }

    public function addStock(Request $request, $id)
    {
        if ($failure = $this->authorizationFailure($request)) {
            return $failure;
        }

        if (!Product::find($id)) {
            return $this->json(['message' => 'Product not found.'], 404);
        }
        if (!Schema::hasTable('product_batches')) {
            return $this->json([
                'message' => 'Stock batch tables are missing. Run the Botkeeping database migrations before adding stock.',
            ], 409);
        }

        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:1|max:1000000',
            'batch_code' => 'max:50',
            'expiry_date' => 'date',
            'batch_note' => 'max:255',
        ]);

        if ($validator->fails()) {
            return $this->json([
                'message' => 'Check the stock details and try again.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $quantity = (int) $request->input('quantity');
        $batchCode = trim((string) $request->input('batch_code', ''));
        if ($batchCode !== '' && ProductBatch::where('product_id', $id)->where('batch_code', $batchCode)->exists()) {
            return $this->json(['message' => 'That batch code already exists for this product.'], 422);
        }

        $receivedDate = date('Y-m-d');
        DB::transaction(function () use ($request, $id, $quantity, $batchCode, $receivedDate) {
            $inventory = new Inventory();
            $inventory->pro_id = $id;
            $inventory->added_qty = $quantity;
            $inventory->date = $receivedDate;
            $inventory->save();

            $batch = ProductBatch::create([
                'product_id' => $id,
                'inventory_id' => $inventory->id,
                'batch_code' => $batchCode !== '' ? $batchCode : 'pending',
                'original_qty' => $quantity,
                'expiry_date' => $request->input('expiry_date') ?: null,
                'received_date' => $receivedDate,
                'note' => $request->input('batch_note') ?: null,
            ]);

            if ($batchCode === '') {
                $batch->batch_code = 'B-' . str_pad($batch->id, 3, '0', STR_PAD_LEFT);
                $batch->save();
            }
        });

        return $this->json(['message' => 'Stock quantity added in Botkeeping.']);
    }

    public function deductDeliveredOrder(Request $request, $orderId)
    {
        if (!Schema::hasTable('inventory_order_deductions')) {
            return $this->json([
                'message' => 'The Botkeeping order stock migration has not been applied yet.',
            ], 409);
        }

        $token = preg_match('/^Bearer\s+(.+)$/i', (string) $request->header('Authorization'), $matches)
            ? $matches[1]
            : '';
        $parts = explode('.', $token);
        $payload = isset($parts[1]) ? strtr($parts[1], '-_', '+/') : '';
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $claims = $payload !== '' ? json_decode(base64_decode($payload), true) : null;
        $uid = is_array($claims) ? (isset($claims['user_id']) ? $claims['user_id'] : (isset($claims['sub']) ? $claims['sub'] : '')) : '';
        if ($uid === '' || empty($claims['exp']) || (int) $claims['exp'] <= time()) {
            return $this->json(['message' => 'Sign in again to confirm delivery.'], 401);
        }

        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }

        $projectId = config('services.firebase.project_id');
        $orderResult = $this->firebaseRequest(
            'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) .
                '/databases/(default)/documents/orders/' . rawurlencode($orderId),
            'GET',
            null,
            $token
        );
        if ($orderResult['status'] !== 200) {
            return $this->json(['message' => 'Could not verify the delivered order in Firestore.'], 409);
        }
        $fields = isset($orderResult['data']['fields']) ? $orderResult['data']['fields'] : [];
        $ownerUid = isset($fields['customerUid']['stringValue']) ? $fields['customerUid']['stringValue'] : '';
        $status = isset($fields['status']['stringValue']) ? $fields['status']['stringValue'] : '';
        $lines = isset($fields['items']['arrayValue']['values']) ? $fields['items']['arrayValue']['values'] : [];
        if ($ownerUid !== $uid || $status !== 'delivered') {
            return $this->json(['message' => 'Only the customer can confirm receipt for a delivered order.'], 403);
        }

        $quantities = [];
        foreach ($lines as $line) {
            $value = isset($line['mapValue']['fields']) ? $line['mapValue']['fields'] : [];
            $productId = isset($value['productId']['integerValue']) ? (int) $value['productId']['integerValue'] : 0;
            $quantity = isset($value['quantity']['integerValue']) ? (int) $value['quantity']['integerValue'] : 0;
            if ($productId < 1 || $quantity < 1) {
                return $this->json(['message' => 'The order contains an invalid product quantity.'], 422);
            }
            $quantities[$productId] = isset($quantities[$productId]) ? $quantities[$productId] + $quantity : $quantity;
        }
        if (empty($quantities)) {
            return $this->json(['message' => 'The delivered order has no items.'], 422);
        }

        try {
            DB::transaction(function () use ($orderId, $quantities) {
                if (DB::table('inventory_order_deductions')->where('order_id', $orderId)->exists()) {
                    return;
                }
                foreach ($quantities as $productId => $quantity) {
                    $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
                    if (!$product) {
                        throw new \RuntimeException('An ordered product no longer exists in Botkeeping.');
                    }
                    $added = (int) DB::table('inventories')->where('pro_id', $productId)->sum('added_qty');
                    $refilled = (int) DB::table('water_refillings')->where('pro_id', $productId)->sum(DB::raw('container_qty + others_qty'));
                    $posSold = (int) DB::table('p_o_s_soldstocks')->where('product_id', $productId)->sum('qty');
                    $orderSold = (int) DB::table('inventory_order_deductions')->where('product_id', $productId)->sum('quantity');
                    if ($added - $refilled - $posSold - $orderSold < $quantity) {
                        throw new \RuntimeException('There is not enough stock remaining to confirm this delivery. Contact the farm operator.');
                    }
                }
                foreach ($quantities as $productId => $quantity) {
                    DB::table('inventory_order_deductions')->insert([
                        'order_id' => $orderId,
                        'product_id' => $productId,
                        'quantity' => $quantity,
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }

        return $this->json(['message' => 'Delivered order stock was deducted in Botkeeping.']);
    }

    public function uploadOrderPhoto(Request $request, $orderId)
    {
        $kind = $request->input('kind');
        if (!in_array($kind, ['item', 'payment'], true)) {
            return $this->json(['message' => 'Photo type must be item or payment.'], 422);
        }

        $token = preg_match('/^Bearer\s+(.+)$/i', (string) $request->header('Authorization'), $matches)
            ? $matches[1]
            : '';
        $claims = $this->firebaseTokenClaims($token);
        $uid = isset($claims['uid']) ? $claims['uid'] : '';
        if ($uid === '' || empty($claims['exp']) || (int) $claims['exp'] <= time()) {
            return $this->json(['message' => 'Sign in again before uploading an order photo.'], 401);
        }

        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber', 'farm_operator']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }

        $orderResult = $this->firebaseRequest(
            'https://firestore.googleapis.com/v1/projects/' . rawurlencode(config('services.firebase.project_id')) .
                '/databases/(default)/documents/orders/' . rawurlencode($orderId),
            'GET',
            null,
            $token
        );
        if ($orderResult['status'] !== 200) {
            return $this->json(['message' => 'Your account cannot access this order.'], 403);
        }

        $fields = isset($orderResult['data']['fields']) ? $orderResult['data']['fields'] : [];
        $ownerUid = isset($fields['customerUid']['stringValue']) ? $fields['customerUid']['stringValue'] : '';
        $status = isset($fields['status']['stringValue']) ? $fields['status']['stringValue'] : '';
        $canUpload = $kind === 'item'
            ? ($uid !== $ownerUid && $status === 'approved')
            : ($uid === $ownerUid && $status === 'item_photo_sent');
        if (!$canUpload) {
            return $this->json(['message' => 'This order is not accepting that photo from your account yet.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'photo' => 'required|image|mimes:jpeg,jpg,png,webp|max:8192',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'Choose a JPEG, PNG, or WebP image under 8 MB.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $photo = $request->file('photo');
        $extension = strtolower($photo->getClientOriginalExtension());
        if (!in_array($extension, ['jpeg', 'jpg', 'png', 'webp'], true)) {
            $extension = 'jpg';
        }
        $directory = storage_path('app/order-media/' . $orderId);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return $this->json(['message' => 'The Botkeeping server could not prepare private photo storage.'], 500);
        }

        try {
            $randomBytes = openssl_random_pseudo_bytes(12);
        } catch (\Exception $error) {
            $randomBytes = false;
        }
        $suffix = $randomBytes === false
            ? substr(sha1(uniqid(mt_rand(), true)), 0, 24)
            : bin2hex($randomBytes);
        $fileName = $kind . '_' . $suffix . '.' . $extension;
        $photo->move($directory, $fileName);

        return $this->json([
            'photo_url' => url('api/v1/orders/' . rawurlencode($orderId) . '/photo/' . rawurlencode($fileName)),
            'message' => 'Order photo uploaded securely to Botkeeping.',
        ], 201);
    }

    public function showOrderPhoto(Request $request, $orderId, $fileName)
    {
        if (!preg_match('/^(item|payment)_[a-f0-9]{24}\.(jpeg|jpg|png|webp)$/', $fileName)) {
            return $this->json(['message' => 'Order photo not found.'], 404);
        }

        $token = preg_match('/^Bearer\s+(.+)$/i', (string) $request->header('Authorization'), $matches)
            ? $matches[1]
            : '';
        $claims = $this->firebaseTokenClaims($token);
        $uid = isset($claims['uid']) ? $claims['uid'] : '';
        if ($uid === '' || empty($claims['exp']) || (int) $claims['exp'] <= time()) {
            return $this->json(['message' => 'Sign in again to view this order photo.'], 401);
        }

        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber', 'farm_operator']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }

        $orderResult = $this->firebaseRequest(
            'https://firestore.googleapis.com/v1/projects/' . rawurlencode(config('services.firebase.project_id')) .
                '/databases/(default)/documents/orders/' . rawurlencode($orderId),
            'GET',
            null,
            $token
        );
        if ($orderResult['status'] !== 200) {
            return $this->json(['message' => 'Your account cannot access this order photo.'], 403);
        }

        $fields = isset($orderResult['data']['fields']) ? $orderResult['data']['fields'] : [];
        $ownerUid = isset($fields['customerUid']['stringValue']) ? $fields['customerUid']['stringValue'] : '';
        $isOwner = $uid === $ownerUid;
        $isOrderOperator = !$isOwner &&
            (isset($fields['status']['stringValue']) || isset($fields['items']['arrayValue']));
        $allowed = $isOwner || $isOrderOperator;
        $photoFields = $fileName !== '' && strpos($fileName, 'item_') === 0
            ? ['itemPhotoUrl']
            : ['paymentProofUrl'];
        $referenced = false;
        foreach ($photoFields as $field) {
            if (isset($fields[$field]['stringValue'])) {
                $path = parse_url($fields[$field]['stringValue'], PHP_URL_PATH);
                if (basename((string) $path) === $fileName) $referenced = true;
            }
        }
        if (!$allowed || !$referenced) {
            return $this->json(['message' => 'Your account cannot access this order photo.'], 403);
        }

        $path = storage_path('app/order-media/' . $orderId . '/' . $fileName);
        if (!is_file($path)) {
            return $this->json(['message' => 'Order photo not found on the Botkeeping server.'], 404);
        }

        $response = response()->file($path, [
            'Cache-Control' => 'private, no-store',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Headers' => 'Accept, Authorization, Content-Type',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
        ]);
        return $response;
    }

    private function authorizationFailure(Request $request)
    {
        $auth = $this->firebaseAdmin($request);
        if ($auth['status'] === 200) {
            return null;
        }

        $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
        $fallback = $status === 401
            ? 'Sign in again to update inventory.'
            : ($status === 403 ? 'Administrator access is required.' : 'Could not verify the app account.');

        return $this->json([
            'message' => isset($auth['message']) ? $auth['message'] : $fallback,
        ], $status);
    }

    private function vendorOptions()
    {
        $vendors = DB::table('vendors')
            ->select('id', 'first_name', 'middle_name', 'last_name', 'company_name', 'individual', 'vendors_status')
            ->orderBy('company_name', 'ASC')
            ->orderBy('last_name', 'ASC')
            ->get();

        $options = [];
        foreach ($vendors as $vendor) {
            $name = $this->vendorName($vendor);
            if ($name === '') {
                continue;
            }
            if (!in_array(trim((string) $vendor->vendors_status), ['', 'Active'], true)) {
                $name .= ' (Inactive)';
            }
            $options[] = ['id' => (int) $vendor->id, 'name' => $name];
        }
        return $options;
    }

    private function vendorName($vendor)
    {
        return (int) $vendor->individual === 1
            ? trim(implode(' ', array_filter([
                $vendor->first_name,
                $vendor->middle_name,
                $vendor->last_name,
            ])))
            : trim((string) $vendor->company_name);
    }

    /**
     * Read the caller's role using their Firebase ID token. Firestore validates
     * the token and applies its security rules. The decoded UID is used only to
     * build the document path; it is never trusted as proof of identity.
     */
    private function firebaseAdmin(Request $request, array $allowedRoles = ['admin'])
    {
        $localAddresses = ['127.0.0.1', '::1'];
        if (config('services.inventory_api.allow_local_dev') &&
            in_array($request->ip(), $localAddresses, true)) {
            return ['status' => 200];
        }

        $projectId = config('services.firebase.project_id');

        if (empty($projectId)) {
            return [
                'status' => 503,
                'message' => 'Set FIREBASE_PROJECT_ID in Botkeeping .env.',
            ];
        }
        if (!preg_match('/^Bearer\s+(.+)$/i', (string) $request->header('Authorization'), $matches)) {
            return ['status' => 401, 'message' => 'Sign in to the Smart Water app first.'];
        }

        $token = $matches[1];
        $claims = $this->firebaseTokenClaims($token);
        if (empty($claims['uid']) || empty($claims['aud']) ||
            $claims['aud'] !== $projectId || empty($claims['iss']) ||
            $claims['iss'] !== 'https://securetoken.google.com/' . $projectId ||
            empty($claims['exp']) || (int) $claims['exp'] <= time()) {
            return ['status' => 401, 'message' => 'Your Firebase sign-in token is invalid or expired.'];
        }

        $profile = $this->firebaseRequest(
            'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) .
                '/databases/(default)/documents/users/' . rawurlencode($claims['uid']),
            'GET',
            null,
            $token
        );

        if ($profile['status'] === 401) {
            return ['status' => 401, 'message' => 'Firebase rejected the sign-in token. Sign in again.'];
        }
        if ($profile['status'] === 403) {
            return [
                'status' => 503,
                'message' => 'Firestore blocked the profile check. Confirm the deployed rules allow a user to read their own users/{uid} profile.',
            ];
        }
        if ($profile['status'] === 404) {
            return ['status' => 403, 'message' => 'No Firebase profile was found for this account.'];
        }
        if ($profile['status'] !== 200) {
            $detail = isset($profile['data']['error']['message'])
                ? $profile['data']['error']['message']
                : (isset($profile['transport_error']) ? $profile['transport_error'] : 'No HTTP response received.');

            return [
                'status' => 503,
                'message' => 'Firestore profile request failed (HTTP ' . $profile['status'] . '): ' . $detail,
            ];
        }

        $role = isset($profile['data']['fields']['role']['stringValue'])
            ? $profile['data']['fields']['role']['stringValue']
            : '';

        return in_array($role, $allowedRoles, true)
            ? ['status' => 200]
            : ['status' => 403, 'message' => 'This Firebase account cannot access inventory.'];
    }

    /** Decode untrusted claims; Firestore validates the token before returning the profile. */
    private function firebaseTokenClaims($token)
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return [];
        }

        $payload = strtr($parts[1], '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $decoded = base64_decode($payload, true);
        $claims = $decoded === false ? null : json_decode($decoded, true);

        if (!is_array($claims)) {
            return [];
        }

        $claims['uid'] = isset($claims['user_id']) ? $claims['user_id'] :
            (isset($claims['sub']) ? $claims['sub'] : null);
        return $claims;
    }

    /** Make a small HTTPS JSON request without adding a database credential to the app. */
    private function firebaseRequest($url, $method, $body = null, $bearerToken = null)
    {
        $headers = ['Accept: application/json'];
        $options = [
            'method' => $method,
            'header' => '',
            'ignore_errors' => true,
            'timeout' => 8,
        ];

        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options['content'] = json_encode($body);
        }
        if ($bearerToken !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearerToken;
        }
        $options['header'] = implode("\r\n", $headers);

        $context = stream_context_create(['http' => $options]);
        $transportError = null;
        set_error_handler(function ($severity, $message) use (&$transportError) {
            $transportError = $message;
            return true;
        });
        try {
            $response = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }
        if ($response === false) {
            $detail = $transportError ? $transportError : 'HTTPS request failed.';
            $detail = str_replace($url, 'Firestore endpoint', $detail);
            return [
                'status' => 0,
                'data' => null,
                'transport_error' => $detail,
            ];
        }

        $status = 0;
        if (isset($http_response_header[0]) &&
            preg_match('/\s([0-9]{3})\s/', $http_response_header[0], $matches)) {
            $status = (int) $matches[1];
        }

        return [
            'status' => $status,
            'data' => json_decode($response, true),
        ];
    }

    private function json($data, $status = 200)
    {
        return response()->json($data, $status)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Headers', 'Accept, Authorization, Content-Type')
            ->header('Access-Control-Allow-Methods', 'GET, PUT, POST, OPTIONS');
    }
}
