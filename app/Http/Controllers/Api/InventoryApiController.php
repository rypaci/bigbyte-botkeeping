<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\AllImages;
use App\Inventory;
use App\Product;
use App\ProductBatch;
use App\ProductVariant;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class InventoryApiController extends Controller
{
    /** Issue a short-lived, opaque course sign-in ticket to a verified customer or subscriber. */
    public function createCourseSsoTicket(Request $request)
    {
        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber']);
        if ($auth['status'] !== 200) {
            return response()->json(['message' => $auth['message']], $auth['status']);
        }

        $email = isset($auth['email']) ? trim((string) $auth['email']) : '';
        if (empty($auth['email_verified']) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'message' => 'Verify your email in the app account before opening Courses.',
            ], 403);
        }

        $googleIdToken = trim((string) $request->input('google_id_token'));
        if ($googleIdToken === '' || strlen($googleIdToken) > 8192) {
            return response()->json([
                'message' => 'Reconfirm the Google account linked to your app account, then retry Courses.',
            ], 422);
        }

        $secret = (string) config('services.courses_sso.secret');
        $courseUrl = rtrim((string) config('services.courses_sso.base_url'), '/');
        if (strlen($secret) < 32 || $courseUrl === '') {
            return response()->json([
                'message' => 'Course sign-in is not configured on the server.',
            ], 503);
        }

        try {
            $ticket = bin2hex(random_bytes(32));
        } catch (\Exception $exception) {
            return response()->json(['message' => 'Could not start course sign-in.'], 503);
        }

        $expiresAt = date('Y-m-d H:i:s', time() + 90);
        DB::table('courses_sso_tickets')->where('expires_at', '<=', date('Y-m-d H:i:s'))->delete();
        DB::table('courses_sso_tickets')->insert([
            'token_hash' => hash('sha256', $ticket),
            'firebase_uid' => $auth['uid'],
            'email' => $email,
            'name' => trim((string) ($auth['name'] ?? '')),
            'google_id_token' => \Illuminate\Support\Facades\Crypt::encrypt($googleIdToken),
            'email_verified' => 1,
            'expires_at' => $expiresAt,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $ticketUrl = $courseUrl . '/app-login?ticket=' . rawurlencode($ticket);
        return response()->json(['ticket_url' => $ticketUrl], 200)
            ->header('Cache-Control', 'no-store, private');
    }

    /** Redeem a course ticket once, for the trusted course server only. */
    public function redeemCourseSsoTicket(Request $request)
    {
        $secret = (string) config('services.courses_sso.secret');
        $authorization = (string) $request->header('Authorization');
        if (strlen($secret) < 32 ||
            !preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) ||
            !hash_equals($secret, $matches[1])) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $ticket = trim((string) $request->input('ticket'));
        if (!preg_match('/^[a-f0-9]{64}$/', $ticket)) {
            return response()->json(['message' => 'This course sign-in link is invalid or expired.'], 401);
        }

        $identity = DB::transaction(function () use ($ticket) {
            $row = DB::table('courses_sso_tickets')
                ->where('token_hash', hash('sha256', $ticket))
                ->where('expires_at', '>', date('Y-m-d H:i:s'))
                ->lockForUpdate()
                ->first();
            if (!$row) {
                return null;
            }
            DB::table('courses_sso_tickets')->where('token_hash', $row->token_hash)->delete();
            return [
                'firebase_uid' => $row->firebase_uid,
                'email' => $row->email,
                'name' => $row->name,
                'email_verified' => (bool) $row->email_verified,
                'google_id_token' => \Illuminate\Support\Facades\Crypt::decrypt($row->google_id_token),
                'app_role' => 'customer',
            ];
        });

        if (!$identity) {
            return response()->json(['message' => 'This course sign-in link is invalid or expired.'], 401);
        }
        return response()->json(['identity' => $identity], 200)
            ->header('Cache-Control', 'no-store, private');
    }

    private function navigationCatalogs()
    {
        return [
            'admin' => ['admin.overview', 'admin.users', 'admin.modules', 'admin.roles', 'admin.inventory', 'admin.shop', 'admin.orders', 'admin.botkeeping_accounts', 'admin.messages', 'admin.profile_settings'],
            'farm_operator' => ['farm.orders', 'farm.shop', 'farm.inventory', 'farm.modules', 'farm.messages', 'farm.profile_settings'],
            'branch_manager' => ['branch.home', 'branch.inventory', 'branch.orders', 'branch.messages', 'branch.profile_settings'],
            'customer' => ['customer.home', 'customer.shop', 'customer.orders', 'customer.courses', 'customer.messages', 'customer.profile_settings'],
            'subscriber' => ['subscriber.dashboard', 'subscriber.modules', 'subscriber.monitoring', 'subscriber.shop', 'subscriber.orders', 'subscriber.farm_orders', 'subscriber.farm_shop', 'subscriber.inventory', 'subscriber.courses', 'subscriber.messages', 'subscriber.profile_settings'],
        ];
    }

    public function getNavigationPreferences(Request $request)
    {
        $auth = $this->firebaseAdmin($request, array_keys($this->navigationCatalogs()));
        if ($auth['status'] !== 200) {
            return $this->navigationAuthError($auth);
        }
        $role = $this->navigationRequestRole($request, $auth, $request->query('role'));
        if (!$role) return $this->json(['message' => 'The requested navigation role is invalid.'], 403);

        $record = null;
        DB::transaction(function () use ($auth, $role, &$record) {
            $state = DB::table('botkeeping_navigation_role_states')->where('user_uid', $auth['uid'])->first();
            if (!$state) {
                DB::table('botkeeping_navigation_role_states')->insert([
                    'user_uid' => $auth['uid'], 'current_role' => $role,
                    'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
                ]);
                return;
            }
            if ($state->current_role !== $role) {
                DB::table('botkeeping_navigation_preferences')->where('user_uid', $auth['uid'])->delete();
                DB::table('botkeeping_navigation_role_states')->where('user_uid', $auth['uid'])->update([
                    'current_role' => $role, 'updated_at' => date('Y-m-d H:i:s'),
                ]);
                return;
            }
            $record = DB::table('botkeeping_navigation_preferences')
                ->where('user_uid', $auth['uid'])->where('role', $role)->first();
        });

        return $this->json(['data' => $record ? [
            'pinned_items' => json_decode($record->pinned_items, true) ?: [],
            'landing_page' => $record->landing_page,
            'updated_at' => $record->updated_at,
        ] : null]);
    }

    public function saveNavigationPreferences(Request $request)
    {
        $auth = $this->firebaseAdmin($request, array_keys($this->navigationCatalogs()));
        if ($auth['status'] !== 200) {
            return $this->navigationAuthError($auth);
        }
        $role = $this->navigationRequestRole($request, $auth, $request->input('role'));
        if (!$role) return $this->json(['message' => 'The requested navigation role is invalid.'], 403);

        $pins = $request->input('pinned_items');
        $landing = $request->input('landing_page');
        $catalog = $this->navigationCatalogs()[$role];
        // Normalize IDs retained by older app builds before role validation.
        // Keep these aliases in sync with NavigationPreferencesService.
        $legacyIds = [
            'admin' => ['admin.dashboard' => 'admin.overview'],
            'subscriber' => ['subscriber.orders' => 'subscriber.farm_orders'],
        ];
        $aliases = isset($legacyIds[$role]) ? $legacyIds[$role] : [];
        if (is_array($pins)) {
            $pins = array_map(function ($id) use ($aliases) {
                return is_string($id) && isset($aliases[$id]) ? $aliases[$id] : $id;
            }, $pins);
        }
        if (is_string($landing) && isset($aliases[$landing])) {
            $landing = $aliases[$landing];
        }
        $pinsAreStrings = is_array($pins) && count(array_filter($pins, 'is_string')) === count($pins);
        if (!$pinsAreStrings || count($pins) < 1 || count($pins) > 5 ||
            count($pins) !== count(array_unique($pins)) ||
            count(array_filter($pins, function ($id) use ($catalog) { return !in_array($id, $catalog, true); })) > 0 ||
            !is_string($landing) || !in_array($landing, $catalog, true)) {
            return $this->json(['message' => 'Choose 1 to 5 unique navigation items and a valid landing page for this role.'], 422);
        }

        $now = date('Y-m-d H:i:s');
        DB::transaction(function () use ($auth, $role, $pins, $landing, $now) {
            $state = DB::table('botkeeping_navigation_role_states')->where('user_uid', $auth['uid'])->first();
            if (!$state) {
                DB::table('botkeeping_navigation_role_states')->insert([
                    'user_uid' => $auth['uid'], 'current_role' => $role,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } elseif ($state->current_role !== $role) {
                DB::table('botkeeping_navigation_preferences')->where('user_uid', $auth['uid'])->delete();
                DB::table('botkeeping_navigation_role_states')->where('user_uid', $auth['uid'])->update([
                    'current_role' => $role, 'updated_at' => $now,
                ]);
            }
            $existing = DB::table('botkeeping_navigation_preferences')
                ->where('user_uid', $auth['uid'])->where('role', $role)->first();
            $values = ['pinned_items' => json_encode(array_values($pins)), 'landing_page' => $landing, 'updated_at' => $now];
            if ($existing) {
                DB::table('botkeeping_navigation_preferences')->where('id', $existing->id)->update($values);
            } else {
                $values['user_uid'] = $auth['uid'];
                $values['role'] = $role;
                $values['created_at'] = $now;
                DB::table('botkeeping_navigation_preferences')->insert($values);
            }
        });

        return $this->json(['message' => 'Navigation preferences saved.', 'data' => [
            'pinned_items' => array_values($pins), 'landing_page' => $landing, 'updated_at' => $now,
        ]]);
    }

    private function navigationAuthError(array $auth)
    {
        $status = $auth['status'] === 401 ? 401 : ($auth['status'] === 403 ? 403 : 503);
        return $this->json(['message' => $auth['message'] ?? 'Could not verify the app account.'], $status);
    }

    private function navigationRequestRole(Request $request, array $auth, $requestedRole)
    {
        $roles = array_keys($this->navigationCatalogs());
        if (!empty($auth['local_dev'])) {
            return in_array($requestedRole, $roles, true) ? $requestedRole : null;
        }
        if ($requestedRole !== null && $requestedRole !== '' && $requestedRole !== $auth['role']) return null;
        return in_array($auth['role'], $roles, true) ? $auth['role'] : null;
    }

    /** List Botkeeping web accounts for a signed-in Smart Water administrator. */
    public function listBotkeepingAccounts(Request $request)
    {
        $auth = $this->firebaseAdmin($request);
        if ($auth['status'] !== 200) {
            return $this->accountAuthError($auth);
        }

        $accounts = User::orderBy('name', 'asc')->orderBy('email', 'asc')
            ->get(['id', 'name', 'email', 'role', 'created_at', 'updated_at']);

        return $this->json(['data' => $accounts]);
    }

    /** Create a Botkeeping web account from the signed-in admin app. */
    public function createBotkeepingAccount(Request $request)
    {
        $auth = $this->firebaseAdmin($request);
        if ($auth['status'] !== 200) {
            return $this->accountAuthError($auth);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|max:255',
            'role' => 'required|in:user,admin,branch_manager,farm_operator',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = [
            'name' => trim($request->input('name')),
            'email' => trim($request->input('email')),
            'password' => bcrypt($request->input('password')),
            'role' => strtolower(trim($request->input('role'))),
        ];
        if (Schema::hasColumn('users', 'access_token')) {
            $data['access_token'] = str_random(40);
        }

        $account = User::create($data);

        return $this->json([
            'message' => 'Botkeeping account created.',
            'data' => array_intersect_key($account->toArray(), array_flip([
                'id', 'name', 'email', 'role', 'created_at', 'updated_at',
            ])),
        ], 201);
    }

    /** Update the name, email, and role of a Botkeeping web account. */
    public function updateBotkeepingAccount(Request $request, $id)
    {
        $auth = $this->firebaseAdmin($request);
        if ($auth['status'] !== 200) {
            return $this->accountAuthError($auth);
        }

        $account = User::find($id);
        if (!$account) {
            return $this->json(['message' => 'Botkeeping account not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $account->id,
            'role' => 'required|in:user,admin,branch_manager,farm_operator',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $newRole = strtolower(trim($request->input('role')));
        if ($account->hasRole('admin') && $newRole !== 'admin' &&
            User::whereRaw('LOWER(TRIM(role)) = ?', ['admin'])->count() <= 1) {
            return $this->json([
                'message' => 'At least one administrator must remain in Botkeeping.',
            ], 409);
        }

        $account->name = trim($request->input('name'));
        $account->email = trim($request->input('email'));
        $account->role = $newRole;
        $account->save();

        return $this->json([
            'message' => 'Botkeeping account updated.',
            'data' => array_intersect_key($account->toArray(), array_flip([
                'id', 'name', 'email', 'role', 'created_at', 'updated_at',
            ])),
        ]);
    }

    private function accountAuthError(array $auth)
    {
        $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
        return $this->json([
            'message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.',
        ], $status);
    }

    /**
     * Return Botkeeping inventory to a signed-in Firebase administrator.
     * Firebase verifies the ID token and the caller's admin profile; this
     * Laravel server remains the only part of the app that queries MySQL.
     */
    public function index(Request $request)
    {
        $auth = $this->firebaseAdmin($request, [
            'admin',
            'customer',
            'subscriber',
            'farm_operator',
            'branch_manager',
        ]);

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

        $productQuery = DB::table('products as prod')
            ->leftJoin('vendors', 'vendors.id', '=', 'prod.vendor_id')
            ->select(
                'prod.id',
                'prod.name',
                'prod.description',
                'prod.vendor_id',
                'prod.cost_price',
                'prod.price as selling_price',
                'prod.stock_threshold',
                'prod.sr_priority as sku',
                'prod.inventory_status',
                'prod.signature_product',
                'prod.barcode',
                Schema::hasColumn('products', 'has_variants') ? 'prod.has_variants' : DB::raw('0 as has_variants'),
                'vendors.first_name',
                'vendors.middle_name',
                'vendors.last_name',
                'vendors.company_name',
                'vendors.individual'
            )
            ->orderBy('prod.name', 'ASC')
            ->orderBy('prod.sr_priority', 'ASC');
        if ($request->query('active_only') === '1') {
            $productQuery->where('prod.inventory_status', 'Active');
        }
        $products = $productQuery->get();

        $productIds = array_map(function ($product) {
            return $product->id;
        }, $products);
        $shopGroupsByProduct = [];
        if (Schema::hasTable('shop_product_display_groups') &&
            Schema::hasTable('shop_product_display_group_items') && !empty($productIds)) {
            $groupItems = DB::table('shop_product_display_group_items as gi')
                ->join('shop_product_display_groups as g', 'g.id', '=', 'gi.group_id')
                ->whereIn('gi.product_id', $productIds)
                ->orderBy('gi.sort_order')->orderBy('gi.product_id')
                ->get([
                    'gi.group_id', 'gi.product_id', 'g.display_title',
                    'g.display_description', 'g.display_price',
                    Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id')
                        ? 'g.display_photo_product_id'
                        : DB::raw('NULL as display_photo_product_id'),
                ]);
            $membersByGroup = [];
            foreach ($groupItems as $groupItem) {
                $membersByGroup[(int) $groupItem->group_id][] = (int) $groupItem->product_id;
            }
            $displayPhotoProductIds = [];
            foreach ($groupItems as $groupItem) {
                if (!empty($groupItem->display_photo_product_id)) {
                    $displayPhotoProductIds[] = (int) $groupItem->display_photo_product_id;
                }
            }
            $displayPhotoUrls = [];
            if (!empty($displayPhotoProductIds)) {
                $displayPhotos = AllImages::where('keys', 'prod_img')
                    ->whereIn('foreign_id', array_unique($displayPhotoProductIds))
                    ->orderBy('id', 'DESC')->get();
                foreach ($displayPhotos as $displayPhoto) {
                    if (isset($displayPhotoUrls[(int) $displayPhoto->foreign_id]) ||
                        !$displayPhoto->image_name) continue;
                    $imagePath = public_path('uploads/images/' . $displayPhoto->image_name);
                    if (!\Illuminate\Support\Facades\File::exists($imagePath)) continue;
                    $displayPhotoUrls[(int) $displayPhoto->foreign_id] =
                        url('api/v1/product-images/' . $displayPhoto->id) .
                        '?v=' . filemtime($imagePath) . '-' . filesize($imagePath);
                }
            }
            foreach ($groupItems as $groupItem) {
                $shopGroupsByProduct[(int) $groupItem->product_id] = [
                    'id' => (int) $groupItem->group_id,
                    'member_ids' => isset($membersByGroup[(int) $groupItem->group_id])
                        ? $membersByGroup[(int) $groupItem->group_id] : [],
                    'display_title' => $groupItem->display_title,
                    'display_description' => $groupItem->display_description,
                    'display_price' => $groupItem->display_price !== null
                        ? (float) $groupItem->display_price : null,
                    'display_photo_product_id' => !empty($groupItem->display_photo_product_id)
                        ? (int) $groupItem->display_photo_product_id : null,
                    'display_photo_url' => !empty($groupItem->display_photo_product_id) &&
                        isset($displayPhotoUrls[(int) $groupItem->display_photo_product_id])
                        ? $displayPhotoUrls[(int) $groupItem->display_photo_product_id] : null,
                ];
            }
        }
        $addedByProduct = [];
        $reservedByProduct = [];
        $posSoldByProduct = [];
        $orderSoldByProduct = [];
        if (!empty($productIds)) {
            foreach (DB::table('inventories')->whereIn('pro_id', $productIds)
                ->select('pro_id', DB::raw('SUM(added_qty) as quantity'))
                ->groupBy('pro_id')->get() as $row) {
                $addedByProduct[(int) $row->pro_id] = (int) $row->quantity;
            }
            if (Schema::hasTable('inventory_order_reservations')) {
                foreach (DB::table('inventory_order_reservations')->whereIn('product_id', $productIds)
                    ->select('product_id', DB::raw('SUM(quantity) as quantity'))
                    ->groupBy('product_id')->get() as $row) {
                    $reservedByProduct[(int) $row->product_id] = (int) $row->quantity;
                }
            }
            foreach (DB::table('p_o_s_soldstocks')->whereIn('product_id', $productIds)
                ->select('product_id', DB::raw('SUM(qty) as quantity'))
                ->groupBy('product_id')->get() as $row) {
                $posSoldByProduct[(int) $row->product_id] = (int) $row->quantity;
            }
            if (Schema::hasTable('inventory_order_deductions')) {
                foreach (DB::table('inventory_order_deductions')->whereIn('product_id', $productIds)
                    ->select('product_id', DB::raw('SUM(quantity) as quantity'))
                    ->groupBy('product_id')->get() as $row) {
                    $orderSoldByProduct[(int) $row->product_id] = (int) $row->quantity;
                }
            }
        }
        $recommendationsByProduct = [];
        if (Schema::hasTable('product_recommendations') && !empty($productIds)) {
            $recommendationRows = DB::table('product_recommendations')
                ->whereIn('product_id', $productIds)
                ->get(['product_id', 'recommended_product_id']);
            foreach ($recommendationRows as $recommendation) {
                $recommendationsByProduct[$recommendation->product_id][] =
                    (int) $recommendation->recommended_product_id;
            }
        }
        $imagesByProduct = AllImages::where('keys', 'prod_img')
            ->whereIn('foreign_id', $productIds)
            ->orderBy('id', 'DESC')
            ->get()
            ->groupBy('foreign_id');
        $variantsByProduct = [];
        if (Schema::hasTable('product_variants') && !empty($productIds)) {
            $variantRows = DB::table('product_variants')
                ->whereIn('product_id', $productIds)
                ->orderBy('variant_name', 'ASC')
                ->get(['id', 'product_id', 'variant_name', 'price_override', 'stock_qty']);
            $variantIds = [];
            foreach ($variantRows as $variant) {
                $variantIds[] = (int) $variant->id;
            }
            $reservedByVariant = [];
            if (Schema::hasTable('inventory_order_reservations') && !empty($variantIds)) {
                foreach (DB::table('inventory_order_reservations')
                    ->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(quantity) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $reservedByVariant[(int) $row->variant_id] = (int) $row->quantity;
                }
            }
            $soldByVariant = [];
            if (Schema::hasColumn('p_o_s_soldstocks', 'variant_id') && !empty($variantIds)) {
                foreach (DB::table('p_o_s_soldstocks')
                    ->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(qty) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $soldByVariant[(int) $row->variant_id] = (int) $row->quantity;
                }
            }
            foreach ($variantRows as $variant) {
                $variant->reserved_qty = isset($reservedByVariant[(int) $variant->id])
                    ? $reservedByVariant[(int) $variant->id] : 0;
                $variant->pos_sold_qty = isset($soldByVariant[(int) $variant->id])
                    ? $soldByVariant[(int) $variant->id] : 0;
                $variant->stock_qty = max(0, (int) $variant->stock_qty - (int) ($variant->reserved_qty ?? 0) - $variant->pos_sold_qty);
                $variantsByProduct[$variant->product_id][] = $variant;
            }
        }

        $data = [];
        $totals = [
            'cost_price' => 0,
            'selling_price' => 0,
            'profit' => 0,
            'total_profit' => 0,
        ];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $cost = (float) $product->cost_price;
            $selling = (float) $product->selling_price;
            $unitProfit = $selling - $cost;
            $sold = (isset($posSoldByProduct[$productId]) ? $posSoldByProduct[$productId] : 0) +
                (isset($orderSoldByProduct[$productId]) ? $orderSoldByProduct[$productId] : 0);
            $added = isset($addedByProduct[$productId]) ? $addedByProduct[$productId] : 0;
            $reserved = isset($reservedByProduct[$productId]) ? $reservedByProduct[$productId] : 0;
            $supplier = $this->vendorName($product);
            $productImages = $imagesByProduct->get($product->id);
            $productImageUrls = [];
            $primaryImage = null;
            if ($productImages) {
                foreach ($productImages as $productImage) {
                    if (!$productImage->image_name) continue;
                    $imagePath = public_path('uploads/images/' . $productImage->image_name);
                    if (!File::exists($imagePath)) continue;
                    if ($primaryImage === null) $primaryImage = $productImage;
                    $imageVersion = filemtime($imagePath) . '-' . filesize($imagePath);
                    $productImageUrls[] = url('api/v1/product-images/' . $productImage->id) .
                        '?v=' . $imageVersion;
                }
            }

            $data[] = [
                'id' => (int) $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'vendor_id' => (int) $product->vendor_id,
                'supplier' => $supplier,
                'cost_price' => $cost,
                'selling_price' => $selling,
                'profit' => $unitProfit,
                'total_profit' => $sold * $unitProfit,
                'stock_remaining' => $added - $sold - $reserved,
                'reserved_qty' => $reserved,
                'stock_threshold' => (int) $product->stock_threshold,
                'sku' => (string) $product->sku,
                'status' => $product->inventory_status,
                'signature_product' => $product->signature_product ?: 'No',
                'barcode' => (string) ($product->barcode ?? ''),
                'image_url' => isset($productImageUrls[0]) ? $productImageUrls[0] : null,
                'image_urls' => $productImageUrls,
                'image_full_url' => $primaryImage && $primaryImage->image_name
                    ? url('public/uploads/images/' . $primaryImage->image_name)
                    : null,
                'recommendation_ids' => isset($recommendationsByProduct[$product->id])
                    ? $recommendationsByProduct[$product->id]
                    : [],
                'has_variants' => (bool) ($product->has_variants ?? false),
                'variants' => ((bool) ($product->has_variants ?? false) && isset($variantsByProduct[$product->id]))
                    ? $variantsByProduct[$product->id]
                    : [],
                'shop_display_group' => isset($shopGroupsByProduct[$productId])
                    ? $shopGroupsByProduct[$productId] : null,
            ];

            $totals['cost_price'] += $cost;
            $totals['selling_price'] += $selling;
            $totals['profit'] += $unitProfit;
            $totals['total_profit'] += $sold * $unitProfit;
        }

        // Allowlists, so a role added later does not see costs by default.
        $canSeeCosts = in_array($auth['role'], ['admin', 'branch_manager', 'local_dev'], true);
        $canSeeSuppliers = $canSeeCosts || in_array($auth['role'], ['farm_operator', 'subscriber'], true);

        $responseTotals = $totals;
        if (!$canSeeCosts) {
            $responseTotals = [
                'cost_price' => 0,
                'selling_price' => 0,
                'profit' => 0,
                'total_profit' => 0,
            ];
            foreach ($data as &$productRow) {
                unset($productRow['cost_price'], $productRow['profit'], $productRow['total_profit']);
                if (!$canSeeSuppliers) {
                    unset($productRow['vendor_id'], $productRow['supplier']);
                }
            }
            unset($productRow);
        }

        return $this->json([
            'data' => $data,
            'totals' => $responseTotals,
            'vendors' => $canSeeSuppliers ? $this->vendorOptions() : [],
        ]);
    }

    public function productImage($id)
    {
        $image = AllImages::where('id', $id)->where('keys', 'prod_img')->first();
        if (!$image || !$image->image_name) {
            return response('', 404)->header('Access-Control-Allow-Origin', '*');
        }

        $source = public_path('uploads/images/' . $image->image_name);
        if (!File::exists($source)) {
            return response('', 404)->header('Access-Control-Allow-Origin', '*');
        }

        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png'], true)) {
            return response()->file($source, [
                'Cache-Control' => 'public, max-age=86400',
                'Access-Control-Allow-Origin' => '*',
            ]);
        }

        $modified = filemtime($source);
        $sourceSize = filesize($source);
        $format = $extension === 'png' ? 'png' : 'jpg';
        $directory = public_path('uploads/product-thumbnails');
        $thumbnail = $directory . DIRECTORY_SEPARATOR .
            'product-' . (int) $id . '-' . $modified . '-' . $sourceSize . '.' . $format;
        if (!File::exists($thumbnail)) {
            if (!File::isDirectory($directory)) {
                File::makeDirectory($directory, 0755, true);
            }
            try {
                \Intervention\Image\Facades\Image::make($source)
                    ->resize(640, 640, function ($constraint) {
                        $constraint->aspectRatio();
                        $constraint->upsize();
                    })
                    ->encode($format, 82)
                    ->save($thumbnail);
            } catch (\Exception $error) {
                Log::warning('Product thumbnail generation failed.', [
                    'image_id' => $id,
                    'error' => $error->getMessage(),
                ]);
                return response()->file($source, [
                    'Cache-Control' => 'public, max-age=86400',
                    'Access-Control-Allow-Origin' => '*',
                ]);
            }
        }

        return response()->file($thumbnail, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    public function uploadProductImage(Request $request, $id)
    {
        if ($failure = $this->authorizationFailure($request)) {
            return $failure;
        }

        $product = Product::find($id);
        if (!$product) {
            return $this->json(['message' => 'Product not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,jpg,png,gif,webp|max:5120',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'Choose a valid JPG, PNG, GIF, or WebP image up to 5 MB.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $directory = public_path('uploads/images');
        if (!File::isDirectory($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        $upload = $request->file('image');
        $extension = strtolower($upload->getClientOriginalExtension());
        $imageName = 'shop_' . (int) $id . '_' . date('YmdHis') . '_' .
            substr(sha1(uniqid((string) mt_rand(), true)), 0, 10) . '.' . $extension;
        $upload->move($directory, $imageName);

        $image = new AllImages();
        $image->image_name = $imageName;
        $image->foreign_id = $product->id;
        $image->keys = 'prod_img';
        $image->date = date('Y-m-d');
        $image->save();

        return $this->json([
            'message' => 'Product photo updated.',
            'image_url' => url('api/v1/product-images/' . $image->id),
        ], 201);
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
        if ($request->has('recommended_product_ids') &&
            !Schema::hasTable('product_recommendations')) {
            return $this->json([
                'message' => 'Product recommendations are not configured yet. Run the Botkeeping database migrations.',
            ], 409);
        }
        if ($request->has('shop_group_product_ids') &&
            (!Schema::hasTable('shop_product_display_groups') ||
                !Schema::hasTable('shop_product_display_group_items') ||
                !Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id'))) {
            return $this->json([
                'message' => 'Merged shop cards are not configured yet. Run the Botkeeping database migrations.',
            ], 409);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|max:255',
            'description' => 'sometimes|max:255',
            'vendor_id' => 'required|integer|exists:vendors,id',
            'cost_price' => 'required|numeric|min:0|max:99999999.99',
            'selling_price' => 'required|numeric|min:0|max:99999999.99',
            'stock_threshold' => 'required|integer|min:0',
            'sku' => 'max:255',
            'status' => 'required|in:Active,Inactive',
            'signature_product' => 'sometimes|in:Yes,No',
            'barcode' => 'sometimes|string|max:255',
            'has_variants' => 'sometimes|boolean',
            'variants' => 'sometimes|array',
            'variants.*.id' => 'sometimes|integer|exists:product_variants,id',
            'variants.*.variant_name' => 'sometimes|required|string|max:100',
            'variants.*.price_override' => 'sometimes|numeric|min:0.01|max:99999999.99',
            'variants.*.stock_qty' => 'sometimes|integer|min:0',
            'variants.*._delete' => 'sometimes|boolean',
            'recommended_product_ids' => 'array',
            'recommended_product_ids.*' => 'integer|exists:products,id',
            'shop_group_product_ids' => 'sometimes|array',
            'shop_group_product_ids.*' => 'integer|exists:products,id',
            'shop_display_title' => 'sometimes|string|max:255',
            'shop_display_description' => 'sometimes|string|max:255',
            'shop_display_price' => 'sometimes',
            'shop_display_photo_product_id' => 'sometimes|integer|exists:products,id',
        ]);

        if ($validator->fails()) {
            return $this->json([
                'message' => 'Check the product details and try again.',
                'errors' => $validator->errors(),
            ], 422);
        }
        $displayPriceInput = $request->input('shop_display_price');
        if ($request->has('shop_display_price') && $displayPriceInput !== null &&
            $displayPriceInput !== '' && (!is_numeric($displayPriceInput) ||
                (float) $displayPriceInput < 0 || (float) $displayPriceInput > 99999999.99)) {
            return $this->json(['message' => 'Enter a valid merged card display price.'], 422);
        }

        $activeRecommendationIds = null;
        if ($request->has('recommended_product_ids')) {
            $recommendationIds = array_values(array_unique(array_map(
                'intval',
                $request->input('recommended_product_ids', [])
            )));
            $activeRecommendationIds = empty($recommendationIds)
                ? []
                : array_values(array_map(
                    'intval',
                    DB::table('products')
                        ->whereIn('id', $recommendationIds)
                        ->where('inventory_status', 'Active')
                        ->where('id', '!=', $id)
                        ->pluck('id')
                ));
            if (count($activeRecommendationIds) !== count($recommendationIds)) {
                return $this->json([
                    'message' => 'Recommendations must be different active products.',
                ], 422);
            }
        }

        $shopGroupInput = null;
        if ($request->has('shop_group_product_ids')) {
            $shopGroupIds = array_values(array_unique(array_map(
                'intval',
                $request->input('shop_group_product_ids', [])
            )));
            if (!in_array((int) $id, $shopGroupIds, true)) {
                return $this->json([
                    'message' => 'A merged shop card must include the product being edited.',
                ], 422);
            }
            $currentGroup = DB::table('shop_product_display_group_items')
                ->where('product_id', (int) $id)->first();
            $membershipQuery = DB::table('shop_product_display_group_items')
                ->whereIn('product_id', $shopGroupIds);
            if ($currentGroup) {
                $membershipQuery->where('group_id', '!=', $currentGroup->group_id);
            }
            $conflictingMembership = $membershipQuery->exists();
            if ($conflictingMembership) {
                return $this->json([
                    'message' => 'One selected product already belongs to another merged shop card. Edit that card first.',
                ], 422);
            }
            if (count($shopGroupIds) > 1 && trim((string) $request->input('shop_display_title', '')) === '') {
                return $this->json(['message' => 'Enter a title for the merged shop card.'], 422);
            }
            $displayPhotoProductId = $request->input('shop_display_photo_product_id', (int) $id);
            $shopGroupInput = [
                'product_ids' => $shopGroupIds,
                'display_title' => trim((string) $request->input('shop_display_title', $product->name)),
                'display_description' => trim((string) $request->input('shop_display_description', '')),
                'display_price' => $request->input('shop_display_price') === ''
                    ? null : $request->input('shop_display_price'),
                'display_photo_product_id' => (int) $displayPhotoProductId,
                'existing_group_id' => $currentGroup ? (int) $currentGroup->group_id : null,
            ];
        }

        DB::transaction(function () use (
            $product,
            $request,
            $id,
            $activeRecommendationIds,
            $shopGroupInput
        ) {
            $product->name = trim($request->input('name'));
            if (array_key_exists('description', $request->all())) {
                $product->description = trim((string) $request->input('description'));
            }
            $product->vendor_id = $request->input('vendor_id');
            $product->cost_price = $request->input('cost_price');
            $product->price = $request->input('selling_price');
            $product->stock_threshold = $request->input('stock_threshold');
            $product->sr_priority = $request->input('sku', '');
            $product->inventory_status = $request->input('status');
            if ($request->has('signature_product')) {
                $product->signature_product = $request->input('signature_product');
            }
            if (array_key_exists('barcode', $request->all())) {
                $product->barcode = $request->input('barcode', '');
            }
            if (Schema::hasColumn('products', 'has_variants')) {
                $hasVariants = $request->input(
                    'has_variants',
                    (bool) ($product->has_variants ?? false)
                );
                $product->has_variants = filter_var(
                    $hasVariants,
                    FILTER_VALIDATE_BOOLEAN
                );
                $product->save();

                if ($request->has('variants')) {
                    $variants = $request->input('variants', []);
                    foreach ($variants as $variant) {
                        if (isset($variant['_delete']) && $variant['_delete'] && isset($variant['id'])) {
                            ProductVariant::where('id', $variant['id'])->where('product_id', $id)->delete();
                            continue;
                        }
                        if (isset($variant['id'])) {
                            ProductVariant::where('id', $variant['id'])->where('product_id', $id)->update([
                                'variant_name' => trim($variant['variant_name']),
                                'price_override' => isset($variant['price_override']) ? $variant['price_override'] : null,
                                'stock_qty' => isset($variant['stock_qty']) ? $variant['stock_qty'] : 0,
                                'updated_at' => date('Y-m-d H:i:s'),
                            ]);
                        } else {
                            ProductVariant::create([
                                'product_id' => $id,
                                'variant_name' => trim($variant['variant_name']),
                                'price_override' => isset($variant['price_override']) ? $variant['price_override'] : null,
                                'stock_qty' => isset($variant['stock_qty']) ? $variant['stock_qty'] : 0,
                            ]);
                        }
                    }
                }
                if (!$product->has_variants) {
                    ProductVariant::where('product_id', $id)->delete();
                }
            }

            if ($activeRecommendationIds !== null) {
                DB::table('product_recommendations')->where('product_id', $id)->delete();
                $now = date('Y-m-d H:i:s');
                foreach ($activeRecommendationIds as $recommendationId) {
                    DB::table('product_recommendations')->insert([
                        'product_id' => $id,
                        'recommended_product_id' => $recommendationId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            if ($shopGroupInput !== null) {
                $now = date('Y-m-d H:i:s');
                $productIds = $shopGroupInput['product_ids'];
                $groupId = $shopGroupInput['existing_group_id'];
                if (count($productIds) < 2) {
                    if ($groupId) {
                        DB::table('shop_product_display_group_items')->where('group_id', $groupId)->delete();
                        DB::table('shop_product_display_groups')->where('id', $groupId)->delete();
                    }
                } else {
                    $groupValues = [
                        'display_title' => $shopGroupInput['display_title'],
                        'display_description' => $shopGroupInput['display_description'],
                        'display_price' => $shopGroupInput['display_price'],
                        'display_photo_product_id' => $shopGroupInput['display_photo_product_id'],
                        'updated_at' => $now,
                    ];
                    if ($groupId) {
                        DB::table('shop_product_display_groups')->where('id', $groupId)->update($groupValues);
                    } else {
                        $groupValues['created_at'] = $now;
                        $groupId = DB::table('shop_product_display_groups')->insertGetId($groupValues);
                    }
                    DB::table('shop_product_display_group_items')->where('group_id', $groupId)->delete();
                    foreach ($productIds as $position => $productId) {
                        DB::table('shop_product_display_group_items')->insert([
                            'group_id' => $groupId,
                            'product_id' => $productId,
                            'sort_order' => $position,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
        });

        return $this->json(['message' => 'Product updated in Botkeeping.']);
    }

    public function addStock(Request $request, $id)
    {
        $auth = $this->firebaseAdmin($request, ['admin', 'branch_manager']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.',
            ], $status);
        }
        $addedByRole = !empty($auth['local_dev']) ? 'admin' : $auth['role'];
        $addedByName = trim((string) (isset($auth['name']) ? $auth['name'] : ''));
        if ($addedByName === '') {
            $addedByName = ucwords(str_replace('_', ' ', $addedByRole));
        }

        $product = Product::find($id);
        if (!$product) {
            return $this->json(['message' => 'Product not found.'], 404);
        }
        $hasVariants = Schema::hasColumn('products', 'has_variants') && (bool) $product->has_variants;
        $variantInput = $request->input('variant_id');
        $hasVariantId = $variantInput !== null && trim((string) $variantInput) !== '';
        if (($hasVariants || $hasVariantId) && !Schema::hasTable('product_variants')) {
            return $this->json([
                'message' => 'Product variant tables are missing. Run the Botkeeping database migrations before adding stock.',
            ], 409);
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
            'variant_id' => 'sometimes|integer|exists:product_variants,id',
        ]);

        if ($validator->fails()) {
            return $this->json([
                'message' => 'Check the stock details and try again.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $quantity = (int) $request->input('quantity');
        $batchCode = trim((string) $request->input('batch_code', ''));
        $variantId = $hasVariantId
            ? (int) $variantInput
            : null;
        if ($hasVariants && $variantId === null) {
            return $this->json(['message' => 'Choose a size variant before adding stock.'], 422);
        }
        $variant = null;
        if ($variantId !== null) {
            $variant = ProductVariant::where('id', $variantId)->where('product_id', $id)->first();
            if (!$variant) {
                return $this->json(['message' => 'Variant not found for this product.'], 404);
            }
        }
        if ($batchCode !== '' && ProductBatch::where('product_id', $id)->where('batch_code', $batchCode)->exists()) {
            return $this->json(['message' => 'That batch code already exists for this product.'], 422);
        }

        $receivedDate = date('Y-m-d');
        try {
            DB::transaction(function () use ($request, $id, $quantity, $batchCode, $receivedDate, $variantId, $addedByRole, $addedByName, $auth) {
                $variant = null;
                if ($variantId !== null) {
                    $variant = ProductVariant::where('id', $variantId)
                        ->where('product_id', $id)
                        ->lockForUpdate()
                        ->first();
                    if (!$variant) {
                        throw new \RuntimeException('The selected size variant no longer exists for this product.');
                    }
                }

                $inventory = new Inventory();
                $inventory->pro_id = $id;
                $inventory->added_qty = $quantity;
                $inventory->date = $receivedDate;
                $inventory->save();

                $batchData = [
                    'product_id' => $id,
                    'inventory_id' => $inventory->id,
                    'batch_code' => $batchCode !== '' ? $batchCode : 'pending',
                    'original_qty' => $quantity,
                    'expiry_date' => $request->input('expiry_date') ?: null,
                    'received_date' => $receivedDate,
                    'note' => $request->input('batch_note') ?: null,
                ];
                if (Schema::hasColumn('product_batches', 'variant_id')) {
                    $batchData['variant_id'] = $variantId;
                }
                if (Schema::hasColumn('product_batches', 'added_by_name')) {
                    $batchData['added_by_name'] = $addedByName;
                }
                if (Schema::hasColumn('product_batches', 'added_by_role')) {
                    $batchData['added_by_role'] = $addedByRole;
                }
                if (Schema::hasColumn('product_batches', 'added_by_uid')) {
                    $batchData['added_by_uid'] = isset($auth['uid']) && $auth['uid'] !== ''
                        ? $auth['uid']
                        : null;
                }
                $batch = ProductBatch::create($batchData);

                if ($batchCode === '') {
                    $batch->batch_code = 'B-' . str_pad($batch->id, 3, '0', STR_PAD_LEFT);
                    $batch->save();
                }

                if ($variant) {
                    $variant->increment('stock_qty', $quantity);
                }
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        } catch (\Exception $error) {
            Log::error('Botkeeping inventory stock update failed: ' . $error->getMessage());
            return $this->json(['message' => 'Stock could not be added. Check the Botkeeping log and try again.'], 500);
        }

        return $this->json(['message' => 'Stock quantity added in Botkeeping.']);
    }

    public function storeCustomerOrder(Request $request)
    {
        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items') ||
            !Schema::hasTable('botkeeping_order_daily_sequences') ||
            !Schema::hasColumn('botkeeping_orders', 'order_source') ||
            !Schema::hasColumn('botkeeping_orders', 'booking_date') ||
            !Schema::hasColumn('botkeeping_orders', 'booking_time')) {
            return $this->json([
                'message' => 'Botkeeping order tables are missing or outdated. Run php artisan migrate in Botkeeping.',
            ], 409);
        }

        $auth = $this->firebaseAdmin($request, ['admin', 'customer', 'subscriber', 'farm_operator']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.',
            ], $status);
        }
        if (empty($auth['uid'])) {
            return $this->json(['message' => 'Sign in again before placing an order.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'firestore_order_id' => 'required|string|max:64|regex:/^[A-Za-z0-9_-]+$/',
            'customer_uid' => 'required|string|max:128',
            'customer_name' => 'required|string|max:255',
            'customer_type' => 'sometimes|in:walk_in,fb,text,call',
            // This Laravel version skips non-implicit rules for empty values;
            // avoid the newer `nullable` rule, which it does not implement.
            'customer_email' => 'email|max:255',
            'customer_phone' => 'required|string|max:32',
            'payment_method' => 'required|in:cash,gcash',
            'items' => 'required|array|min:1',
            'items.*.productId' => 'required|integer|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unitPrice' => 'required|numeric|min:0',
            'items.*.imageUrl' => 'string|max:2048',
            'items.*.variant_id' => 'sometimes|integer|min:1',
            'total' => 'required|numeric|min:0',
            'fulfillment' => 'required|in:delivery,pickup',
            'booking_date' => 'date_format:Y-m-d',
            'booking_time' => 'date_format:H:i',
            'delivery_address' => 'string',
            'customer_note' => 'string',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'The order details are incomplete or invalid.',
                'errors' => $validator->errors(),
            ], 422);
        }
        if ((string) $request->input('customer_uid') !== (string) $auth['uid']) {
            return $this->json(['message' => 'The signed-in account does not match this order.'], 403);
        }
        if (($request->input('booking_date') && !$request->input('booking_time')) ||
            (!$request->input('booking_date') && $request->input('booking_time'))) {
            return $this->json([
                'message' => 'A booked order needs both a date and a time.',
            ], 422);
        }
        if ($request->input('booking_date') && $request->input('booking_time')) {
            $bookingAt = \Carbon\Carbon::parse(
                $request->input('booking_date') . ' ' . $request->input('booking_time'),
                'Asia/Manila'
            );
            if ($bookingAt->lt(\Carbon\Carbon::now('Asia/Manila'))) {
                return $this->json(['message' => 'Choose a future date and time for a booked order.'], 422);
            }
        }
        // In local development Firebase role lookup is intentionally skipped,
        // so use the POS's explicit walk-in flag there. On hosted requests,
        // only verified farm_operator and subscriber accounts can create walk-in orders.
        $isWalkIn = $request->input('order_source') === 'walk_in' &&
            (in_array($auth['role'], ['farm_operator', 'subscriber'], true) ||
                !empty($auth['local_dev']));
        $orderSource = $isWalkIn ? 'walk_in' : 'online';
        if ($orderSource === 'walk_in' && $request->input('fulfillment') !== 'pickup') {
            return $this->json(['message' => 'Walk-in orders must be recorded as pickup orders.'], 422);
        }
        if ($request->input('fulfillment') === 'delivery' &&
            $request->input('payment_method') !== 'gcash') {
            return $this->json(['message' => 'Delivery orders must use GCash payment.'], 422);
        }

        $items = $request->input('items');
        foreach ($items as $item) {
            if (empty($item['variant_id'])) {
                continue;
            }
            if (!Schema::hasTable('product_variants') ||
                !Schema::hasColumn('botkeeping_order_items', 'variant_id')) {
                return $this->json([
                    'message' => 'Product variant order support is not configured yet. Run the Botkeeping migrations.',
                ], 409);
            }
            $variantExists = DB::table('product_variants')
                ->where('id', (int) $item['variant_id'])
                ->where('product_id', (int) $item['productId'])
                ->exists();
            if (!$variantExists) {
                return $this->json([
                    'message' => 'One of the selected sizes is no longer available. Refresh the products and try again.',
                ], 422);
            }
        }
        $calculatedTotal = 0;
        foreach ($items as $item) {
            $calculatedTotal += (int) $item['quantity'] * (float) $item['unitPrice'];
        }
        if (abs($calculatedTotal - (float) $request->input('total')) > 0.01) {
            return $this->json(['message' => 'The order total does not match its items.'], 422);
        }

        $now = \Carbon\Carbon::now('Asia/Manila');
        $orderDate = $now->toDateString();
        $orderedAt = $now->toDateTimeString();
        $timestamp = $now->toDateTimeString();
        $reservationService = new \App\Services\OrderInventoryReservationService();

        try {
            $savedOrder = DB::transaction(function () use (
                $request,
                $items,
                $orderDate,
                $orderedAt,
                $timestamp,
                $orderSource,
                $reservationService,
                $auth
            ) {
                DB::statement(
                    'INSERT IGNORE INTO botkeeping_order_daily_sequences '
                    . '(order_date, last_number, created_at, updated_at) VALUES (?, 0, ?, ?)',
                    [$orderDate, $timestamp, $timestamp]
                );
                $sequence = DB::table('botkeeping_order_daily_sequences')
                    ->where('order_date', $orderDate)
                    ->lockForUpdate()
                    ->first();

                $existing = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $request->input('firestore_order_id'))
                    ->first();
                if ($existing) {
                    return [
                        'order_number' => (int) $existing->order_number,
                        'order_date' => $existing->order_date,
                        'ordered_at' => $existing->ordered_at,
                    ];
                }

                $orderNumber = ((int) $sequence->last_number) + 1;
                DB::table('botkeeping_order_daily_sequences')
                    ->where('order_date', $orderDate)
                    ->update([
                        'last_number' => $orderNumber,
                        'updated_at' => $timestamp,
                    ]);

                $orderData = [
                    'firestore_order_id' => $request->input('firestore_order_id'),
                    'order_date' => $orderDate,
                    'booking_date' => $request->input('booking_date'),
                    'booking_time' => $request->input('booking_time'),
                    'order_number' => $orderNumber,
                    'customer_uid' => $request->input('customer_uid'),
                    'order_source' => $orderSource,
                    'customer_name' => $request->input('customer_name'),
                    'customer_email' => $request->input('customer_email'),
                    'customer_phone' => $request->input('customer_phone'),
                    'payment_method' => $request->input('payment_method'),
                    'fulfillment' => $request->input('fulfillment'),
                    'delivery_address' => $request->input('delivery_address'),
                    'customer_note' => $request->input('customer_note'),
                    'total' => round((float) $request->input('total'), 2),
                    'status' => $orderSource === 'walk_in' ? 'approved' : 'submitted',
                    'ordered_at' => $orderedAt,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
                if (Schema::hasColumn('botkeeping_orders', 'customer_type')) {
                    $orderData['customer_type'] = $orderSource === 'walk_in'
                        ? $request->input('customer_type', 'walk_in')
                        : null;
                }
                $dbOrderId = DB::table('botkeeping_orders')->insertGetId($orderData);
                (new \App\Services\OrderConversationService())->recordStatusTransition(
                    $request->input('firestore_order_id'),
                    $orderSource,
                    '',
                    $orderData['status'],
                    $request->input('customer_uid'),
                    null,
                    $auth['uid']
                );

                foreach ($items as $item) {
                    $quantity = (int) $item['quantity'];
                    $unitPrice = round((float) $item['unitPrice'], 2);
                    $orderItem = [
                        'botkeeping_order_id' => $dbOrderId,
                        'firestore_order_id' => $request->input('firestore_order_id'),
                        'product_id' => (int) $item['productId'],
                        'product_name' => $item['name'],
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'line_total' => round($quantity * $unitPrice, 2),
                        'image_url' => isset($item['imageUrl']) ? $item['imageUrl'] : '',
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];
                    if (Schema::hasColumn('botkeeping_order_items', 'base_unit_price')) {
                        $orderItem['base_unit_price'] = $unitPrice;
                    }
                    if (Schema::hasColumn('botkeeping_order_items', 'base_line_total')) {
                        $orderItem['base_line_total'] = round($quantity * $unitPrice, 2);
                    }
                    if (Schema::hasColumn('botkeeping_order_items', 'base_quantity')) {
                        $orderItem['base_quantity'] = $quantity;
                    }
                    if (Schema::hasColumn('botkeeping_order_items', 'variant_id')) {
                        $orderItem['variant_id'] = !empty($item['variant_id'])
                            ? (int) $item['variant_id']
                            : null;
                    }
                    DB::table('botkeeping_order_items')->insert($orderItem);
                }

                if ($orderSource === 'walk_in') {
                    $reservationService->reserve($request->input('firestore_order_id'));
                }

                return [
                    'order_number' => $orderNumber,
                    'order_date' => $orderDate,
                    'ordered_at' => $orderedAt,
                ];
            });
        } catch (\Exception $error) {
            $message = $error instanceof \RuntimeException
                ? $error->getMessage()
                : 'Botkeeping could not save this order. Check the database connection and order-table migration.';
            return $this->json(['message' => $message], $error instanceof \RuntimeException ? 409 : 500);
        }

        $orderedAtIso = \Carbon\Carbon::parse($savedOrder['ordered_at'], 'Asia/Manila')->toIso8601String();
        return $this->json([
            'order_number' => (int) $savedOrder['order_number'],
            'order_date' => $savedOrder['order_date'],
            'ordered_at' => $orderedAtIso,
            'order_id' => $request->input('firestore_order_id'),
        ], 201);
    }

    /** Return the signed-in account's orders directly from Botkeeping SQL. */
    public function listOrders(Request $request)
    {
        if (!Schema::hasTable('botkeeping_orders') || !Schema::hasTable('botkeeping_order_items')) {
            return $this->json(['message' => 'The Botkeeping app order migration has not been applied yet.'], 409);
        }

        $auth = $this->firebaseAdmin($request, [
            'admin',
            'customer',
            'subscriber',
            'farm_operator',
            'branch_manager',
        ]);
        if ($auth['status'] !== 200 || empty($auth['uid'])) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Sign in to view orders.'], $status);
        }

        $query = DB::table('botkeeping_orders');
        $scope = $request->query('scope');
        $activeStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested',
            'delivery_payment_submitted', 'delivery_payment_received',
            'out_for_delivery', 'delivered',
        ];
        if ($scope === 'messaging') {
            // Orders the account is allowed to review: customers see their own;
            // operators can see unassigned pending orders and orders assigned
            // to them; subscribers see their own and assigned orders; admins
            // and branch managers can review all active and delivered orders.
            if (in_array($auth['role'], ['admin', 'branch_manager'], true)) {
                // Keep this feed aligned with orderChatContext(), which allows
                // supervisors to review pending, ongoing, and delivered orders.
                $query->whereIn('status', $activeStatuses);
            } elseif ($auth['role'] === 'farm_operator') {
                $query->where(function ($q) use ($auth) {
                    $q->where('customer_uid', $auth['uid'])
                        ->orWhere('approved_by_uid', $auth['uid'])
                        ->orWhere(function ($pending) {
                            $pending->where('status', 'submitted')
                                ->where(function ($unassigned) {
                                    $unassigned->whereNull('approved_by_uid')
                                        ->orWhere('approved_by_uid', '');
                                });
                        });
                    if (Schema::hasTable('botkeeping_order_messages')) {
                        $q->orWhereIn('firestore_order_id', DB::table('botkeeping_order_messages')
                            ->where(function ($messages) use ($auth) {
                                $messages->where('sender_uid', $auth['uid'])
                                    ->orWhere('recipient_uid', $auth['uid']);
                            })
                            ->select('order_id'));
                    }
                });
            } else {
                $query->where(function ($q) use ($auth) {
                    $q->where('customer_uid', $auth['uid']);
                    if ($auth['role'] === 'subscriber') {
                        $q->orWhere('approved_by_uid', $auth['uid']);
                        if (Schema::hasTable('botkeeping_order_messages')) {
                            $q->orWhereIn('firestore_order_id', DB::table('botkeeping_order_messages')
                                ->where(function ($messages) use ($auth) {
                                    $messages->where('sender_uid', $auth['uid'])
                                        ->orWhere('recipient_uid', $auth['uid']);
                                })
                                ->select('order_id'));
                        }
                    }
                });
            }
            if (Schema::hasColumn('botkeeping_orders', 'order_source')) {
                $query->where(function ($source) {
                    $source->whereNull('order_source')
                        ->orWhere('order_source', '!=', 'walk_in');
                });
            }
        } elseif ($auth['role'] === 'customer' ||
            ($auth['role'] === 'subscriber' && $scope !== 'operator') ||
            (!empty($auth['local_dev']) && $scope === 'mine')) {
            $query->where('customer_uid', $auth['uid']);
        } elseif ($auth['role'] === 'farm_operator') {
            if ($scope === 'mine') {
                $query->where('customer_uid', $auth['uid']);
            }
        } elseif ($auth['role'] === 'branch_manager') {
            $query->whereIn('status', $activeStatuses);
        }

        $orders = $query->orderBy('ordered_at', 'desc')->get();
        $ids = array_map(function ($order) {
            return $order->firestore_order_id;
        }, $orders);
        $items = empty($ids) ? collect() : collect(DB::table('botkeeping_order_items')
            ->whereIn('firestore_order_id', $ids)->orderBy('id')->get())->groupBy('firestore_order_id');
        $deducted = [];
        if (Schema::hasTable('inventory_order_deductions') && !empty($ids)) {
            $deducted = DB::table('inventory_order_deductions')
                ->whereIn('order_id', $ids)->distinct()->pluck('order_id');
        }
        $unreadByOrder = [];
        if (Schema::hasTable('botkeeping_order_messages') &&
            Schema::hasColumn('botkeeping_order_messages', 'read_at') && !empty($ids)) {
            $canSeeUnassignedMessages = in_array($auth['role'], ['farm_operator'], true) ||
                ($auth['role'] === 'subscriber' && $request->query('scope') === 'operator') ||
                (!empty($auth['local_dev']) && $request->query('scope') !== 'mine');
            $unreadQuery = DB::table('botkeeping_order_messages')->whereIn('order_id', $ids);
            if (!in_array($auth['role'], ['admin', 'branch_manager'], true)) {
                $unreadQuery->where(function ($query) use ($auth, $canSeeUnassignedMessages) {
                    $query->where('recipient_uid', $auth['uid']);
                    if ($canSeeUnassignedMessages) {
                        $query->orWhere(function ($unassigned) use ($auth) {
                            $unassigned->whereNull('recipient_uid')
                                ->where('sender_uid', '!=', $auth['uid']);
                        });
                    }
                });
            }
            foreach ($unreadQuery->whereNull('read_at')
                ->select('order_id', DB::raw('COUNT(*) as unread_count'))
                ->groupBy('order_id')->get() as $unreadRow) {
                $unreadByOrder[$unreadRow->order_id] = (int) $unreadRow->unread_count;
            }
        }
        $messageByOrder = [];
        if (Schema::hasTable('botkeeping_order_messages') && !empty($ids)) {
            foreach (DB::table('botkeeping_order_messages')
                ->whereIn('order_id', $ids)
                ->select('order_id', DB::raw('COUNT(*) as message_count'))
                ->groupBy('order_id')->get() as $messageRow) {
                $messageByOrder[$messageRow->order_id] = (int) $messageRow->message_count;
            }
        }

        $data = [];
        foreach ($orders as $order) {
            $orderItems = isset($items[$order->firestore_order_id]) ? $items[$order->firestore_order_id] : collect();
            $baseTotal = 0;
            foreach ($orderItems as $orderItem) {
                $baseUnitPrice = isset($orderItem->base_unit_price) && $orderItem->base_unit_price !== null
                    ? (float) $orderItem->base_unit_price
                    : (float) $orderItem->unit_price;
                $baseTotal += (int) $orderItem->quantity * $baseUnitPrice;
            }
            $data[] = [
                'id' => $order->firestore_order_id,
                'orderSource' => isset($order->order_source) ? $order->order_source : 'online',
                'customerType' => isset($order->customer_type) ? $order->customer_type : null,
                'customerUid' => $order->customer_uid,
                'customerName' => $order->customer_name,
                'customerEmail' => $order->customer_email,
                'customerPhone' => $order->customer_phone,
                'paymentMethod' => $order->payment_method,
                'items' => $orderItems->map(function ($item) {
                    return [
                        'itemId' => (int) $item->id,
                        'productId' => (int) $item->product_id,
                        'variantId' => !empty($item->variant_id) ? (int) $item->variant_id : null,
                        'name' => $item->product_name,
                        'quantity' => (int) $item->quantity,
                        'baseQuantity' => isset($item->base_quantity) && $item->base_quantity !== null
                            ? (int) $item->base_quantity
                            : (int) $item->quantity,
                        'unitPrice' => (float) $item->unit_price,
                        'lineTotal' => (float) $item->line_total,
                        'imageUrl' => $item->image_url,
                    ];
                })->values()->all(),
                'total' => (float) $order->total,
                'baseTotal' => round($baseTotal, 2),
                'priceOverride' => isset($order->price_override) && $order->price_override !== null
                    ? (float) $order->price_override
                    : null,
                'fulfillment' => $order->fulfillment,
                'deliveryAddress' => $order->delivery_address,
                'customerNote' => $order->customer_note,
                'status' => $order->status,
                'orderNumber' => (int) $order->order_number,
                'orderDate' => $order->order_date,
                'bookingDate' => isset($order->booking_date) ? $order->booking_date : null,
                'bookingTime' => isset($order->booking_time) ? $order->booking_time : null,
                'orderDateTime' => $order->ordered_at,
                'createdAt' => $order->created_at,
                'updatedAt' => $order->updated_at,
                'operatorName' => isset($order->operator_name) ? $order->operator_name : '',
                'approvedByUid' => isset($order->approved_by_uid) ? $order->approved_by_uid : '',
                'unreadCount' => isset($unreadByOrder[$order->firestore_order_id])
                    ? $unreadByOrder[$order->firestore_order_id]
                    : 0,
                'messageCount' => isset($messageByOrder[$order->firestore_order_id])
                    ? $messageByOrder[$order->firestore_order_id]
                    : 0,
                'operatorNote' => isset($order->operator_note) ? $order->operator_note : '',
                'itemPhotoUrl' => isset($order->item_photo_url) ? $order->item_photo_url : '',
                'paymentProofUrl' => isset($order->payment_proof_url) ? $order->payment_proof_url : '',
                'deliveryFeeAmount' => isset($order->delivery_fee_amount) ? (float) $order->delivery_fee_amount : null,
                'deliveryQuoteUrl' => isset($order->delivery_quote_url) ? $order->delivery_quote_url : '',
                'deliveryPaymentProofUrl' => isset($order->delivery_payment_proof_url) ? $order->delivery_payment_proof_url : '',
                'deliveryPaymentSubmittedAt' => isset($order->delivery_payment_submitted_at) ? $order->delivery_payment_submitted_at : null,
                'deliveryPaymentReceivedAt' => isset($order->delivery_payment_received_at) ? $order->delivery_payment_received_at : null,
                'paymentSubmittedAt' => isset($order->payment_submitted_at) ? $order->payment_submitted_at : null,
                'paymentReceivedAt' => isset($order->payment_received_at) ? $order->payment_received_at : null,
                'outForDeliveryAt' => isset($order->out_for_delivery_at) ? $order->out_for_delivery_at : null,
                'deliveredAt' => isset($order->delivered_at) ? $order->delivered_at : null,
                'cancelledAt' => isset($order->cancelled_at) ? $order->cancelled_at : null,
                'cancelledBy' => isset($order->cancelled_by) ? $order->cancelled_by : '',
                'cancellationNote' => isset($order->cancellation_note) ? $order->cancellation_note : '',
                'inventoryDeducted' => in_array($order->firestore_order_id, $deducted, true),
                'botkeepingOrderSynced' => true,
            ];
        }

        return $this->json(['data' => $data]);
    }

    /** Read the text conversation attached to one order. */
    public function orderMessages(Request $request, $orderId)
    {
        $context = $this->orderChatContext($request, $orderId);
        if (isset($context['response'])) return $context['response'];
        if (!Schema::hasTable('botkeeping_order_messages')) {
            return $this->json(['message' => 'Order conversations are not configured yet. Apply the latest order chat migration.'], 409);
        }

        $afterId = max(0, (int) $request->query('after_id', 0));
        $query = DB::table('botkeeping_order_messages')->where('order_id', $orderId);
        if ($afterId > 0) {
            $rows = $query->where('id', '>', $afterId)->orderBy('id', 'asc')->take(101)->get();
            $hasMore = count($rows) > 100;
            $rows = array_slice(is_array($rows) ? $rows : $rows->all(), 0, 100);
        } else {
            $rows = $query->orderBy('id', 'desc')->take(101)->get();
            $hasMore = count($rows) > 100;
            $rows = array_slice(is_array($rows) ? $rows : $rows->all(), 0, 100);
            $rows = array_reverse($rows);
        }

        $messages = [];
        foreach ($rows as $row) {
            $messages[] = [
                'id' => (int) $row->id,
                'sender_uid' => (string) $row->sender_uid,
                'sender_name' => (string) $row->sender_name,
                'sender_role' => isset($row->sender_role) ? (string) $row->sender_role : null,
                'body' => (string) $row->body,
                'created_at' => $row->created_at,
            ];
        }
        if (empty($context['read_only_viewer']) &&
            Schema::hasColumn('botkeeping_order_messages', 'read_at') &&
            !empty($messages)) {
            $lastVisibleId = (int) $messages[count($messages) - 1]['id'];
            DB::table('botkeeping_order_messages')
                ->where('order_id', $orderId)
                ->where('recipient_uid', $context['auth']['uid'])
                ->whereNull('read_at')
                ->where('id', '<=', $lastVisibleId)
                ->update([
                    'read_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        }
        $auth = $context['auth'];
        $order = $context['order'];
        $isOwner = (string) $order->customer_uid === (string) $auth['uid'];
        $isApprover = empty($context['read_only_viewer']) && !empty($order->approved_by_uid) &&
            (string) $order->approved_by_uid === (string) $auth['uid'] &&
            (in_array($auth['role'], ['farm_operator', 'subscriber'], true) ||
                !empty($auth['local_dev']));
        $activeStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received', 'out_for_delivery',
        ];
        $supervisorCanSend = !empty($context['read_only_viewer']) &&
            in_array($order->status, $activeStatuses, true);
        $isSelfApproved = !empty($order->approved_by_uid) &&
            (string) $order->approved_by_uid === (string) $order->customer_uid;
        $canSend = $supervisorCanSend || (empty($context['read_only_viewer']) &&
            in_array($order->status, $activeStatuses, true) &&
            ($isOwner || $isApprover) &&
            ($order->status === 'submitted' || !empty($order->approved_by_uid)) &&
            !$isSelfApproved);
        return $this->json([
            'data' => $messages,
            'has_more' => $hasMore,
            'can_send' => $canSend,
            'is_approver' => $isApprover,
            'order_status' => $order->status,
            'last_id' => empty($messages) ? $afterId : (int) end($messages)['id'],
        ]);
    }

    /** Store a plain-text message for an order participant or supervisor. */
    public function sendOrderMessage(Request $request, $orderId)
    {
        $context = $this->orderChatContext($request, $orderId);
        if (isset($context['response'])) return $context['response'];
        if (!Schema::hasTable('botkeeping_order_messages')) {
            return $this->json(['message' => 'Order conversations are not configured yet. Apply the latest order chat migration.'], 409);
        }
        $validator = Validator::make($request->all(), [
            'message' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return $this->json(['message' => 'Enter a message up to 2,000 characters.', 'errors' => $validator->errors()], 422);
        }

        $auth = $context['auth'];
        $body = trim((string) $request->input('message'));
        if ($body === '') return $this->json(['message' => 'Enter a message before sending.'], 422);
        $senderRole = !empty($context['supervisor_role'])
            ? $context['supervisor_role']
            : (isset($auth['role']) ? $auth['role'] : 'customer');
        $saved = null;
        try {
            DB::transaction(function () use ($orderId, $auth, $body, $senderRole, &$saved) {
                $order = DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->lockForUpdate()->first();
                if (!$order) throw new \RuntimeException('Order not found.');
                $isSupervisor = in_array($senderRole, ['admin', 'branch_manager'], true);
                $isOwner = (string) $order->customer_uid === (string) $auth['uid'];
                $isApprover = !empty($order->approved_by_uid) &&
                    (string) $order->approved_by_uid === (string) $auth['uid'];
                $activeStatuses = [
                    'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
                    'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
                    'delivery_payment_received', 'out_for_delivery',
                ];
                if (!in_array($order->status, $activeStatuses, true)) {
                    throw new \RuntimeException('Messaging is available while the order is pending or ongoing.');
                }
                if (!$isSupervisor && (!$isOwner && !$isApprover ||
                    ($isApprover && !in_array($auth['role'], ['farm_operator', 'subscriber'], true) &&
                        empty($auth['local_dev'])))) {
                    throw new \RuntimeException('Messaging is available to the customer and assigned approver.');
                }
                if (!$isSupervisor && !empty($order->approved_by_uid) &&
                    (string) $order->approved_by_uid === (string) $order->customer_uid) {
                    throw new \RuntimeException('The customer and approver must be different accounts to use this conversation.');
                }
                if (!$isSupervisor && $order->status !== 'submitted' && empty($order->approved_by_uid)) {
                    throw new \RuntimeException('The assigned approver is not available for this order.');
                }
                $recipientUid = $isSupervisor
                    ? (!empty($order->approved_by_uid) ? $order->approved_by_uid : null)
                    : ($isOwner ? ($order->approved_by_uid ?: null) : $order->customer_uid);
                $name = trim((string) (isset($auth['name']) ? $auth['name'] : ''));
                if ($name === '') {
                    $name = $isSupervisor
                        ? ($senderRole === 'admin' ? 'Admin' : 'Branch manager')
                        : ($isOwner ? $order->customer_name : (isset($order->approved_by_name) ? $order->approved_by_name : 'Farm operator'));
                }
                $now = date('Y-m-d H:i:s');
                $storedName = substr($name, 0, 255);
                $messageData = [
                    'order_id' => $orderId,
                    'sender_uid' => $auth['uid'],
                    'recipient_uid' => $recipientUid,
                    'sender_name' => $storedName,
                    'body' => $body,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (Schema::hasColumn('botkeeping_order_messages', 'sender_role')) {
                    $messageData['sender_role'] = $senderRole;
                } elseif ($isSupervisor) {
                    $roleName = $senderRole === 'admin' ? 'Admin' : 'Branch manager';
                    $storedName = substr($roleName . ': ' . $name, 0, 255);
                    $messageData['sender_name'] = $storedName;
                }
                $saved = [
                    'id' => DB::table('botkeeping_order_messages')->insertGetId($messageData),
                    'sender_uid' => $auth['uid'],
                    'sender_name' => $name,
                    'sender_role' => $senderRole,
                    'body' => $body,
                    'created_at' => $now,
                ];
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }
        return $this->json(['data' => $saved], 201);
    }

    private function orderChatContext(Request $request, $orderId)
    {
        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasColumn('botkeeping_orders', 'approved_by_uid')) {
            return ['response' => $this->json(['message' => 'Order conversations are not configured yet. Apply the latest order chat migration.'], 409)];
        }
        $auth = $this->firebaseAdmin($request, [
            'customer', 'subscriber', 'farm_operator', 'branch_manager', 'admin',
        ]);
        if ($auth['status'] !== 200 || empty($auth['uid'])) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return ['response' => $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status)];
        }
        $order = DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->first();
        if (!$order || (isset($order->order_source) && $order->order_source === 'walk_in')) {
            return ['response' => $this->json(['message' => 'This order conversation is not available.'], 404)];
        }
        $role = isset($auth['role']) ? $auth['role'] : '';
        $isOwner = (string) $order->customer_uid === (string) $auth['uid'] &&
            (in_array($role, ['customer', 'subscriber', 'farm_operator'], true) ||
                !empty($auth['local_dev']));

        // Opening a submitted order chat assigns its future approval to this
        // operator. The customer and the eventual approver remain the only
        // participants, even when several operators can view pending orders.
        $localAdminViewer = !empty($auth['local_dev']) &&
            $request->query('viewer') === 'admin';
        $localBranchManagerViewer = !empty($auth['local_dev']) &&
            $request->query('viewer') === 'branch_manager';
        $canClaimConversation = !$localAdminViewer && !$localBranchManagerViewer &&
            $order->status === 'submitted' && !$isOwner &&
            (in_array($role, ['farm_operator', 'subscriber'], true) ||
                !empty($auth['local_dev']));
        if ($canClaimConversation && empty($order->approved_by_uid)) {
            DB::transaction(function () use ($orderId, $auth) {
                $lockedOrder = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->lockForUpdate()
                    ->first();
                if ($lockedOrder && $lockedOrder->status === 'submitted' &&
                    empty($lockedOrder->approved_by_uid)) {
                    $name = trim((string) (isset($auth['name']) ? $auth['name'] : ''));
                    DB::table('botkeeping_orders')
                        ->where('firestore_order_id', $orderId)
                        ->update([
                            'approved_by_uid' => $auth['uid'],
                            'approved_by_name' => $name !== '' ? substr($name, 0, 255) : 'Farm operator',
                            'updated_at' => date('Y-m-d H:i:s'),
                        ]);
                    if (Schema::hasTable('botkeeping_order_messages')) {
                        DB::table('botkeeping_order_messages')
                            ->where('order_id', $orderId)
                            ->whereNull('recipient_uid')
                            ->update([
                                'recipient_uid' => $auth['uid'],
                                'updated_at' => date('Y-m-d H:i:s'),
                            ]);
                    }
                }
            });
            $order = DB::table('botkeeping_orders')
                ->where('firestore_order_id', $orderId)
                ->first();
        }

        $isApprover = !empty($order->approved_by_uid) &&
            (string) $order->approved_by_uid === (string) $auth['uid'] &&
            (in_array($role, ['farm_operator', 'subscriber'], true) ||
                !empty($auth['local_dev']));
        $isHistoricalStaffParticipant = false;
        if (in_array($role, ['farm_operator', 'subscriber'], true) &&
            Schema::hasTable('botkeeping_order_messages')) {
            $isHistoricalStaffParticipant = DB::table('botkeeping_order_messages')
                ->where('order_id', $orderId)
                ->where(function ($messages) use ($auth) {
                    $messages->where('sender_uid', $auth['uid'])
                        ->orWhere('recipient_uid', $auth['uid']);
                })
                ->count() > 0;
        }
        $adminVisibleStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received', 'out_for_delivery', 'delivered',
        ];
        $isAdminViewer = ($role === 'admin' || $localAdminViewer) &&
            in_array($order->status, $adminVisibleStatuses, true);
        $isBranchManagerViewer = ($role === 'branch_manager' || $localBranchManagerViewer) &&
            in_array($order->status, $adminVisibleStatuses, true);
        $isSupervisor = $isAdminViewer || $isBranchManagerViewer;
        if (!$isOwner && !$isApprover && !$isHistoricalStaffParticipant && !$isSupervisor) {
            return ['response' => $this->json(['message' => 'This order conversation is not available to your account.'], 403)];
        }
        return [
            'auth' => $auth,
            'order' => $order,
            'admin_viewer' => $isAdminViewer,
            'read_only_viewer' => $isSupervisor,
            'supervisor_role' => $isAdminViewer ? 'admin' : ($isBranchManagerViewer ? 'branch_manager' : null),
        ];
    }

    /** Return compact pending-order data for staff alert polling. */
    public function pendingOrders(Request $request)
    {
        $auth = $this->firebaseAdmin($request, [
            'admin', 'subscriber', 'farm_operator', 'branch_manager',
        ]);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message']) ? $auth['message'] : 'Sign in to view pending orders.',
            ], $status);
        }

        if (!Schema::hasTable('botkeeping_orders')) {
            return $this->json(['data' => []]);
        }
        $orders = DB::table('botkeeping_orders')
            ->where('status', 'submitted')
            ->orderBy('ordered_at', 'asc')
            ->get(['firestore_order_id', 'order_number']);
        $data = [];
        foreach ($orders as $order) {
            $data[] = [
                'id' => (string) $order->firestore_order_id,
                'orderNumber' => (int) $order->order_number,
                'status' => 'submitted',
            ];
        }
        return $this->json(['data' => $data]);
    }

    public function overrideOrderPrice(Request $request, $orderId)
    {
        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items') ||
            !Schema::hasColumn('botkeeping_orders', 'price_override') ||
            !Schema::hasColumn('botkeeping_order_items', 'base_unit_price') ||
            !Schema::hasColumn('botkeeping_order_items', 'base_line_total') ||
            !Schema::hasColumn('botkeeping_order_items', 'base_quantity')) {
            return $this->json([
                'message' => 'Order item overrides are not configured. Run the latest Botkeeping migrations.',
            ], 409);
        }

        $auth = $this->firebaseAdmin($request, [
            'admin',
            'branch_manager',
            'farm_operator',
            'subscriber',
        ]);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.',
            ], $status);
        }

        $validator = Validator::make($request->all(), [
            'override_total' => 'sometimes|numeric|min:0|max:9999999999.99',
            'clear_override' => 'sometimes|boolean',
            'item_quantities' => 'sometimes|array',
            'item_quantities.*' => 'required|integer|min:1|max:4294967295',
            'remove_item_ids' => 'sometimes|array',
            'remove_item_ids.*' => 'required|integer|min:1',
            'added_items' => 'sometimes|array|max:50',
            'added_items.*.product_id' => 'required|integer|min:1',
            // Flutter omits variant_id for non-variant items. Laravel 5.2 does
            // not support the later nullable rule, so keep this optional.
            'added_items.*.variant_id' => 'sometimes|integer|min:1',
            'added_items.*.quantity' => 'required|integer|min:1|max:4294967295',
            'override_status' => 'sometimes|in:submitted,approved,item_photo_sent,payment_submitted,payment_received,delivery_fee_requested,delivery_payment_submitted,delivery_payment_received,out_for_delivery,delivered,rejected,cancelled',
            'customer_name' => 'sometimes|required|string|max:255',
            'customer_email' => 'sometimes|max:255',
            'customer_phone' => 'sometimes|string|max:32',
            'fulfillment' => 'sometimes|in:delivery,pickup',
            'payment_method' => 'sometimes|in:cash,gcash',
            'delivery_address' => 'sometimes|string|max:5000',
            'customer_note' => 'sometimes|string|max:5000',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'Enter valid item quantities and an optional order total.',
                'errors' => $validator->errors(),
            ], 422);
        }
        $email = trim((string) $request->input('customer_email', ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['message' => 'Enter a valid customer email address.'], 422);
        }
        $clearOverride = filter_var(
            $request->input('clear_override', false),
            FILTER_VALIDATE_BOOLEAN
        );
        $hasTotalOverride = $request->has('override_total');
        $itemQuantities = $request->input('item_quantities', []);
        $removeItemIds = array_values(array_unique(array_map('intval', (array) $request->input('remove_item_ids', []))));
        $addedItems = $request->input('added_items', []);
        $overrideStatus = trim((string) $request->input('override_status', ''));
        $hasOrderDetailChanges = $request->has('customer_name') || $request->has('customer_email') ||
            $request->has('customer_phone') || $request->has('fulfillment') ||
            $request->has('payment_method') || $request->has('delivery_address') ||
            $request->has('customer_note') || $overrideStatus !== '';
        $hasItemChanges = !empty($itemQuantities) || !empty($removeItemIds) || !empty($addedItems);
        $hasPricingChanges = $hasTotalOverride || $clearOverride || $hasItemChanges;
        if (($clearOverride && $hasTotalOverride) ||
            (!$clearOverride && !$hasTotalOverride && !$hasItemChanges && !$hasOrderDetailChanges)) {
            return $this->json([
                'message' => 'Change an order detail, item quantity, total, or status before saving.',
            ], 422);
        }

        $role = isset($auth['role']) ? $auth['role'] : '';
        if ($role === 'subscriber' && $overrideStatus !== '') {
            return $this->json([
                'message' => 'Subscribers can change order details, but use the order workflow actions to advance its status.',
            ], 403);
        }
        if ($hasOrderDetailChanges && !in_array($role, [
            'admin', 'branch_manager', 'farm_operator', 'subscriber', 'local_dev',
        ], true)) {
            return $this->json([
                'message' => 'This account cannot override the full order details and status.',
            ], 403);
        }
        $isLocalDevelopment = !empty($auth['local_dev']);
        $allowedStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received', 'out_for_delivery',
        ];
        $subscriberEditableStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received', 'out_for_delivery',
        ];
        try {
            $result = DB::transaction(function () use (
                $request,
                $orderId,
                $clearOverride,
                $hasTotalOverride,
                $itemQuantities,
                $removeItemIds,
                $addedItems,
                $overrideStatus,
                $hasOrderDetailChanges,
                $role,
                $isLocalDevelopment,
                $allowedStatuses,
                $subscriberEditableStatuses,
                $hasPricingChanges,
                $hasItemChanges,
                $auth,
            ) {
                $order = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                if (isset($order->order_source) &&
                    $order->order_source === 'walk_in' &&
                    in_array($role, ['farm_operator', 'subscriber'], true)) {
                    throw new \RuntimeException('Administrators and branch managers can override walk-in order totals.');
                }
                if ($role === 'subscriber' && !$isLocalDevelopment) {
                    if (($hasPricingChanges || $hasOrderDetailChanges) &&
                        !in_array($order->status, $subscriberEditableStatuses, true)) {
                        throw new \RuntimeException('Subscribers can override pending and ongoing orders only.');
                    }
                } elseif ($role === 'farm_operator' && !$isLocalDevelopment) {
                    if ($hasPricingChanges &&
                        !in_array($order->status, ['submitted', 'approved', 'item_photo_sent'], true)) {
                        throw new \RuntimeException('The farm operator can change the total while the order is pending or ongoing, before payment is submitted.');
                    }
                } elseif ($hasPricingChanges &&
                    !in_array($order->status, $allowedStatuses, true)) {
                    throw new \RuntimeException('The order total can no longer be changed after payment begins.');
                }

                $flowDetailsChanged =
                    ($request->input('fulfillment') !== null &&
                        $request->input('fulfillment') !== $order->fulfillment) ||
                    ($request->input('payment_method') !== null &&
                        $request->input('payment_method') !== $order->payment_method);

                if ($request->input('fulfillment') === 'delivery' &&
                    $request->input('payment_method', $order->payment_method) === 'cash') {
                    throw new \RuntimeException('Delivery orders require GCash payment.');
                }

                $changingItemIds = array_values(array_unique(array_merge(
                    array_map('intval', array_keys($itemQuantities)),
                    $removeItemIds
                )));
                if (!empty($changingItemIds)) {
                    $foundItemIds = array_map('intval', DB::table('botkeeping_order_items')
                        ->where('firestore_order_id', $orderId)
                        ->whereIn('id', $changingItemIds)
                        ->lockForUpdate()
                        ->pluck('id'));
                    if (count($foundItemIds) !== count($changingItemIds)) {
                        throw new \RuntimeException('An order item could not be found. Refresh the order and try again.');
                    }
                }

                if (!empty($itemQuantities)) {
                    $lockedItems = DB::table('botkeeping_order_items')
                        ->where('firestore_order_id', $orderId)
                        ->lockForUpdate()
                        ->get(['id', 'quantity', 'base_quantity']);
                    $itemsById = [];
                    foreach ($lockedItems as $item) {
                        $itemsById[(string) $item->id] = $item;
                    }
                    foreach ($itemQuantities as $itemId => $quantity) {
                        if (!ctype_digit((string) $itemId) || !isset($itemsById[(string) $itemId])) {
                            throw new \RuntimeException('One of the selected order items could not be found. Refresh the order and try again.');
                        }
                        $item = $itemsById[(string) $itemId];
                        $quantity = (int) $quantity;
                        DB::table('botkeeping_order_items')->where('id', $item->id)->update([
                            'base_quantity' => $item->base_quantity !== null
                                ? (int) $item->base_quantity
                                : (int) $item->quantity,
                            'quantity' => $quantity,
                        ]);
                    }
                }

                if (!empty($removeItemIds)) {
                    $remainingCount = DB::table('botkeeping_order_items')
                        ->where('firestore_order_id', $orderId)->count() - count($removeItemIds) + count($addedItems);
                    if ($remainingCount < 1) {
                        throw new \RuntimeException('An order must keep at least one item.');
                    }
                    DB::table('botkeeping_order_items')->where('firestore_order_id', $orderId)
                        ->whereIn('id', $removeItemIds)->delete();
                }

                foreach ($addedItems as $addedItem) {
                    $product = DB::table('products')
                        ->where('id', (int) $addedItem['product_id'])
                        ->where('inventory_status', 'Active')
                        ->first();
                    if (!$product) {
                        throw new \RuntimeException('One of the selected shop items is no longer active. Refresh the catalog and try again.');
                    }
                    $variant = null;
                    $variantId = !empty($addedItem['variant_id']) ? (int) $addedItem['variant_id'] : null;
                    if ($variantId !== null) {
                        if (!Schema::hasTable('product_variants') || !Schema::hasColumn('botkeeping_order_items', 'variant_id')) {
                            throw new \RuntimeException('Shop size variants are not available for this order yet.');
                        }
                        $variant = DB::table('product_variants')
                            ->where('id', $variantId)->where('product_id', (int) $product->id)
                            ->lockForUpdate()->first();
                        if (!$variant) {
                            throw new \RuntimeException('The selected size variant no longer belongs to that product. Refresh the catalog and try again.');
                        }
                    } elseif (Schema::hasColumn('products', 'has_variants') && (bool) $product->has_variants) {
                        throw new \RuntimeException('Choose a size variant for ' . $product->name . '.');
                    }

                    $quantity = (int) $addedItem['quantity'];
                    $unitPrice = $variant && $variant->price_override !== null
                        ? (float) $variant->price_override
                        : (float) $product->price;
                    $productName = $product->name . ($variant ? ' - ' . $variant->variant_name : '');
                    $imageUrl = '';
                    if (Schema::hasTable('all_images')) {
                        $imageName = DB::table('all_images')->where('keys', 'prod_img')
                            ->where('foreign_id', $product->id)->orderBy('id', 'desc')->value('image_name');
                        if ($imageName) $imageUrl = url('uploads/images/' . $imageName);
                    }
                    $newItem = [
                        'botkeeping_order_id' => (int) $order->id,
                        'firestore_order_id' => $orderId,
                        'product_id' => (int) $product->id,
                        'product_name' => $productName,
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'line_total' => round($unitPrice * $quantity, 2),
                        'image_url' => $imageUrl,
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    if (Schema::hasColumn('botkeeping_order_items', 'variant_id')) $newItem['variant_id'] = $variantId;
                    if (Schema::hasColumn('botkeeping_order_items', 'base_unit_price')) $newItem['base_unit_price'] = $unitPrice;
                    if (Schema::hasColumn('botkeeping_order_items', 'base_line_total')) $newItem['base_line_total'] = round($unitPrice * $quantity, 2);
                    if (Schema::hasColumn('botkeeping_order_items', 'base_quantity')) $newItem['base_quantity'] = $quantity;
                    DB::table('botkeeping_order_items')->insert($newItem);
                }

                if ($hasTotalOverride) {
                    $priceOverride = round((float) $request->input('override_total'), 2);
                } elseif ($clearOverride) {
                    $priceOverride = null;
                } else {
                    $priceOverride = isset($order->price_override) && $order->price_override !== null
                        ? (float) $order->price_override
                        : null;
                }

                $baseTotal = $this->applyOrderItemPriceOverride($orderId, $priceOverride);
                $total = $priceOverride === null ? round($baseTotal, 2) : $priceOverride;

                $now = date('Y-m-d H:i:s');
                $updates = ['updated_at' => $now];
                if ($hasPricingChanges) {
                    $updates['total'] = $total;
                    $updates['price_override'] = $priceOverride;
                }
                foreach ([
                    'customer_name' => 'customer_name', 'customer_email' => 'customer_email',
                    'customer_phone' => 'customer_phone', 'fulfillment' => 'fulfillment',
                    'payment_method' => 'payment_method', 'delivery_address' => 'delivery_address',
                    'customer_note' => 'customer_note',
                ] as $input => $column) {
                    if (array_key_exists($input, $request->all())) {
                        $updates[$column] = $request->input($input);
                    }
                }
                $paymentWorkflowRestarted =
                    ($hasPricingChanges && in_array($order->status, [
                        'item_photo_sent', 'payment_submitted', 'payment_received',
                        'delivery_fee_requested', 'delivery_payment_submitted',
                        'delivery_payment_received', 'out_for_delivery',
                    ], true)) ||
                    $flowDetailsChanged;
                if ($paymentWorkflowRestarted && $overrideStatus !== '') {
                    throw new \RuntimeException('Save the item or payment detail changes first. Then continue the order through its payment steps.');
                }
                if ($paymentWorkflowRestarted) {
                    // Item, price, fulfillment, or payment changes invalidate proofs
                    // collected for the previous workflow. Restart at approval so the
                    // customer can complete the correct payment steps again.
                    $updates['status'] = 'approved';
                    $updates['payment_proof_url'] = null;
                    $updates['payment_submitted_at'] = null;
                    $updates['payment_received_at'] = null;
                    $updates['delivery_fee_amount'] = null;
                    $updates['delivery_quote_url'] = null;
                    $updates['delivery_payment_proof_url'] = null;
                    $updates['delivery_payment_submitted_at'] = null;
                    $updates['delivery_payment_received_at'] = null;
                    $updates['out_for_delivery_at'] = null;
                    $updates['delivered_at'] = null;
                    if (Schema::hasColumn('botkeeping_orders', 'item_photo_url')) {
                        $updates['item_photo_url'] = null;
                    }
                }
                if ($overrideStatus !== '' && $overrideStatus !== $order->status) {
                    $updates['status'] = $overrideStatus;
                    if ($overrideStatus === 'payment_submitted') $updates['payment_submitted_at'] = $now;
                    if ($overrideStatus === 'payment_received') $updates['payment_received_at'] = $now;
                    if ($overrideStatus === 'delivery_payment_submitted') $updates['delivery_payment_submitted_at'] = $now;
                    if ($overrideStatus === 'delivery_payment_received') $updates['delivery_payment_received_at'] = $now;
                    if ($overrideStatus === 'out_for_delivery') $updates['out_for_delivery_at'] = $now;
                    if ($overrideStatus === 'delivered') $updates['delivered_at'] = $now;
                    if ($overrideStatus === 'cancelled') $updates['cancelled_at'] = $now;
                    if (in_array($overrideStatus, ['cancelled', 'rejected', 'submitted'], true)) {
                        (new \App\Services\OrderInventoryReservationService())->release($orderId);
                    } elseif (in_array($overrideStatus, [
                        'approved', 'item_photo_sent', 'payment_submitted', 'payment_received',
                        'delivery_fee_requested', 'delivery_payment_submitted',
                        'delivery_payment_received', 'out_for_delivery', 'delivered',
                    ], true)) {
                        $reservationService = new \App\Services\OrderInventoryReservationService();
                        $reservationService->reserve($orderId);
                        if ($overrideStatus === 'delivered') $reservationService->finalize($orderId);
                    }
                }
                DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->update($updates);
                if (isset($updates['status']) && $updates['status'] !== $order->status) {
                    (new \App\Services\OrderConversationService())->recordStatusTransition(
                        $orderId,
                        isset($order->order_source) ? $order->order_source : 'online',
                        $order->status,
                        $updates['status'],
                        $order->customer_uid,
                        isset($order->approved_by_uid) ? $order->approved_by_uid : null,
                        $auth['uid']
                    );
                }

                $effectiveStatus = isset($updates['status']) ? $updates['status'] : $order->status;
                if ($hasItemChanges && in_array($effectiveStatus, [
                    'approved', 'item_photo_sent', 'payment_submitted', 'payment_received',
                    'delivery_fee_requested', 'delivery_payment_submitted',
                    'delivery_payment_received', 'out_for_delivery',
                ], true)) {
                    (new \App\Services\OrderInventoryReservationService())->reserve($orderId);
                } elseif ($hasItemChanges && $effectiveStatus === 'submitted') {
                    $reservationService = new \App\Services\OrderInventoryReservationService();
                    $reservationService->reserve($orderId);
                    $reservationService->release($orderId);
                }

                return [
                    'base_total' => round($baseTotal, 2),
                    'total' => $total,
                    'price_override' => $priceOverride,
                    'status' => isset($updates['status']) ? $updates['status'] : $order->status,
                ];
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }

        return $this->json([
            'message' => 'Order total updated.',
            'data' => $result,
        ]);
    }

    private function applyOrderItemPriceOverride($orderId, $overrideTotal)
    {
        $items = DB::table('botkeeping_order_items')
            ->where('firestore_order_id', $orderId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'quantity', 'base_quantity', 'unit_price', 'line_total', 'base_unit_price', 'base_line_total']);
        $baseTotal = 0.0;
        foreach ($items as $item) {
            $baseUnitPrice = $item->base_unit_price !== null
                ? (float) $item->base_unit_price
                : (float) $item->unit_price;
            $baseTotal += (int) $item->quantity * $baseUnitPrice;
        }

        if ($overrideTotal === null) {
            foreach ($items as $item) {
                $baseUnitPrice = $item->base_unit_price !== null
                    ? (float) $item->base_unit_price
                    : (float) $item->unit_price;
                $baseQuantity = $item->base_quantity !== null
                    ? (int) $item->base_quantity
                    : (int) $item->quantity;
                DB::table('botkeeping_order_items')->where('id', $item->id)->update([
                    'base_unit_price' => $baseUnitPrice,
                    'base_line_total' => $item->base_line_total !== null
                        ? $item->base_line_total
                        : round($baseQuantity * $baseUnitPrice, 2),
                    'unit_price' => $baseUnitPrice,
                    'line_total' => round((int) $item->quantity * $baseUnitPrice, 2),
                ]);
            }
            return round($baseTotal, 2);
        }

        $baseCents = (int) round($baseTotal * 100);
        $weightsTotal = $baseCents;
        if ($weightsTotal <= 0) {
            foreach ($items as $item) {
                $weightsTotal += max(1, (int) $item->quantity);
            }
        }
        $targetCents = (int) round((float) $overrideTotal * 100);
        $remainingCents = $targetCents;
        foreach ($items as $index => $item) {
            $baseUnitPrice = $item->base_unit_price !== null
                ? (float) $item->base_unit_price
                : (float) $item->unit_price;
            $baseQuantity = $item->base_quantity !== null
                ? (int) $item->base_quantity
                : (int) $item->quantity;
            $baseLine = (int) $item->quantity * $baseUnitPrice;
            $weight = $baseCents > 0
                ? (int) round($baseLine * 100)
                : max(1, (int) $item->quantity);
            $lineCents = $index === count($items) - 1
                ? $remainingCents
                : (int) round($targetCents * $weight / $weightsTotal);
            $remainingCents -= $lineCents;
            $quantity = max(1, (int) $item->quantity);
            DB::table('botkeeping_order_items')->where('id', $item->id)->update([
                'base_quantity' => $baseQuantity,
                'base_unit_price' => $baseUnitPrice,
                'base_line_total' => $item->base_line_total !== null
                    ? $item->base_line_total
                    : round($baseQuantity * $baseUnitPrice, 2),
                'unit_price' => round(($lineCents / 100) / $quantity, 2),
                'line_total' => $lineCents / 100,
            ]);
        }

        return round($baseTotal, 2);
    }

    /** Allow administrators to remove stale orders from the app's completed list. */
    public function deleteCompletedOrder(Request $request, $orderId)
    {
        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items')) {
            return $this->json([
                'message' => 'The Botkeeping app order migration has not been applied yet.',
            ], 409);
        }

        $auth = $this->firebaseAdmin($request, ['admin']);
        $isLocalDevelopment = !empty($auth['local_dev']);
        if ($auth['status'] !== 200 ||
            (!$isLocalDevelopment && $auth['role'] !== 'admin')) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message'])
                    ? $auth['message']
                    : 'Only an administrator can delete completed orders.',
            ], $status);
        }

        $completedStatuses = ['delivered', 'rejected', 'cancelled'];
        try {
            $orderNumber = DB::transaction(function () use ($orderId, $completedStatuses) {
                $order = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    throw new \RuntimeException('ORDER_NOT_FOUND');
                }
                if (!in_array($order->status, $completedStatuses, true)) {
                    throw new \RuntimeException('ORDER_NOT_COMPLETED');
                }

                DB::table('botkeeping_order_items')
                    ->where('firestore_order_id', $orderId)
                    ->delete();
                DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->delete();

                return (int) $order->order_number;
            });
        } catch (\RuntimeException $error) {
            if ($error->getMessage() === 'ORDER_NOT_FOUND') {
                return $this->json(['message' => 'Completed order not found in Botkeeping.'], 404);
            }
            if ($error->getMessage() === 'ORDER_NOT_COMPLETED') {
                return $this->json([
                    'message' => 'Only delivered, rejected, or cancelled orders can be deleted.',
                ], 409);
            }
            throw $error;
        }

        // Keep inventory_order_deductions so deleting a historical order does
        // not silently add its stock back into inventory.
        File::deleteDirectory(storage_path('app/order-media/' . $orderId));

        return $this->json([
            'message' => 'Completed order #' . $orderNumber . ' was deleted. Its stock ledger entries were kept.',
        ]);
    }

    public function syncOrderStatus(Request $request, $orderId)
    {
        if (!Schema::hasTable('botkeeping_orders')) {
            return $this->json([
                'message' => 'The Botkeeping app order migration has not been applied yet.',
            ], 409);
        }

        $statuses = [
            'approved',
            'rejected',
            'item_photo_sent',
            'payment_submitted',
            'payment_received',
            'delivery_fee_requested',
            'delivery_payment_submitted',
            'delivery_payment_received',
            'out_for_delivery',
            'cancelled',
        ];
        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:' . implode(',', $statuses),
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'The order status is invalid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $auth = $this->firebaseAdmin($request, [
            'customer',
            'subscriber',
            'farm_operator',
            'branch_manager',
            'admin',
        ]);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.',
            ], $status);
        }
        if (empty($auth['uid'])) {
            return $this->json(['message' => 'Sign in again before syncing this order.'], 401);
        }

        $orderStatus = $request->input('status');
        $role = isset($auth['role']) ? $auth['role'] : '';
        $roleCanSetStatus = [
            'customer' => ['payment_submitted', 'delivery_payment_submitted'],
            'subscriber' => ['payment_submitted', 'delivery_payment_submitted', 'approved', 'rejected', 'item_photo_sent', 'payment_received', 'delivery_fee_requested', 'delivery_payment_received', 'out_for_delivery'],
            'farm_operator' => ['payment_submitted', 'delivery_payment_submitted', 'approved', 'rejected', 'item_photo_sent', 'payment_received', 'delivery_fee_requested', 'delivery_payment_received', 'out_for_delivery'],
            'branch_manager' => ['cancelled', 'payment_received', 'delivery_payment_received'],
            'admin' => ['payment_received', 'delivery_payment_received', 'out_for_delivery'],
        ];
        if (empty($auth['local_dev']) && (!isset($roleCanSetStatus[$role]) ||
            !in_array($orderStatus, $roleCanSetStatus[$role], true))) {
            return $this->json(['message' => 'This account cannot change that order status.'], 403);
        }
        $order = DB::table('botkeeping_orders')
            ->where('firestore_order_id', $orderId)
            ->first();
        if (!$order) {
            return $this->json([
                'message' => 'This order is not in Botkeeping yet. Retry order sync before changing its status.',
            ], 404);
        }
        $isWalkInOrder = isset($order->order_source) && $order->order_source === 'walk_in';
        $adminPaymentConfirmation = in_array($orderStatus, ['payment_received', 'delivery_payment_received'], true);
        if ($role === 'admin' && !$isWalkInOrder && !$adminPaymentConfirmation) {
            return $this->json(['message' => 'Administrators can complete payment steps for walk-in sales only.'], 403);
        }
        $isOrderOwner = (string) $order->customer_uid === (string) $auth['uid'];
        $isBuyerStatus = in_array($orderStatus, ['payment_submitted', 'delivery_payment_submitted'], true);
        if (($role === 'customer' && !$isOrderOwner) ||
            (in_array($role, ['subscriber', 'farm_operator'], true) &&
                $isBuyerStatus && !$isOrderOwner &&
                !($role === 'subscriber' && $orderStatus === 'delivery_payment_submitted'))) {
            return $this->json(['message' => 'This order belongs to another customer.'], 403);
        }
        if (strtolower((string) $order->payment_method) === 'cash' &&
            in_array($orderStatus, ['payment_submitted', 'payment_received'], true) &&
            (!isset($order->order_source) || $order->order_source !== 'walk_in')) {
            return $this->json(['message' => 'Cash on pickup orders skip GCash payment confirmation.'], 422);
        }
        if ($orderStatus === 'payment_submitted' && !$isWalkInOrder) {
            if ($order->status !== 'item_photo_sent') {
                return $this->json(['message' => 'Wait for the farm operator to send the item photo before submitting payment.'], 409);
            }
            if (empty($order->payment_proof_url)) {
                return $this->json(['message' => 'Upload the payment proof before submitting payment.'], 409);
            }
        }
        if ($orderStatus === 'payment_received') {
            if ($isWalkInOrder && ($order->status !== 'approved' || empty($order->payment_proof_url))) {
                return $this->json(['message' => 'The walk-in payment proof is not ready for confirmation.'], 409);
            }
            if (!$isWalkInOrder && ($order->status !== 'payment_submitted' || empty($order->payment_proof_url))) {
                return $this->json(['message' => 'The customer payment proof is not ready for confirmation.'], 409);
            }
        }
        if (in_array($orderStatus, [
            'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received',
        ], true) && strtolower((string) $order->fulfillment) !== 'delivery') {
            return $this->json(['message' => 'Delivery-fee payment steps are only valid for delivery orders.'], 422);
        }
        if (empty($auth['local_dev'])) {
            if ($orderStatus === 'delivery_fee_requested' && $order->status !== 'payment_received') {
                return $this->json(['message' => 'Confirm the item payment before requesting the delivery fee.'], 409);
            }
            if ($orderStatus === 'delivery_fee_requested' && empty($order->delivery_quote_url)) {
                return $this->json(['message' => 'Upload the Maxim delivery quote screenshot before requesting payment.'], 409);
            }
            if ($orderStatus === 'delivery_payment_submitted' && $order->status !== 'delivery_fee_requested') {
                return $this->json(['message' => 'The delivery fee is not awaiting payment.'], 409);
            }
            if ($orderStatus === 'delivery_payment_submitted' && empty($order->delivery_payment_proof_url)) {
                return $this->json(['message' => 'Upload the delivery payment proof before submitting it.'], 409);
            }
            if ($orderStatus === 'delivery_payment_received' &&
                ($order->status !== 'delivery_payment_submitted' || empty($order->delivery_payment_proof_url))) {
                return $this->json(['message' => 'The Maxim delivery payment proof has not been submitted.'], 409);
            }
            if ($orderStatus === 'out_for_delivery') {
                $isWalkIn = isset($order->order_source) && $order->order_source === 'walk_in';
                $isCashPickup = $order->fulfillment === 'pickup' && $order->payment_method === 'cash';
                $readyStatus = $order->fulfillment === 'delivery'
                    ? 'delivery_payment_received'
                    : ($isCashPickup && !$isWalkIn ? 'item_photo_sent' : 'payment_received');
                if ($order->status !== $readyStatus) {
                    return $this->json(['message' => 'Complete the required payment steps before marking this order ready.'], 409);
                }
            }
        }
        if ($orderStatus === 'delivery_fee_requested') {
            $feeValidator = Validator::make($request->all(), [
                'delivery_fee_amount' => 'required|numeric|min:0',
            ]);
            if ($feeValidator->fails()) {
                return $this->json(['message' => 'Enter a valid Maxim delivery fee amount.'], 422);
            }
        }

        $updates = ['status' => $orderStatus, 'updated_at' => date('Y-m-d H:i:s')];
        if (in_array($role, ['farm_operator', 'subscriber'], true)) {
            $updates['operator_name'] = trim((string) $request->input('operator_name', isset($auth['name']) ? $auth['name'] : ''));
        }
        if ($request->has('operator_note')) $updates['operator_note'] = trim((string) $request->input('operator_note'));
        if ($orderStatus === 'payment_submitted') $updates['payment_submitted_at'] = date('Y-m-d H:i:s');
        if ($orderStatus === 'payment_received') $updates['payment_received_at'] = date('Y-m-d H:i:s');
        if ($orderStatus === 'delivery_fee_requested') $updates['delivery_fee_amount'] = round((float) $request->input('delivery_fee_amount'), 2);
        if ($orderStatus === 'delivery_payment_submitted') $updates['delivery_payment_submitted_at'] = date('Y-m-d H:i:s');
        if ($orderStatus === 'delivery_payment_received') $updates['delivery_payment_received_at'] = date('Y-m-d H:i:s');
        if ($orderStatus === 'out_for_delivery') $updates['out_for_delivery_at'] = date('Y-m-d H:i:s');
        if ($orderStatus === 'cancelled') {
            $updates['cancelled_at'] = date('Y-m-d H:i:s');
            $updates['cancelled_by'] = $auth['uid'];
            $updates['cancellation_note'] = trim((string) $request->input('cancellation_note', ''));
        }
        try {
            DB::transaction(function () use ($orderId, $orderStatus, $updates, $auth, $role) {
                $lockedOrder = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)->lockForUpdate()->first();
                if (!$lockedOrder) {
                    throw new \RuntimeException('This order no longer exists.');
                }
                if ($orderStatus === 'approved' &&
                    Schema::hasColumn('botkeeping_orders', 'approved_by_uid') &&
                    !empty($lockedOrder->approved_by_uid) &&
                    (string) $lockedOrder->approved_by_uid !== (string) $auth['uid']) {
                    throw new \RuntimeException('This order conversation is assigned to another operator. Ask them to approve or release the order first.');
                }
                $orderUpdates = $updates;
                if ($orderStatus === 'approved' &&
                    in_array($role, ['farm_operator', 'subscriber'], true) &&
                    empty($lockedOrder->approved_by_uid) &&
                    Schema::hasColumn('botkeeping_orders', 'approved_by_uid')) {
                    $orderUpdates['approved_by_uid'] = $auth['uid'];
                    if (Schema::hasColumn('botkeeping_orders', 'approved_by_name')) {
                        $orderUpdates['approved_by_name'] = trim((string) (isset($auth['name']) ? $auth['name'] : 'Farm operator'));
                    }
                }
                if ($orderStatus === 'approved' &&
                    Schema::hasColumn('botkeeping_orders', 'approved_by_uid') &&
                    Schema::hasTable('botkeeping_order_messages')) {
                    $approverUid = !empty($lockedOrder->approved_by_uid)
                        ? $lockedOrder->approved_by_uid
                        : $auth['uid'];
                    DB::table('botkeeping_order_messages')
                        ->where('order_id', $orderId)
                        ->whereNull('recipient_uid')
                        ->update(['recipient_uid' => $approverUid, 'updated_at' => date('Y-m-d H:i:s')]);
                }
                $reservations = new \App\Services\OrderInventoryReservationService();
                if (in_array($orderStatus, ['rejected', 'cancelled'], true)) {
                    $reservations->release($orderId);
                } elseif (in_array($orderStatus, [
                    'approved', 'item_photo_sent', 'payment_submitted', 'payment_received',
                    'delivery_fee_requested', 'delivery_payment_submitted',
                    'delivery_payment_received', 'out_for_delivery',
                ], true)) {
                    $reservations->reserve($orderId);
                }
                DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->update($orderUpdates);
                if ((string) $lockedOrder->status !== (string) $orderStatus) {
                    $approverUid = isset($orderUpdates['approved_by_uid'])
                        ? $orderUpdates['approved_by_uid']
                        : (isset($lockedOrder->approved_by_uid) ? $lockedOrder->approved_by_uid : null);
                    (new \App\Services\OrderConversationService())->recordStatusTransition(
                        $orderId,
                        isset($lockedOrder->order_source) ? $lockedOrder->order_source : 'online',
                        $lockedOrder->status,
                        $orderStatus,
                        $lockedOrder->customer_uid,
                        $approverUid,
                        $auth['uid']
                    );
                }
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }

        return $this->json(['message' => 'Order updated in Botkeeping.']);
    }

    public function deductDeliveredOrder(Request $request, $orderId)
    {
        if (!Schema::hasTable('inventory_order_deductions') ||
            !Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items')) {
            return $this->json([
                'message' => 'The Botkeeping order and stock migrations have not been applied yet.',
            ], 409);
        }

        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber', 'farm_operator', 'admin']);
        if ($auth['status'] !== 200 || empty($auth['uid'])) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Sign in again to confirm delivery.'], $status);
        }

        $order = DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->first();
        $adminWalkInOrder = $order &&
            $auth['role'] === 'admin' &&
            isset($order->order_source) &&
            $order->order_source === 'walk_in';
        $subscriberManagedOrder = $order && $auth['role'] === 'subscriber';
        if (!$order || (empty($auth['local_dev']) &&
            (string) $order->customer_uid !== (string) $auth['uid'] &&
            !$adminWalkInOrder && !$subscriberManagedOrder)) {
            return $this->json(['message' => 'This order is not available to this account.'], 404);
        }
        if (!in_array($order->status, ['out_for_delivery', 'delivered'], true)) {
            return $this->json(['message' => 'Only an order out for delivery can be confirmed.'], 409);
        }
        if ($adminWalkInOrder && empty($order->payment_proof_url)) {
            return $this->json(['message' => 'Add walk-in payment proof before completing this sale.'], 409);
        }

        if (!DB::table('botkeeping_order_items')->where('firestore_order_id', $orderId)->exists()) {
            return $this->json(['message' => 'The Botkeeping order has no saved items.'], 422);
        }

        try {
            DB::transaction(function () use ($orderId, $auth) {
                $order = DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->lockForUpdate()->first();
                if (!$order || !in_array($order->status, ['out_for_delivery', 'delivered'], true)) {
                    throw new \RuntimeException('The order is no longer awaiting delivery confirmation.');
                }
                (new \App\Services\OrderInventoryReservationService())->finalize($orderId);
                if ($order->status !== 'delivered') {
                    $now = date('Y-m-d H:i:s');
                    DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->update([
                        'status' => 'delivered', 'delivered_at' => $now, 'updated_at' => $now,
                    ]);
                    (new \App\Services\OrderConversationService())->recordStatusTransition(
                        $orderId,
                        isset($order->order_source) ? $order->order_source : 'online',
                        $order->status,
                        'delivered',
                        $order->customer_uid,
                        isset($order->approved_by_uid) ? $order->approved_by_uid : null,
                        $auth['uid']
                    );
                }
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }

        return $this->json(['message' => 'Delivery confirmed in Botkeeping and stock was deducted.']);
    }
    public function uploadOrderPhoto(Request $request, $orderId)
    {
        $kind = $request->input('kind');
        if (!in_array($kind, ['item', 'payment', 'delivery_quote', 'delivery_payment'], true)) {
            return $this->json(['message' => 'Choose a valid order photo type.'], 422);
        }

        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber', 'farm_operator', 'admin']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }
        if (empty($auth['uid'])) {
            return $this->json(['message' => 'Sign in again before uploading an order photo.'], 401);
        }
        $uid = $auth['uid'];

        $order = DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->first();
        if (!$order) {
            return $this->json(['message' => 'Order not found in Botkeeping.'], 404);
        }
        $isOrderOwner = (string) $order->customer_uid === (string) $uid;
        $isCustomer = in_array($auth['role'], ['customer', 'subscriber', 'farm_operator'], true) && $isOrderOwner;
        $canRecordWalkInProof = isset($order->order_source) &&
            $order->order_source === 'walk_in' &&
            $order->status === 'approved' &&
            in_array($auth['role'], ['admin', 'farm_operator', 'subscriber'], true);
        $canUpload = !empty($auth['local_dev']) || ($kind === 'item'
            ? (in_array($auth['role'], ['farm_operator', 'subscriber'], true) &&
                in_array($order->status, ['approved', 'item_photo_sent'], true))
            : ($kind === 'payment'
                ? ($canRecordWalkInProof || ($isCustomer && (
                    $order->status === 'item_photo_sent' ||
                    (isset($order->order_source) && $order->order_source === 'walk_in' &&
                        $auth['role'] === 'farm_operator' && $order->status === 'approved')
                )))
                : ($kind === 'delivery_quote'
                    ? (in_array($auth['role'], ['farm_operator', 'subscriber'], true) && $order->fulfillment === 'delivery' && $order->status === 'payment_received')
                    : (($isCustomer || $auth['role'] === 'subscriber') &&
                        $order->fulfillment === 'delivery' &&
                        $order->status === 'delivery_fee_requested'))));
        if (!$canUpload) {
            return $this->json(['message' => 'This order is not accepting that photo from your account yet.'], 403);
        }

        $photoRules = ['required', 'file'];
        if (in_array($kind, ['payment', 'delivery_payment'], true)) {
            $photoRules[] = 'max:2048';
        }
        $validator = Validator::make($request->all(), [
            'photo' => $photoRules,
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => in_array($kind, ['payment', 'delivery_payment'], true)
                    ? 'Payment proof must be 2 MB or smaller.'
                    : 'Choose a supported image file.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $photo = $request->file('photo');
        $mimeType = strtolower((string) $photo->getMimeType());
        if (strpos($mimeType, 'image/') !== 0 || $mimeType === 'image/svg+xml') {
            return $this->json(['message' => 'The selected file is not a supported photo.'], 422);
        }
        $extension = strtolower($photo->getClientOriginalExtension());
        if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
            $extension = strtolower((string) $photo->guessExtension());
            if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
                $extension = 'img';
            }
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

        $photoUrl = url('api/v1/orders/' . rawurlencode($orderId) . '/photo/' . rawurlencode($fileName));
        $photoColumn = [
            'item' => 'item_photo_url',
            'payment' => 'payment_proof_url',
            'delivery_quote' => 'delivery_quote_url',
            'delivery_payment' => 'delivery_payment_proof_url',
        ][$kind];
        DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->update([
            $photoColumn => $photoUrl,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->json([
            'photo_url' => $photoUrl,
            'message' => 'Order photo uploaded securely to Botkeeping.',
        ], 201);
    }

    public function showOrderPhoto(Request $request, $orderId, $fileName)
    {
        if (!preg_match('/^(item|payment|delivery_quote|delivery_payment)_[a-f0-9]{24}\.[a-z0-9]{1,10}$/', $fileName)) {
            return $this->json(['message' => 'Order photo not found.'], 404);
        }

        $auth = $this->firebaseAdmin($request, ['customer', 'subscriber', 'farm_operator', 'branch_manager', 'admin']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }
        if (empty($auth['uid'])) {
            return $this->json(['message' => 'Sign in again to view this order photo.'], 401);
        }
        $uid = $auth['uid'];

        $order = DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->first();
        if (!$order) {
            return $this->json(['message' => 'Order not found in Botkeeping.'], 404);
        }
        if (strpos($fileName, 'item_') === 0) {
            $photoUrl = $order->item_photo_url;
        } elseif (strpos($fileName, 'payment_') === 0) {
            $photoUrl = $order->payment_proof_url;
        } elseif (strpos($fileName, 'delivery_quote_') === 0) {
            $photoUrl = $order->delivery_quote_url;
        } else {
            $photoUrl = $order->delivery_payment_proof_url;
        }
        $isOwner = (string) $uid === (string) $order->customer_uid;
        $isOperator = in_array(
            $auth['role'],
            ['admin', 'farm_operator', 'branch_manager', 'subscriber'],
            true
        );
        if ((empty($auth['local_dev']) && !$isOwner && !$isOperator) ||
            basename((string) parse_url((string) $photoUrl, PHP_URL_PATH)) !== $fileName) {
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
        $auth = $this->firebaseAdmin($request, ['admin', 'branch_manager']);
        if ($auth['status'] === 200) {
            return null;
        }

        $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
        $fallback = $status === 401
            ? 'Sign in again to update inventory.'
            : ($status === 403 ? 'Administrator or branch manager access is required.' : 'Could not verify the app account.');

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

    /** Verify the caller's Firebase token and then read their role from Firestore. */
    private function firebaseAdmin(Request $request, array $allowedRoles = ['admin'])
    {
        $localAddresses = ['127.0.0.1', '::1', '::ffff:127.0.0.1'];
        $localDevelopmentRequest = config('services.inventory_api.allow_local_dev') &&
            in_array($request->ip(), $localAddresses, true);
        if ($localDevelopmentRequest) {
            // Resolve the UID for local order flows without requiring the
            // XAMPP host to make outbound Firebase requests. This path only
            // applies when local development is enabled on a loopback request.
            $uid = '';
            $name = '';
            $email = '';
            $emailVerified = false;
            if (preg_match('/^Bearer\s+(.+)$/i', (string) $request->header('Authorization'), $matches)) {
                $tokenParts = explode('.', $matches[1]);
                if (isset($tokenParts[1])) {
                    $payload = base64_decode(strtr($tokenParts[1], '-_', '+/'));
                    $claims = $payload === false ? null : json_decode($payload, true);
                    if (is_array($claims)) {
                        $uid = (string) ($claims['user_id'] ?? $claims['sub'] ?? '');
                        $name = (string) ($claims['name'] ?? $claims['email'] ?? '');
                        $email = (string) ($claims['email'] ?? '');
                        $emailVerified = !empty($claims['email_verified']);
                    }
                }
            }

            return [
                'status' => 200,
                'uid' => $uid,
                'role' => 'local_dev',
                'name' => $name,
                'email' => $email,
                'email_verified' => $emailVerified,
                'local_dev' => true,
            ];
        }

        if (!preg_match('/^Bearer\s+(.+)$/i', (string) $request->header('Authorization'), $matches)) {
            return ['status' => 401, 'message' => 'Sign in to the Smart Water app first.'];
        }

        $projectId = config('services.firebase.project_id');
        $apiKey = config('services.firebase.api_key');

        if (empty($projectId) || empty($apiKey)) {
            return [
                'status' => 503,
                'message' => 'Set FIREBASE_PROJECT_ID and FIREBASE_WEB_API_KEY in Botkeeping .env.',
            ];
        }

        $token = $matches[1];
        $account = $this->firebaseRequest(
            'https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode($apiKey),
            'POST',
            ['idToken' => $token]
        );
        $authError = isset($account['data']['error']['message'])
            ? $account['data']['error']['message']
            : '';
        if ($account['status'] === 401 ||
            ($account['status'] === 400 &&
                (strpos($authError, 'INVALID_ID_TOKEN') !== false ||
                    strpos($authError, 'USER_NOT_FOUND') !== false))) {
            return ['status' => 401, 'message' => 'Your Firebase sign-in token is invalid or expired.'];
        }
        if ($account['status'] !== 200) {
            $detail = isset($account['transport_error'])
                ? ': ' . $account['transport_error']
                : '';
            return [
                'status' => 503,
                'message' => 'Firebase token verification failed (HTTP ' . $account['status'] . '). Check the API key and server connection' . $detail,
            ];
        }
        $accountUser = isset($account['data']['users'][0]) ? $account['data']['users'][0] : [];
        $uid = isset($accountUser['localId'])
            ? $accountUser['localId']
            : '';
        if ($uid === '' || !empty($accountUser['disabled'])) {
            return ['status' => 401, 'message' => 'Firebase did not return a valid account for this sign-in token.'];
        }

        $profile = $this->firebaseRequest(
            'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) .
                '/databases/(default)/documents/users/' . rawurlencode($uid),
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

        $profileFields = isset($profile['data']['fields']) ? $profile['data']['fields'] : [];
        $role = isset($profileFields['role']['stringValue'])
            ? $profileFields['role']['stringValue']
            : '';
        $name = '';
        foreach (['name', 'display_name', 'full_name'] as $nameField) {
            if (isset($profileFields[$nameField]['stringValue']) &&
                trim($profileFields[$nameField]['stringValue']) !== '') {
                $name = trim($profileFields[$nameField]['stringValue']);
                break;
            }
        }
        if ($name === '' && !empty($accountUser['displayName'])) {
            $name = trim($accountUser['displayName']);
        }

        return in_array($role, $allowedRoles, true)
            ? [
                'status' => 200,
                'uid' => $uid,
                'role' => $role,
                'name' => $name,
                'email' => isset($accountUser['email']) ? $accountUser['email'] : '',
                'email_verified' => !empty($accountUser['emailVerified']),
            ]
            : ['status' => 403, 'message' => 'This Firebase account cannot access inventory.'];
    }

    private function firestoreOrderAccessMessage(array $result, $action)
    {
        $status = isset($result['status']) ? (int) $result['status'] : 0;
        if ($status === 0) {
            $detail = isset($result['transport_error']) ? ': ' . $result['transport_error'] : '';
            return 'Botkeeping could not connect to Firestore to ' . $action . $detail;
        }

        $detail = isset($result['data']['error']['message'])
            ? ': ' . $result['data']['error']['message']
            : '';
        return 'Firestore rejected the request to ' . $action . ' (HTTP ' . $status . ')' . $detail;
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

        if (function_exists('curl_init')) {
            $curl = curl_init();
            $curlOptions = [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ];
            if ($body !== null) {
                $curlOptions[CURLOPT_POSTFIELDS] = json_encode($body);
            }
            curl_setopt_array($curl, $curlOptions);
            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_error($curl);
            curl_close($curl);

            if ($response === false) {
                return [
                    'status' => 0,
                    'data' => null,
                    'transport_error' => $curlError !== ''
                        ? $curlError
                        : 'HTTPS request failed before receiving a response.',
                ];
            }

            return [
                'status' => $status,
                'data' => json_decode($response, true),
            ];
        }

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

    public function listStockRequests(Request $request)
    {
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return $this->json(['message' => 'Stock request table is missing. Run php artisan migrate in Botkeeping.'], 409);
        }

        $auth = $this->firebaseAdmin($request, ['admin', 'branch_manager', 'farm_operator', 'subscriber']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }

        $query = DB::table('botkeeping_stock_requests as sr')
            ->leftJoin('products as p', 'p.id', '=', 'sr.product_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'sr.variant_id')
            ->select(
                'sr.id', 'sr.product_id', 'sr.variant_id', 'pv.variant_name',
                'sr.product_name', 'sr.quantity',
                'sr.batch_code', 'sr.expiry_date', 'sr.batch_note',
                'sr.requested_by_uid', 'sr.requested_by_name',
                'sr.status', 'sr.review_note', 'sr.reviewed_by_name', 'sr.reviewed_at',
                'sr.overridden_by_name', 'sr.overridden_at', 'sr.override_changes',
                'sr.created_at', 'p.inventory_status'
            )
            ->orderBy('sr.created_at', 'desc');

        if (in_array($auth['role'], ['farm_operator', 'subscriber'], true) && empty($auth['local_dev'])) {
            $query->where('sr.requested_by_uid', (string) $auth['uid']);
        }

        $rows = $query->limit(200)->get();
        $data = array();
        foreach ($rows as $row) {
            $data[] = array(
                'id' => (int) $row->id,
                'product_id' => (int) $row->product_id,
                'variant_id' => $row->variant_id !== null ? (int) $row->variant_id : null,
                'variant_name' => isset($row->variant_name) ? (string) $row->variant_name : '',
                'product_name' => (string) $row->product_name,
                'quantity' => (int) $row->quantity,
                'batch_code' => (string) $row->batch_code,
                'expiry_date' => $row->expiry_date,
                'batch_note' => (string) $row->batch_note,
                'requested_by_name' => (string) $row->requested_by_name,
                'status' => (string) $row->status,
                'review_note' => (string) $row->review_note,
                'reviewed_by_name' => (string) $row->reviewed_by_name,
                'reviewed_at' => $row->reviewed_at,
                'overridden_by_name' => isset($row->overridden_by_name) ? (string) $row->overridden_by_name : '',
                'overridden_at' => isset($row->overridden_at) ? $row->overridden_at : null,
                'override_changes' => isset($row->override_changes) ? $row->override_changes : null,
                'created_at' => $row->created_at,
                'product_status' => isset($row->inventory_status) ? (string) $row->inventory_status : '',
            );
        }

        return $this->json(array('data' => $data));
    }

    public function storeStockRequest(Request $request)
    {
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return $this->json(['message' => 'Stock request table is missing. Run php artisan migrate in Botkeeping.'], 409);
        }
        if (!Schema::hasColumn('botkeeping_stock_requests', 'variant_id')) {
            return $this->json(['message' => 'Variant stock requests are not configured. Run the Botkeeping database migrations.'], 409);
        }
        $variantInput = $request->input('variant_id');
        $hasVariantId = $variantInput !== null && trim((string) $variantInput) !== '';
        if ($hasVariantId && !Schema::hasTable('product_variants')) {
            return $this->json(['message' => 'Product variant tables are missing. Run the Botkeeping database migrations.'], 409);
        }

        $auth = $this->firebaseAdmin($request, ['farm_operator', 'subscriber']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your account.'], $status);
        }

        $validator = Validator::make($request->all(), [
            'product_id' => 'required|integer|min:1',
            'variant_id' => 'sometimes|integer|exists:product_variants,id',
            'quantity' => 'required|integer|min:1|max:1000000',
            'batch_code' => 'max:50',
            'expiry_date' => 'date',
            'batch_note' => 'max:255',
            'requested_by_name' => 'max:255',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'Check the stock request details and try again.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $product = Product::find((int) $request->input('product_id'));
        if (!$product) {
            return $this->json(['message' => 'Product not found.'], 404);
        }
        if ((string) $product->inventory_status !== 'Active') {
            return $this->json(['message' => 'Stock requests can only be sent for active products.'], 422);
        }
        $hasVariants = Schema::hasColumn('products', 'has_variants') && (bool) $product->has_variants;
        if ($hasVariants && !Schema::hasTable('product_variants')) {
            return $this->json(['message' => 'Product variant tables are missing. Run the Botkeeping database migrations.'], 409);
        }
        $variantId = $hasVariantId
            ? (int) $variantInput
            : null;
        if ($hasVariants && $variantId === null) {
            return $this->json(['message' => 'Choose the size variant for this stock request.'], 422);
        }
        if ($variantId !== null &&
            !ProductVariant::where('id', $variantId)->where('product_id', $product->id)->exists()) {
            return $this->json(['message' => 'Choose a size variant that belongs to this product.'], 422);
        }

        $now = date('Y-m-d H:i:s');
        DB::table('botkeeping_stock_requests')->insert([
            'product_id' => (int) $product->id,
            'variant_id' => $variantId,
            'product_name' => (string) $product->name,
            'quantity' => (int) $request->input('quantity'),
            'batch_code' => trim((string) $request->input('batch_code', '')) ?: null,
            'expiry_date' => $request->input('expiry_date') ?: null,
            'batch_note' => trim((string) $request->input('batch_note', '')) ?: null,
            'requested_by_uid' => isset($auth['uid']) ? (string) $auth['uid'] : null,
            'requested_by_name' => trim((string) $request->input('requested_by_name', '')) ?: null,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->json(['message' => 'Stock request sent to Botkeeping for approval.'], 201);
    }

    public function reviewStockRequest(Request $request, $id)
    {
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return $this->json([
                'message' => 'Stock request table is missing. Run php artisan migrate in Botkeeping.',
            ], 409);
        }

        $auth = $this->firebaseAdmin($request, ['admin']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json([
                'message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your administrator account.',
            ], $status);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:approved,rejected',
            'review_note' => 'max:255',
        ]);
        if ($validator->fails()) {
            return $this->json([
                'message' => 'Choose whether to approve or decline this request.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $status = $request->input('status');
        if ($status === 'approved' &&
            (!Schema::hasTable('products') ||
                !Schema::hasTable('inventories') ||
                !Schema::hasTable('product_batches'))) {
            return $this->json([
                'message' => 'Product, inventory, or batch tables are missing. Run php artisan migrate in Botkeeping before approving stock requests.',
            ], 409);
        }

        $reviewNote = trim((string) $request->input('review_note', ''));
        $reviewerName = trim((string) ($auth['name'] ?? 'Administrator'));
        try {
            DB::transaction(function () use ($id, $status, $reviewNote, $reviewerName) {
                $stockRequest = DB::table('botkeeping_stock_requests')
                    ->where('id', (int) $id)
                    ->lockForUpdate()
                    ->first();
                if (!$stockRequest) {
                    throw new \RuntimeException('Stock request not found.');
                }
                if ($stockRequest->status !== 'pending') {
                    throw new \RuntimeException('This stock request has already been reviewed.');
                }

                if ($status === 'approved') {
                    $product = Product::find((int) $stockRequest->product_id);
                    if (!$product || (string) $product->inventory_status !== 'Active') {
                        throw new \RuntimeException('The requested product is no longer active.');
                    }
                    $variant = null;
                    if (!empty($stockRequest->variant_id)) {
                        $variant = ProductVariant::where('id', (int) $stockRequest->variant_id)
                            ->where('product_id', (int) $stockRequest->product_id)
                            ->lockForUpdate()
                            ->first();
                        if (!$variant) {
                            throw new \RuntimeException('The requested size variant no longer exists.');
                        }
                    } elseif ((bool) ($product->has_variants ?? false)) {
                        throw new \RuntimeException('This product now requires a size variant. Decline this request and ask the operator to submit it again.');
                    }

                    $batchCode = trim((string) $stockRequest->batch_code);
                    if ($batchCode !== '' &&
                        ProductBatch::where('product_id', $product->id)->where('batch_code', $batchCode)->exists()) {
                        throw new \RuntimeException('That batch code already exists for this product.');
                    }

                    $inventory = new Inventory();
                    $inventory->pro_id = (int) $product->id;
                    $inventory->added_qty = (int) $stockRequest->quantity;
                    $inventory->date = date('Y-m-d');
                    $inventory->save();

                    $batch = ProductBatch::create([
                        'product_id' => (int) $product->id,
                        'inventory_id' => $inventory->id,
                        'batch_code' => $batchCode !== '' ? $batchCode : 'pending',
                        'original_qty' => (int) $stockRequest->quantity,
                        'expiry_date' => $stockRequest->expiry_date ?: null,
                        'received_date' => date('Y-m-d'),
                        'note' => $stockRequest->batch_note ?: null,
                    ]);
                    if ($batchCode === '') {
                        $batch->batch_code = 'B-' . str_pad($batch->id, 3, '0', STR_PAD_LEFT);
                        $batch->save();
                    }
                    if ($variant) {
                        $variant->increment('stock_qty', (int) $stockRequest->quantity);
                    }
                }

                DB::table('botkeeping_stock_requests')->where('id', (int) $id)->update([
                    'status' => $status,
                    'review_note' => $reviewNote !== '' ? $reviewNote : null,
                    'reviewed_by_name' => $reviewerName,
                    'reviewed_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }

        return $this->json([
            'message' => $status === 'approved'
                ? 'Stock request approved and inventory updated.'
                : 'Stock request declined.',
        ]);
    }

    public function overrideStockRequest(Request $request, $id)
    {
        if (!Schema::hasTable('botkeeping_stock_requests') ||
            !Schema::hasColumn('botkeeping_stock_requests', 'override_changes')) {
            return $this->json(['message' => 'Stock request override audit is not configured. Run the Botkeeping database migrations.'], 409);
        }
        $auth = $this->firebaseAdmin($request, ['admin']);
        if ($auth['status'] !== 200) {
            $status = in_array($auth['status'], [401, 403]) ? $auth['status'] : 503;
            return $this->json(['message' => isset($auth['message']) ? $auth['message'] : 'Could not verify your administrator account.'], $status);
        }
        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:1|max:1000000',
            // Laravel 5.2 does not implement the later `nullable` rule; these
            // non-implicit rules already skip empty optional values.
            'batch_code' => 'max:50',
            'expiry_date' => 'date',
            'batch_note' => 'max:255',
        ]);
        if ($validator->fails()) {
            return $this->json(['message' => 'Check the stock request details and try again.', 'errors' => $validator->errors()], 422);
        }

        try {
            DB::transaction(function () use ($request, $id, $auth) {
                $row = DB::table('botkeeping_stock_requests')->where('id', (int) $id)->lockForUpdate()->first();
                if (!$row) {
                    throw new \RuntimeException('Stock request not found.');
                }
                if ((string) $row->status !== 'pending') {
                    throw new \RuntimeException('Only pending stock requests can be overridden.');
                }
                $before = [
                    'quantity' => (int) $row->quantity,
                    'batch_code' => trim((string) $row->batch_code) ?: null,
                    'expiry_date' => $row->expiry_date,
                    'batch_note' => trim((string) $row->batch_note) ?: null,
                ];
                $after = [
                    'quantity' => (int) $request->input('quantity'),
                    'batch_code' => trim((string) $request->input('batch_code', '')) ?: null,
                    'expiry_date' => $request->input('expiry_date') ?: null,
                    'batch_note' => trim((string) $request->input('batch_note', '')) ?: null,
                ];
                if ($before == $after) {
                    throw new \RuntimeException('Change at least one request detail to save an override.');
                }
                $now = date('Y-m-d H:i:s');
                $audit = !empty($row->override_changes) ? json_decode($row->override_changes, true) : [];
                if (!is_array($audit)) {
                    $audit = [];
                }
                $reviewerName = trim((string) ($auth['name'] ?? 'Administrator'));
                $history = isset($audit['history']) && is_array($audit['history']) ? $audit['history'] : [];
                $history[] = ['by' => $reviewerName, 'at' => $now, 'before' => $before, 'after' => $after];
                DB::table('botkeeping_stock_requests')->where('id', (int) $id)->update(array_merge($after, [
                    'overridden_by_name' => $reviewerName,
                    'overridden_at' => $now,
                    'override_changes' => json_encode(['before' => $before, 'after' => $after, 'history' => $history]),
                    'updated_at' => $now,
                ]));
            });
        } catch (\RuntimeException $error) {
            return $this->json(['message' => $error->getMessage()], 409);
        }

        return $this->json(['message' => 'Stock request override saved.']);
    }

    private function json($data, $status = 200)
    {
        return response()->json($data, $status)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Headers', 'Accept, Authorization, Content-Type')
            ->header('Access-Control-Allow-Methods', 'GET, PUT, POST, OPTIONS')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }
}
