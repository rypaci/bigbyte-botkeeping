<?php

namespace App\Http\Controllers;

use DB;
use Auth;
use Illuminate\Http\Request;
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

    public function shop(Request $request)
    {
        $this->authorizeBigbyteAppAccess();

        $status = $request->input('status', 'Active');
        if (!in_array($status, ['Active', 'Inactive'], true)) {
            $status = 'Active';
        }
        $search = trim((string) $request->input('search', ''));
        $search = substr($search, 0, 100);

        $stockRemainingExpr = '(SELECT COALESCE(SUM(inv.added_qty), 0) FROM inventories inv WHERE inv.pro_id = p.id)'
            . ' - (SELECT COALESCE(SUM(pos.qty), 0) FROM p_o_s_soldstocks pos WHERE pos.product_id = p.id)';
        if (Schema::hasTable('inventory_order_deductions')) {
            $stockRemainingExpr .= ' - (SELECT COALESCE(SUM(od.quantity), 0) FROM inventory_order_deductions od WHERE od.product_id = p.id)';
        }
        if (Schema::hasTable('inventory_order_reservations')) {
            $stockRemainingExpr .= ' - (SELECT COALESCE(SUM(res.quantity), 0) FROM inventory_order_reservations res WHERE res.product_id = p.id)';
        }
        $stockRemainingExpr .= ' as stock_remaining';

        $productQuery = DB::table('products as p')
            ->leftJoin('vendors as v', 'v.id', '=', 'p.vendor_id')
            ->select(
                'p.id',
                'p.name',
                'p.description',
                'p.price',
                'p.cost_price',
                'p.inventory_status',
                'p.stock_threshold',
                'p.sr_priority',
                'p.barcode',
                'p.signature_product',
                DB::raw($stockRemainingExpr),
                Schema::hasColumn('products', 'has_variants')
                    ? 'p.has_variants'
                    : DB::raw('0 as has_variants'),
                'v.first_name',
                'v.last_name',
                'v.company_name'
            )
            ->where('p.inventory_status', $status)
            ->orderBy('p.name', 'asc');
        $shopGroupsReady = Schema::hasTable('shop_product_display_groups') &&
            Schema::hasTable('shop_product_display_group_items') &&
            Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id');
        if ($shopGroupsReady) {
            // sort_order zero is the representative; other members remain
            // editable through that representative and are hidden from cards.
            $productQuery->whereRaw('p.id NOT IN (SELECT product_id FROM shop_product_display_group_items WHERE sort_order > 0)');
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $productQuery->where(function ($query) use ($like) {
                $query->where('p.name', 'like', $like)
                    ->orWhere('p.description', 'like', $like)
                    ->orWhere('p.sr_priority', 'like', $like)
                    ->orWhere('p.barcode', 'like', $like)
                    ->orWhere('v.company_name', 'like', $like)
                    ->orWhere('v.first_name', 'like', $like)
                    ->orWhere('v.last_name', 'like', $like);
            });
        }
        $products = $productQuery->paginate(24)->appends([
            'status' => $status,
            'search' => $search,
        ]);

        $shopGroupsByProduct = collect();
        if ($shopGroupsReady && $products->count()) {
            $pageProductIds = $products->pluck('id')->all();
            $groupItems = DB::table('shop_product_display_group_items as gi')
                ->join('shop_product_display_groups as g', 'g.id', '=', 'gi.group_id')
                ->whereIn('gi.product_id', $pageProductIds)
                ->orderBy('gi.sort_order', 'asc')
                ->get(['gi.product_id', 'gi.group_id', 'g.display_title', 'g.display_description', 'g.display_price', 'g.display_photo_product_id']);
            foreach ($groupItems as $groupItem) {
                $members = DB::table('shop_product_display_group_items as gi')
                    ->join('products as member', 'member.id', '=', 'gi.product_id')
                    ->where('gi.group_id', $groupItem->group_id)
                    ->orderBy('gi.sort_order', 'asc')
                    ->get(['member.id', 'member.name']);
                $memberIds = [];
                $memberNames = [];
                foreach ($members as $member) {
                    $memberIds[] = (int) $member->id;
                    $memberNames[] = $member->name;
                }
                $groupItem->member_ids = $memberIds;
                $groupItem->member_names = $memberNames;
                $groupItem->combined_stock = 0;
                foreach ($groupItem->member_ids as $memberId) {
                    $groupItem->combined_stock += (int) DB::table('products as p')
                        ->where('p.id', $memberId)
                        ->select(DB::raw(substr($stockRemainingExpr, 0, -strlen(' as stock_remaining')) . ' as stock_remaining'))
                        ->value('stock_remaining');
                }
                $shopGroupsByProduct->put((int) $groupItem->product_id, $groupItem);
            }
        }

        $productIds = $products->pluck('id')->all();
        foreach ($shopGroupsByProduct as $groupItem) {
            if ((int) $groupItem->display_photo_product_id > 0) {
                $productIds[] = (int) $groupItem->display_photo_product_id;
            }
        }
        $productIds = array_values(array_unique($productIds));
        $imagesByProduct = empty($productIds)
            ? collect()
            : \App\AllImages::where('keys', 'prod_img')
                ->whereIn('foreign_id', $productIds)
                ->orderBy('id', 'desc')
                ->get()
                ->filter(function ($image) {
                    return $image->image_name &&
                        File::exists(public_path('uploads/images/' . $image->image_name));
                })
                ->groupBy('foreign_id');
        $variantsByProduct = Schema::hasTable('product_variants') && !empty($productIds)
            ? collect(DB::table('product_variants')
                ->whereIn('product_id', $productIds)
                ->orderBy('variant_name', 'asc')
                ->get(['id', 'product_id', 'variant_name', 'price_override', 'stock_qty']))
                ->groupBy('product_id')
            : collect();
        if (! $variantsByProduct->isEmpty()) {
            $variantIds = [];
            foreach ($variantsByProduct as $variants) {
                foreach ($variants as $variant) {
                    $variantIds[] = (int) $variant->id;
                }
            }
            $reservedByVariant = [];
            if (Schema::hasTable('inventory_order_reservations')) {
                foreach (DB::table('inventory_order_reservations')->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(quantity) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $reservedByVariant[(int) $row->variant_id] = (int) $row->quantity;
                }
            }
            $soldByVariant = [];
            if (Schema::hasColumn('p_o_s_soldstocks', 'variant_id')) {
                foreach (DB::table('p_o_s_soldstocks')->whereIn('variant_id', $variantIds)
                    ->select('variant_id', DB::raw('SUM(qty) as quantity'))
                    ->groupBy('variant_id')->get() as $row) {
                    $soldByVariant[(int) $row->variant_id] = (int) $row->quantity;
                }
            }
            foreach ($variantsByProduct as $variants) {
                foreach ($variants as $variant) {
                    $reserved = isset($reservedByVariant[(int) $variant->id])
                        ? $reservedByVariant[(int) $variant->id] : 0;
                    $posSold = isset($soldByVariant[(int) $variant->id])
                        ? $soldByVariant[(int) $variant->id] : 0;
                    $variant->stock_qty = max(0, (int) $variant->stock_qty - $reserved - $posSold);
                }
            }
        }

        return view('bigbyte-app.shop', compact(
            'products', 'imagesByProduct', 'variantsByProduct', 'shopGroupsByProduct', 'status', 'search'
        ));
    }

    public function editShopProduct($id)
    {
        $this->authorizeBigbyteAppAccess();

        $product = \App\Product::findOrFail($id);
        $productImage = \App\AllImages::where('keys', 'prod_img')
            ->where('foreign_id', $id)
            ->orderBy('id', 'desc')
            ->get()
            ->first(function ($key, $image) {
                return $image->image_name &&
                    File::exists(public_path('uploads/images/' . $image->image_name));
            });
        $variantsReady = Schema::hasColumn('products', 'has_variants') &&
            Schema::hasTable('product_variants');
        $variants = $variantsReady
            ? \App\ProductVariant::where('product_id', $id)->orderBy('id')->get()
            : collect();
        $vendors = DB::table('vendors')
            ->whereIn('vendors_status', [' ', 'Active'])
            ->orderBy('first_name', 'asc')
            ->orderBy('company_name', 'asc')
            ->get();
        $recommendationsReady = Schema::hasTable('product_recommendations');
        $activeProducts = DB::table('products')
            ->where('inventory_status', 'Active')
            ->where('id', '!=', $id)
            ->orderBy('name', 'asc')
            ->get(['id', 'name', 'price']);
        $selectedRecommendationIds = $recommendationsReady
            ? collect(DB::table('product_recommendations')
                ->where('product_id', $id)
                ->pluck('recommended_product_id'))
                ->map(function ($recommendationId) {
                    return (int) $recommendationId;
                })
                ->all()
            : [];

        $shopGroupsReady = Schema::hasTable('shop_product_display_groups') &&
            Schema::hasTable('shop_product_display_group_items') &&
            Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id');
        $currentShopGroupItem = $shopGroupsReady
            ? DB::table('shop_product_display_group_items')->where('product_id', (int) $id)->first()
            : null;
        $shopDisplayGroup = $shopGroupsReady && $currentShopGroupItem
            ? DB::table('shop_product_display_groups')->where('id', $currentShopGroupItem->group_id)->first()
            : null;
        $shopGroupProductIds = $shopGroupsReady && $currentShopGroupItem
            ? array_map('intval', DB::table('shop_product_display_group_items')
                ->where('group_id', $currentShopGroupItem->group_id)->orderBy('sort_order')->pluck('product_id'))
            : [(int) $id];
        $shopGroupCandidates = collect();
        $shopPhotoProducts = collect();
        $shopPhotoImages = collect();
        if ($shopGroupsReady) {
            $shopGroupCandidates = DB::table('products as p')
                ->where('p.id', '!=', (int) $id)
                ->where(function ($query) use ($currentShopGroupItem) {
                    $query->where(function ($available) {
                        $available->where('p.inventory_status', 'Active')
                            ->whereRaw('p.id NOT IN (SELECT product_id FROM shop_product_display_group_items)');
                    });
                    if ($currentShopGroupItem) {
                        $query->orWhereIn('p.id', DB::table('shop_product_display_group_items')
                            ->where('group_id', $currentShopGroupItem->group_id)->select('product_id'));
                    }
                })
                ->orderBy('p.name')->get(['p.id', 'p.name', 'p.price', 'p.inventory_status']);
            $shopPhotoProducts = DB::table('products')->orderBy('name')->get(['id', 'name']);
            $shopPhotoProductIds = array_map(function ($photoProduct) {
                return (int) $photoProduct->id;
            }, $shopPhotoProducts);
            $shopPhotoImages = \App\AllImages::where('keys', 'prod_img')
                ->whereIn('foreign_id', $shopPhotoProductIds)
                ->orderBy('id', 'desc')->get()
                ->filter(function ($image) {
                    return $image->image_name &&
                        File::exists(public_path('uploads/images/' . $image->image_name));
                })->groupBy('foreign_id');
        }

        return view('bigbyte-app.edit-product', compact(
            'product', 'variants', 'variantsReady', 'vendors', 'activeProducts',
            'recommendationsReady', 'selectedRecommendationIds', 'productImage',
            'shopGroupsReady', 'shopDisplayGroup', 'shopGroupProductIds',
            'shopGroupCandidates', 'shopPhotoProducts', 'shopPhotoImages'
        ));
    }

    public function updateShopProduct(\Illuminate\Http\Request $request, $id)
    {
        $this->authorizeBigbyteAppAccess();

        $validator = \Validator::make($request->all(), [
            'name' => 'required|max:255',
            'description' => 'sometimes|max:255',
            'vendor_id' => 'required|integer|exists:vendors,id',
            'cost_price' => 'required|numeric|min:0|max:99999999.99',
            'price' => 'required|numeric|min:0|max:99999999.99',
            'stock_threshold' => 'required|integer|min:0',
            'sku' => 'sometimes|string|max:255',
            'inventory_status' => 'required|in:Active,Inactive',
            'signature_product' => 'required|in:Yes,No',
            'barcode' => 'sometimes|string|max:255',
            'has_variants' => 'sometimes|boolean',
            'variants' => 'sometimes|array',
            'variants.*.id' => 'sometimes|integer',
            'variants.*.variant_name' => 'sometimes|string|max:100|distinct',
            'variants.*.price_override' => 'sometimes|numeric|min:0.01|max:99999999.99',
            'variants.*.stock_qty' => 'sometimes|integer|min:0',
            'variants.*._delete' => 'sometimes|boolean',
            'recommended_product_ids' => 'sometimes|array',
            'recommended_product_ids.*' => 'integer|exists:products,id',
            'product_image' => 'sometimes|image|mimes:jpeg,jpg,png,gif,webp|max:5120',
            'shop_group_submitted' => 'sometimes|in:1',
            'shop_group_product_ids' => 'sometimes|array',
            'shop_group_product_ids.*' => 'integer|exists:products,id',
            'shop_display_title' => 'sometimes|string|max:255',
            'shop_display_description' => 'sometimes|string|max:255',
            'shop_display_photo_product_id' => 'sometimes|integer|exists:products,id',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $product = \App\Product::findOrFail($id);
        $variantsReady = Schema::hasColumn('products', 'has_variants') &&
            Schema::hasTable('product_variants');
        $hasVariants = $variantsReady && filter_var(
            $request->input('has_variants', false),
            FILTER_VALIDATE_BOOLEAN
        );
        $variantNames = [];
        if ($hasVariants) {
            $activeVariantCount = 0;
            foreach ($request->input('variants', []) as $index => $variant) {
                if (!empty($variant['_delete'])) continue;
                $name = trim((string) ($variant['variant_name'] ?? ''));
                if ($name === '') {
                    return redirect()->back()->withInput()->withErrors([
                        "variants.$index.variant_name" => 'Enter a name for each variant.',
                    ]);
                }
                $normalizedName = strtolower($name);
                if (in_array($normalizedName, $variantNames, true)) {
                    return redirect()->back()->withInput()->withErrors([
                        "variants.$index.variant_name" => 'Each variant must have a different name.',
                    ]);
                }
                $variantNames[] = $normalizedName;
                $activeVariantCount++;
            }
            if ($activeVariantCount === 0) {
                return redirect()->back()->withInput()->withErrors([
                    'variants' => 'Add at least one variant before saving this product.',
                ]);
            }
        }

        $recommendationIds = [];
        $updateRecommendations = $request->has('recommendations_submitted') &&
            Schema::hasTable('product_recommendations');
        if ($updateRecommendations) {
            $recommendationIds = array_values(array_unique(array_map(
                'intval',
                $request->input('recommended_product_ids', [])
            )));
            $validRecommendationIds = empty($recommendationIds)
                ? []
                : DB::table('products')
                    ->whereIn('id', $recommendationIds)
                    ->where('inventory_status', 'Active')
                    ->where('id', '!=', $id)
                    ->pluck('id');
            if (!empty($recommendationIds)) {
                $validRecommendationIds = collect($validRecommendationIds)
                    ->map(function ($recommendationId) {
                        return (int) $recommendationId;
                    })
                    ->all();
            }
            if (count($validRecommendationIds) !== count($recommendationIds)) {
                return redirect()->back()->withInput()->withErrors([
                    'recommended_product_ids' => 'Recommendations must be different active products.',
                ]);
            }
        }

        $shopGroupInput = null;
        if ($request->has('shop_group_submitted')) {
            if (!Schema::hasTable('shop_product_display_groups') ||
                !Schema::hasTable('shop_product_display_group_items') ||
                !Schema::hasColumn('shop_product_display_groups', 'display_photo_product_id')) {
                return redirect()->back()->withInput()->withErrors([
                    'shop_group_product_ids' => 'Merged shop cards are not configured. Run the Botkeeping database migrations first.',
                ]);
            }
            $shopGroupProductIds = array_values(array_unique(array_map(
                'intval',
                (array) $request->input('shop_group_product_ids', [])
            )));
            if (!in_array((int) $id, $shopGroupProductIds, true)) {
                return redirect()->back()->withInput()->withErrors([
                    'shop_group_product_ids' => 'The current product must remain in its merged shop card.',
                ]);
            }
            $currentGroupItem = DB::table('shop_product_display_group_items')
                ->where('product_id', (int) $id)->first();
            $membershipQuery = DB::table('shop_product_display_group_items')
                ->whereIn('product_id', $shopGroupProductIds);
            if ($currentGroupItem) {
                $membershipQuery->where('group_id', '!=', (int) $currentGroupItem->group_id);
            }
            if ($membershipQuery->exists()) {
                return redirect()->back()->withInput()->withErrors([
                    'shop_group_product_ids' => 'A selected product already belongs to another merged shop card.',
                ]);
            }
            $displayPrice = $request->input('shop_display_price');
            if ($displayPrice !== null && $displayPrice !== '' &&
                (!is_numeric($displayPrice) || (float) $displayPrice < 0 ||
                    (float) $displayPrice > 99999999.99)) {
                return redirect()->back()->withInput()->withErrors([
                    'shop_display_price' => 'Enter a valid display price.',
                ]);
            }
            if (count($shopGroupProductIds) > 1 &&
                trim((string) $request->input('shop_display_title', '')) === '') {
                return redirect()->back()->withInput()->withErrors([
                    'shop_display_title' => 'Enter a title for the merged shop card.',
                ]);
            }
            $displayPhotoProductId = (int) $request->input('shop_display_photo_product_id', $id);
            $shopGroupInput = [
                'product_ids' => $shopGroupProductIds,
                'existing_group_id' => $currentGroupItem ? (int) $currentGroupItem->group_id : null,
                'display_title' => trim((string) $request->input('shop_display_title', $product->name)),
                'display_description' => trim((string) $request->input('shop_display_description', '')),
                'display_price' => $displayPrice === '' ? null : $displayPrice,
                'display_photo_product_id' => $displayPhotoProductId,
            ];
        }

        DB::transaction(function () use (
            $request, $product, $id, $variantsReady, $hasVariants,
            $updateRecommendations, $recommendationIds, $shopGroupInput
        ) {
            $product->name = trim($request->input('name'));
            $product->description = trim((string) $request->input('description', ''));
            $product->vendor_id = $request->input('vendor_id');
            $product->cost_price = $request->input('cost_price');
            $product->price = $request->input('price');
            $product->stock_threshold = $request->input('stock_threshold');
            $product->sr_priority = $request->input('sku', '');
            $product->inventory_status = $request->input('inventory_status');
            $product->signature_product = $request->input('signature_product');
            $product->barcode = $request->input('barcode', '');
            if ($variantsReady) $product->has_variants = $hasVariants;
            $product->save();

            if ($variantsReady && !$hasVariants) {
                \App\ProductVariant::where('product_id', $id)->delete();
            } elseif ($variantsReady) {
                foreach ($request->input('variants', []) as $variant) {
                    $variantId = $variant['id'] ?? null;
                    if (!empty($variant['_delete'])) {
                        if ($variantId) {
                            \App\ProductVariant::where('product_id', $id)
                                ->where('id', $variantId)->delete();
                        }
                        continue;
                    }
                    $data = [
                        'variant_name' => trim($variant['variant_name']),
                        'price_override' => ($variant['price_override'] ?? '') !== ''
                            ? $variant['price_override'] : null,
                        'stock_qty' => (int) ($variant['stock_qty'] ?? 0),
                    ];
                    if ($variantId) {
                        \App\ProductVariant::where('product_id', $id)
                            ->where('id', $variantId)->update($data);
                    } else {
                        \App\ProductVariant::create(array_merge(
                            ['product_id' => $id], $data
                        ));
                    }
                }
            }

            if ($updateRecommendations) {
                DB::table('product_recommendations')->where('product_id', $id)->delete();
                $now = date('Y-m-d H:i:s');
                foreach ($recommendationIds as $recommendationId) {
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
                $groupId = $shopGroupInput['existing_group_id'];
                $productIds = $shopGroupInput['product_ids'];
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

        if ($request->hasFile('product_image')) {
            $image = $request->file('product_image');
            $extension = strtolower($image->getClientOriginalExtension());
            $imageName = 'shop_' . (int) $id . '_' . date('YmdHis') . '_' .
                substr(sha1(uniqid((string) mt_rand(), true)), 0, 10) . '.' . $extension;
            $image->move(public_path('uploads/images'), $imageName);

            $productImage = new \App\AllImages();
            $productImage->image_name = $imageName;
            $productImage->foreign_id = $id;
            $productImage->keys = 'prod_img';
            $productImage->date = date('Y-m-d');
            $productImage->save();
        }

        return redirect('bigbyte-app/shop')->with('success', 'Shop product updated.');
    }

    public function orderHistory()
    {
        $this->authorizeBigbyteAppAccess();
        $user = Auth::user();
        $canDeleteCompletedOrders = $user && $user->hasRole('admin');
        $canOverrideOrderPrices = $user && $user->hasRole('admin');
        try {
            $tablesReady = $this->orderHistorySchemaReady();
        } catch (\Exception $error) {
            return $this->orderPageFailure('order-history schema check', $error);
        }
        $canOverrideOrderPrices = $canOverrideOrderPrices && $tablesReady &&
            Schema::hasColumn('botkeeping_orders', 'price_override') &&
            Schema::hasColumn('botkeeping_order_items', 'base_unit_price') &&
            Schema::hasColumn('botkeeping_order_items', 'base_line_total') &&
            Schema::hasColumn('botkeeping_order_items', 'base_quantity');
        $pendingOrders = null;
        $ongoingOrders = null;
        $completedOrders = null;
        $cancelledOrders = null;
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
                    ->whereIn('status', ['delivered', 'pickedup'])
                    ->orderBy('ordered_at', 'desc')
                    ->orderBy('order_number', 'desc')
                    ->paginate(25, ['*'], 'completedPage');

                $cancelledOrders = DB::table('botkeeping_orders')
                    ->whereIn('status', ['cancelled', 'rejected'])
                    ->orderBy('ordered_at', 'desc')
                    ->orderBy('order_number', 'desc')
                    ->paginate(25, ['*'], 'cancelledPage');

                $orderIds = array();
                foreach ([$pendingOrders, $ongoingOrders, $completedOrders, $cancelledOrders] as $orders) {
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
            'cancelledOrders',
            'itemsByOrder',
            'canDeleteCompletedOrders',
            'canOverrideOrderPrices',
            'ordersLoadError'
        ) + ['orderOverrideCatalog' => $canOverrideOrderPrices ? $this->orderOverrideCatalog() : []]);
    }

    /** Return pending App order IDs for the signed-in web order alert. */
    public function pendingOrderAlerts()
    {
        $this->authorizeBigbyteAppAccess();
        $pendingIds = Schema::hasTable('botkeeping_orders')
            ? DB::table('botkeeping_orders')->where('status', 'submitted')
                ->orderBy('ordered_at', 'asc')->get(['firestore_order_id'])
            : [];
        $recentIds = Schema::hasTable('botkeeping_orders')
            ? DB::table('botkeeping_orders')->where('ordered_at', '>=', date('Y-m-d H:i:s', time() - 120))
                ->get(['firestore_order_id'])
            : [];

        return response()->json([
            'pending_ids' => $this->extractOrderAlertIds($pendingIds),
            'recent_ids' => $this->extractOrderAlertIds($recentIds),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /** Normalize query rows across the array and Collection returns used by supported Laravel versions. */
    private function extractOrderAlertIds($rows)
    {
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $id = isset($row['firestore_order_id']) ? $row['firestore_order_id'] : null;
            } elseif (is_object($row)) {
                $id = isset($row->firestore_order_id) ? $row->firestore_order_id : null;
            } else {
                $id = null;
            }
            if ($id !== null && $id !== '') {
                $ids[] = (string) $id;
            }
        }
        return $ids;
    }

    public function appOrders()
    {
        $this->authorizeBigbyteAppAccess();
        try {
            $tablesReady = $this->orderHistorySchemaReady();
        } catch (\Exception $error) {
            return $this->orderPageFailure('app-orders schema check', $error);
        }
        $user = Auth::user();
        $canOverrideOrderPrices = $tablesReady && $user && $user->hasRole('admin') &&
            Schema::hasColumn('botkeeping_orders', 'price_override') &&
            Schema::hasColumn('botkeeping_order_items', 'base_unit_price') &&
            Schema::hasColumn('botkeeping_order_items', 'base_line_total') &&
            Schema::hasColumn('botkeeping_order_items', 'base_quantity');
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
            'canOverrideOrderPrices',
            'ordersLoadError'
        ) + ['orderOverrideCatalog' => $canOverrideOrderPrices ? $this->orderOverrideCatalog() : []]);
    }

    public function showOrder($orderId)
    {
        $this->authorizeBigbyteAppAccess();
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

        $canOverrideOrderPrices = Auth::user() && Auth::user()->hasRole('admin');
        $completedOrderMessages = collect();
        $adminConversationStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received', 'out_for_delivery', 'delivered',
        ];
        $canViewCompletedConversation = Auth::user() && (
            (Auth::user()->hasRole('admin') && in_array($order->status, $adminConversationStatuses, true)) ||
            (Auth::user()->hasRole('branch_manager') && in_array($order->status, $adminConversationStatuses, true))
        );
        if ($canViewCompletedConversation && Schema::hasTable('botkeeping_order_messages')) {
            $completedOrderMessages = DB::table('botkeeping_order_messages')
                ->where('order_id', $orderId)
                ->orderBy('id', 'asc')
                ->get();
        }

        return $this->renderOrderPage('bigbyte-app.order-show', compact(
            'order', 'items', 'canOverrideOrderPrices', 'completedOrderMessages',
            'canViewCompletedConversation'
        ), 'order detail rendering');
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

    private function orderOverrideCatalog()
    {
        if (!Schema::hasTable('products')) {
            return [];
        }

        $products = collect(DB::table('products')
            ->where('inventory_status', 'Active')
            ->orderBy('name')
            ->get([
                'id', 'name', 'price',
                Schema::hasColumn('products', 'has_variants') ? 'has_variants' : DB::raw('0 as has_variants'),
            ]));
        if ($products->isEmpty()) {
            return [];
        }

        $productIds = $products->pluck('id')->all();
        $added = Schema::hasTable('inventories')
            ? DB::table('inventories')->whereIn('pro_id', $productIds)
                ->select('pro_id', DB::raw('SUM(added_qty) as quantity'))->groupBy('pro_id')->pluck('quantity', 'pro_id')
            : [];
        $posSold = Schema::hasTable('p_o_s_soldstocks')
            ? DB::table('p_o_s_soldstocks')->whereIn('product_id', $productIds)
                ->select('product_id', DB::raw('SUM(qty) as quantity'))->groupBy('product_id')->pluck('quantity', 'product_id')
            : [];
        $orderDeductions = Schema::hasTable('inventory_order_deductions')
            ? DB::table('inventory_order_deductions')->whereIn('product_id', $productIds)
                ->select('product_id', DB::raw('SUM(quantity) as quantity'))->groupBy('product_id')->pluck('quantity', 'product_id')
            : [];
        $reservedProducts = Schema::hasTable('inventory_order_reservations')
            ? DB::table('inventory_order_reservations')->whereIn('product_id', $productIds)
                ->select('product_id', DB::raw('SUM(quantity) as quantity'))->groupBy('product_id')->pluck('quantity', 'product_id')
            : [];

        $imageNames = \App\AllImages::where('keys', 'prod_img')
            ->whereIn('foreign_id', $productIds)->orderBy('id', 'desc')->get()
            ->filter(function ($image) {
                return $image->image_name && File::exists(public_path('uploads/images/' . $image->image_name));
            })->groupBy('foreign_id')->map(function ($images) {
                return $images->first()->image_name;
            });

        $variantRows = Schema::hasTable('product_variants') && Schema::hasColumn('botkeeping_order_items', 'variant_id')
            ? collect(DB::table('product_variants')->whereIn('product_id', $productIds)
                ->orderBy('variant_name')->get(['id', 'product_id', 'variant_name', 'price_override', 'stock_qty'])
            )
            : collect();
        $variantIds = $variantRows->pluck('id')->all();
        $variantPosSold = !empty($variantIds) && Schema::hasTable('p_o_s_soldstocks') && Schema::hasColumn('p_o_s_soldstocks', 'variant_id')
            ? DB::table('p_o_s_soldstocks')->whereIn('variant_id', $variantIds)
                ->select('variant_id', DB::raw('SUM(qty) as quantity'))->groupBy('variant_id')->pluck('quantity', 'variant_id')
            : [];
        $variantReserved = !empty($variantIds) && Schema::hasTable('inventory_order_reservations')
            ? DB::table('inventory_order_reservations')->whereIn('variant_id', $variantIds)
                ->select('variant_id', DB::raw('SUM(quantity) as quantity'))->groupBy('variant_id')->pluck('quantity', 'variant_id')
            : [];
        $variantsByProduct = $variantRows->groupBy('product_id');
        $catalog = [];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $productStock = max(0,
                (int) ($added[$productId] ?? 0) - (int) ($posSold[$productId] ?? 0) -
                (int) ($orderDeductions[$productId] ?? 0) - (int) ($reservedProducts[$productId] ?? 0)
            );
            $imageUrl = isset($imageNames[$productId])
                ? url('uploads/images/' . $imageNames[$productId])
                : '';
            $variants = $variantsByProduct->get($productId, collect());
            if ($variants->isEmpty() && (int) ($product->has_variants ?? 0) === 1) {
                continue;
            }
            if ($variants->count() > 0) {
                foreach ($variants as $variant) {
                    $variantId = (int) $variant->id;
                    $catalog[] = [
                        'key' => 'v:' . $variantId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'name' => $product->name . ' - ' . $variant->variant_name,
                        'price' => $variant->price_override !== null ? (float) $variant->price_override : (float) $product->price,
                        'stock' => max(0, (int) $variant->stock_qty - (int) ($variantPosSold[$variantId] ?? 0) - (int) ($variantReserved[$variantId] ?? 0)),
                        'image_url' => $imageUrl,
                    ];
                }
            } else {
                $catalog[] = [
                    'key' => 'p:' . $productId,
                    'product_id' => $productId,
                    'variant_id' => null,
                    'name' => $product->name,
                    'price' => (float) $product->price,
                    'stock' => $productStock,
                    'image_url' => $imageUrl,
                ];
            }
        }

        return $catalog;
    }

    public function orderPhoto($orderId, $kind)
    {
        $this->authorizeBigbyteAppAccess();
        $photoColumns = [
            'item' => 'item_photo_url',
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
        $this->authorizeBigbyteAppAccess();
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
        $canReviewStockRequests = Auth::user() && Auth::user()->hasRole('admin');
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

        return $this->renderOrderPage('bigbyte-app.stock-requests', compact('tablesReady', 'pendingRequests', 'approvedRequests', 'rejectedRequests', 'requestsLoadError', 'pendingCount', 'approvedCount', 'rejectedCount', 'adminStockHistoryReady', 'adminStockAdditions', 'canReviewStockRequests'), 'stock requests rendering');
    }

    public function approveStockRequest($id)
    {
        $this->authorizeBigbyteAppAccess();
        $user = Auth::user();
        if (!$user || !$user->hasRole('admin')) {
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
        $this->authorizeBigbyteAppAccess();
        $user = Auth::user();
        if (!$user || !$user->hasRole('admin')) {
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

    public function rejectStockRequest(\Illuminate\Http\Request $request, $id)
    {
        $this->authorizeBigbyteAppAccess();
        $user = Auth::user();
        if (!$user || !$user->hasRole('admin')) {
            abort(403);
        }
        if (!Schema::hasTable('botkeeping_stock_requests')) {
            return redirect('bigbyte-app/stock-requests')->with('error', 'Stock request table is missing.');
        }

        $validator = \Validator::make($request->all(), [
            'review_note' => 'required|string|max:255',
        ]);
        if ($validator->fails()) {
            return redirect('bigbyte-app/stock-requests')
                ->with('error', $validator->errors()->first('review_note'));
        }
        $reviewNote = trim((string) $request->input('review_note'));

        try {
            DB::transaction(function () use ($id, $user, $reviewNote) {
                $row = DB::table('botkeeping_stock_requests')->where('id', (int) $id)->lockForUpdate()->first();
                if (!$row) {
                    throw new \RuntimeException('Stock request not found.');
                }
                if ((string) $row->status !== 'pending') {
                    throw new \RuntimeException('Only pending stock requests can be rejected.');
                }

                DB::table('botkeeping_stock_requests')->where('id', (int) $id)->update([
                    'status' => 'rejected',
                    'reviewed_by' => $user->id,
                    'reviewed_by_name' => $user->name,
                    'reviewed_at' => date('Y-m-d H:i:s'),
                    'review_note' => $reviewNote,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        } catch (\RuntimeException $error) {
            return redirect('bigbyte-app/stock-requests')->with('error', $error->getMessage());
        } catch (\Exception $error) {
            Log::error('Stock request reject failed: ' . $error->getMessage());
            return redirect('bigbyte-app/stock-requests')->with('error', 'Could not reject the stock request.');
        }

        return redirect('bigbyte-app/stock-requests')->with('success', 'Stock request rejected.');
    }

    public function sales()
    {
        $this->authorizeBigbyteAppAccess();
        try {
            $tablesReady = Schema::hasTable('botkeeping_orders') && Schema::hasTable('botkeeping_order_items');
            $posTablesReady = Schema::hasTable('p_o_s_sales');
        } catch (\Exception $error) {
            return $this->orderPageFailure('sales schema check', $error);
        }

        $orders = collect();
        $completedOrders = null;
        $cancelledOrders = null;
        $posSales = null;
        $ordersItems = array();
        $ordersLoadError = false;
        $posLoadError = false;
        $currentYear = (int) date('Y');
        $salesProducts = Schema::hasTable('products')
            ? DB::table('products')->orderBy('name')->get(['id', 'name'])
            : collect();
        $selectedProductId = (int) request()->input('product_id', 0);
        $source = request()->input('source', 'all');
        if (!in_array($source, ['all', 'pos', 'app'], true)) {
            $source = 'all';
        }
        $dateRangeInput = trim((string) request()->input('daterange', ''));
        $dateFrom = date('Y-01-01');
        $dateTo = date('Y-m-d');
        if ($dateRangeInput !== '') {
            $dateParts = explode(' - ', $dateRangeInput);
            if (count($dateParts) === 2) {
                try {
                    $dateFrom = \Carbon\Carbon::parse(trim($dateParts[0]))->format('Y-m-d');
                    $dateTo = \Carbon\Carbon::parse(trim($dateParts[1]))->format('Y-m-d');
                } catch (\Exception $error) {
                    $dateRangeInput = '';
                }
            } else {
                $dateRangeInput = '';
            }
        }
        if ($dateFrom > $dateTo) {
            $swap = $dateFrom;
            $dateFrom = $dateTo;
            $dateTo = $swap;
        }
        if ($selectedProductId > 0 && !Schema::hasTable('products')) {
            $selectedProductId = 0;
        } elseif ($selectedProductId > 0 && !DB::table('products')->where('id', $selectedProductId)->exists()) {
            $selectedProductId = 0;
        }
        $dateRangeLabel = \Carbon\Carbon::parse($dateFrom)->format('M j, Y') . ' – ' . \Carbon\Carbon::parse($dateTo)->format('M j, Y');
        $chartMonths = array();
        $chartMonthIndexes = array();
        $chartMonth = \Carbon\Carbon::parse($dateFrom)->startOfMonth();
        $lastChartMonth = \Carbon\Carbon::parse($dateTo)->startOfMonth();
        while ($chartMonth->lte($lastChartMonth)) {
            $chartMonthIndexes[$chartMonth->format('Y-m')] = count($chartMonths);
            $chartMonths[] = date('Y', strtotime($dateFrom)) !== date('Y', strtotime($dateTo))
                ? $chartMonth->format('M Y')
                : $chartMonth->format('M');
            $chartMonth->addMonth();
        }
        $applyDateFilter = function ($query, $column) use ($dateFrom, $dateTo) {
            return $query->whereDate($column, '>=', $dateFrom)->whereDate($column, '<=', $dateTo);
        };
        $applyAppProductFilter = function ($query, $orderColumn) use ($selectedProductId) {
            if ($selectedProductId > 0) {
                $query->whereExists(function ($items) use ($selectedProductId, $orderColumn) {
                    $items->select(DB::raw(1))
                        ->from('botkeeping_order_items as filter_item')
                        ->whereRaw('filter_item.firestore_order_id = ' . $orderColumn)
                        ->where('filter_item.product_id', $selectedProductId);
                });
            }
            return $query;
        };
        $appMonthlySales = array_fill(0, count($chartMonths), 0.0);
        $appMonthlyRevenue = array_fill(0, count($chartMonths), 0.0);
        $appMonthlyExpenses = array_fill(0, count($chartMonths), 0.0);
        $posMonthlySales = array_fill(0, count($chartMonths), 0.0);
        $posMonthlyRevenue = array_fill(0, count($chartMonths), 0.0);
        $posMonthlyExpenses = array_fill(0, count($chartMonths), 0.0);
        $appCostAvailable = false;
        $salesMetrics = [
            'total_sales' => 0.0,
            'total_expenses' => 0.0,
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
            'total_sales' => 0.0,
            'total_expenses' => 0.0,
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
                $completedOrdersQuery = DB::table('botkeeping_orders');
                $applyDateFilter($completedOrdersQuery, 'ordered_at');
                $applyAppProductFilter($completedOrdersQuery, 'botkeeping_orders.firestore_order_id');
                $completedOrders = $completedOrdersQuery->whereIn('status', ['delivered', 'pickedup'])
                    ->orderBy('ordered_at', 'desc')
                    ->paginate(25, ['*'], 'completedSalesPage');

                $cancelledOrdersQuery = DB::table('botkeeping_orders');
                $applyDateFilter($cancelledOrdersQuery, 'ordered_at');
                $applyAppProductFilter($cancelledOrdersQuery, 'botkeeping_orders.firestore_order_id');
                $cancelledOrders = $cancelledOrdersQuery->whereIn('status', ['rejected', 'cancelled'])
                    ->orderBy('ordered_at', 'desc')
                    ->paginate(25, ['*'], 'cancelledSalesPage');

                $orders = collect(array_merge($completedOrders->items(), $cancelledOrders->items()));
                if ($selectedProductId > 0 && $orders->count() > 0) {
                    $orderIds = array();
                    foreach ($orders as $order) {
                        $orderIds[] = $order->firestore_order_id;
                    }
                    $selectedOrderTotals = DB::table('botkeeping_order_items')
                        ->select('firestore_order_id', DB::raw('SUM(line_total) as selected_total'))
                        ->whereIn('firestore_order_id', $orderIds)
                        ->where('product_id', $selectedProductId)
                        ->groupBy('firestore_order_id')
                        ->get();
                    $selectedOrderTotalsById = array();
                    foreach ($selectedOrderTotals as $selectedOrderTotal) {
                        $selectedOrderTotalsById[(string) $selectedOrderTotal->firestore_order_id] = (float) $selectedOrderTotal->selected_total;
                    }
                    foreach ($orders as $order) {
                        $order->total = isset($selectedOrderTotalsById[(string) $order->firestore_order_id])
                            ? $selectedOrderTotalsById[(string) $order->firestore_order_id]
                            : 0.0;
                    }
                }

                $metricsQuery = DB::table('botkeeping_orders as app_order');
                $applyDateFilter($metricsQuery, 'app_order.ordered_at');
                if ($selectedProductId > 0) {
                    $metricsQuery->join('botkeeping_order_items as selected_item', function ($join) {
                        $join->on('selected_item.firestore_order_id', '=', 'app_order.firestore_order_id');
                    })->where('selected_item.product_id', $selectedProductId)
                        ->select('app_order.firestore_order_id', 'app_order.status', 'app_order.fulfillment', DB::raw('SUM(selected_item.line_total) as total'))
                        ->groupBy('app_order.firestore_order_id', 'app_order.status', 'app_order.fulfillment');
                } else {
                    $metricsQuery->select('app_order.status', 'app_order.total', 'app_order.fulfillment');
                }
                $metrics = $metricsQuery
                    ->whereIn('app_order.status', ['delivered', 'rejected', 'cancelled', 'pickedup'])
                    ->get();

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
                        $salesMetrics['total_sales'] += $total;
                        $salesMetrics['total_orders']++;
                        $salesMetrics[$bucket]['count']++;
                        $salesMetrics[$bucket]['revenue'] += $total;
                    } elseif (isset($nonSalesMetrics[$bucket])) {
                        $nonSalesMetrics[$bucket]['count']++;
                        $nonSalesMetrics[$bucket]['revenue'] += $total;
                    }
                }

                // App orders don't have a separate expense ledger. Estimate their
                // direct product cost from the current product cost_price.
                if (Schema::hasTable('products') &&
                    Schema::hasColumn('products', 'cost_price') &&
                    Schema::hasColumn('botkeeping_order_items', 'product_id') &&
                    Schema::hasColumn('botkeeping_order_items', 'quantity')) {
                    $appCostAvailable = true;
                    $appCostQuery = DB::table('botkeeping_order_items as item')
                        ->join('botkeeping_orders as app_order', 'app_order.firestore_order_id', '=', 'item.firestore_order_id')
                        ->join('products as product', 'product.id', '=', 'item.product_id')
                        ->whereIn('app_order.status', ['delivered', 'pickedup'])
                        ->whereBetween('app_order.ordered_at', [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59']);
                    if ($selectedProductId > 0) {
                        $appCostQuery->where('item.product_id', $selectedProductId);
                    }
                    $salesMetrics['total_expenses'] = (float) $appCostQuery
                        ->sum(DB::raw('COALESCE(product.cost_price, 0) * item.quantity'));

                    $monthlyCostQuery = DB::table('botkeeping_order_items as item')
                        ->join('botkeeping_orders as app_order', 'app_order.firestore_order_id', '=', 'item.firestore_order_id')
                        ->join('products as product', 'product.id', '=', 'item.product_id')
                        ->select(DB::raw('DATE_FORMAT(app_order.ordered_at, "%Y-%m") as sale_month'), DB::raw('SUM(COALESCE(product.cost_price, 0) * item.quantity) as expenses'))
                        ->whereBetween('app_order.ordered_at', [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'])
                        ->whereIn('app_order.status', ['delivered', 'pickedup']);
                    if ($selectedProductId > 0) {
                        $monthlyCostQuery->where('item.product_id', $selectedProductId);
                    }
                    $monthlyCostRows = $monthlyCostQuery->groupBy(DB::raw('DATE_FORMAT(app_order.ordered_at, "%Y-%m")'))->get();
                    foreach ($monthlyCostRows as $monthlyCostRow) {
                        $monthIndex = isset($chartMonthIndexes[$monthlyCostRow->sale_month]) ? $chartMonthIndexes[$monthlyCostRow->sale_month] : -1;
                        if ($monthIndex >= 0 && $monthIndex < count($chartMonths)) {
                            $appMonthlyExpenses[$monthIndex] = (float) $monthlyCostRow->expenses;
                        }
                    }
                }
                $salesMetrics['total_revenue'] = $salesMetrics['total_sales'] - $salesMetrics['total_expenses'];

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
                        if ($selectedProductId > 0 && (int) $item->product_id !== $selectedProductId) {
                            continue;
                        }
                        if (!isset($ordersItems[$item->firestore_order_id])) {
                            $ordersItems[$item->firestore_order_id] = array();
                        }
                        $ordersItems[$item->firestore_order_id][] = $item;
                    }
                }

                $monthlyQuery = DB::table('botkeeping_orders as app_order');
                $applyDateFilter($monthlyQuery, 'app_order.ordered_at');
                if ($selectedProductId > 0) {
                    $monthlyQuery->join('botkeeping_order_items as selected_item', 'selected_item.firestore_order_id', '=', 'app_order.firestore_order_id')
                        ->where('selected_item.product_id', $selectedProductId)
                        ->select(DB::raw('DATE_FORMAT(app_order.ordered_at, "%Y-%m") as sale_month'), DB::raw('SUM(selected_item.line_total) as revenue'));
                } else {
                    $monthlyQuery->select(DB::raw('DATE_FORMAT(app_order.ordered_at, "%Y-%m") as sale_month'), DB::raw('SUM(app_order.total) as revenue'));
                }
                $monthlyRows = $monthlyQuery->whereIn('app_order.status', ['delivered', 'pickedup'])
                    ->groupBy(DB::raw('DATE_FORMAT(app_order.ordered_at, "%Y-%m")'))
                    ->get();
                foreach ($monthlyRows as $monthlyRow) {
                    $monthIndex = isset($chartMonthIndexes[$monthlyRow->sale_month]) ? $chartMonthIndexes[$monthlyRow->sale_month] : -1;
                    if ($monthIndex >= 0 && $monthIndex < count($chartMonths)) {
                        $appMonthlySales[$monthIndex] = (float) $monthlyRow->revenue;
                    }
                }
                foreach ($appMonthlySales as $monthIndex => $monthlySales) {
                    $appMonthlyRevenue[$monthIndex] = $monthlySales - $appMonthlyExpenses[$monthIndex];
                }
            } catch (\Exception $error) {
                Log::error('Bigbyte app sales could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString());
                $tablesReady = false;
                $ordersLoadError = true;
                $salesMetrics = [
                    'total_sales' => 0.0,
                    'total_expenses' => 0.0,
                    'total_revenue' => 0.0,
                    'total_orders' => 0,
                    'delivered' => ['count' => 0, 'revenue' => 0.0],
                    'pickedup' => ['count' => 0, 'revenue' => 0.0],
                ];
                $nonSalesMetrics = [
                    'cancelled' => ['count' => 0, 'revenue' => 0.0],
                    'rejected' => ['count' => 0, 'revenue' => 0.0],
                ];
                $appMonthlyRevenue = array_fill(0, count($chartMonths), 0.0);
                $appMonthlySales = array_fill(0, count($chartMonths), 0.0);
                $appMonthlyExpenses = array_fill(0, count($chartMonths), 0.0);
                $appCostAvailable = false;
            }
        }

        if ($posTablesReady) {
            try {
                $posQuery = DB::table('p_o_s_sales as pos');
                $applyDateFilter($posQuery, 'pos.sales_date');
                if ($selectedProductId > 0 && Schema::hasTable('p_o_s_soldstocks')) {
                    $posQuery->whereExists(function ($items) use ($selectedProductId) {
                        $items->select(DB::raw(1))->from('p_o_s_soldstocks as filter_pos_item')
                            ->whereRaw('filter_pos_item.sales_id = pos.id')
                            ->where('filter_pos_item.product_id', $selectedProductId);
                    });
                }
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
                if ($selectedProductId > 0 && Schema::hasTable('p_o_s_soldstocks') && $posSales->count() > 0) {
                    $posIds = array();
                    foreach ($posSales as $posSale) {
                        $posIds[] = (string) $posSale->id;
                    }
                    $selectedAmounts = DB::table('p_o_s_soldstocks')
                        ->select('sales_id', DB::raw('SUM(amount) as selected_amount'))
                        ->whereIn('sales_id', $posIds)
                        ->where('product_id', $selectedProductId)
                        ->groupBy('sales_id')
                        ->get();
                    $selectedAmountsBySale = array();
                    foreach ($selectedAmounts as $selectedAmount) {
                        $selectedAmountsBySale[(string) $selectedAmount->sales_id] = (float) $selectedAmount->selected_amount;
                    }
                    foreach ($posSales as $posSale) {
                        $posSale->filtered_amount = isset($selectedAmountsBySale[(string) $posSale->id])
                            ? $selectedAmountsBySale[(string) $posSale->id]
                            : 0.0;
                    }
                }

                $posRowsQuery = DB::table('p_o_s_sales as pos');
                $applyDateFilter($posRowsQuery, 'pos.sales_date');
                if ($selectedProductId > 0 && Schema::hasTable('p_o_s_soldstocks')) {
                    $posRowsQuery->join('p_o_s_soldstocks as selected_pos_item', 'selected_pos_item.sales_id', '=', 'pos.id')
                        ->where('selected_pos_item.product_id', $selectedProductId)
                        ->select('pos.id', 'pos.status', 'pos.amount_due as receipt_total', 'pos.amt_balance', DB::raw('SUM(selected_pos_item.amount) as amount_due'))
                        ->groupBy('pos.id', 'pos.status', 'pos.amount_due', 'pos.amt_balance');
                } else {
                    $posRowsQuery->select('pos.status', 'pos.amount_due', 'pos.amt_balance', DB::raw('pos.amount_due as receipt_total'));
                }
                $posRows = $posRowsQuery->get();
                foreach ($posRows as $posRow) {
                    $amount = (float) ($posRow->amount_due ?: 0);
                    $balance = (float) ($posRow->amt_balance ?: 0);
                    $status = isset($posRow->status) ? ucfirst(strtolower(trim((string) $posRow->status))) : 'Other';
                    if (!isset($posMetrics['statuses'][$status])) {
                        $status = 'Other';
                    }
                    $posMetrics['total_orders']++;
                    $posMetrics['total_sales'] += $amount;
                    $posMetrics['statuses'][$status]['count']++;
                    $posMetrics['statuses'][$status]['revenue'] += $amount;
                    if ($status !== 'Paid') {
                        $receiptTotal = (float) ($posRow->receipt_total ?: 0);
                        $selectedBalance = $selectedProductId > 0 && $receiptTotal > 0
                            ? $balance * ($amount / $receiptTotal)
                            : $balance;
                        $posMetrics['outstanding'] += max(0, $selectedBalance);
                    }
                }

                if (Schema::hasTable('p_o_s_expenses')) {
                    $filterPosExpensesByProduct = $selectedProductId > 0 && pos_expense_items_table_exists();
                    $posExpenseQuery = DB::table('p_o_s_expenses as exp');
                    $applyDateFilter($posExpenseQuery, 'exp.date');
                    if ($filterPosExpensesByProduct) {
                        $posExpenseQuery->join('pos_expense_items as expense_item', 'expense_item.pos_expense_id', '=', 'exp.id')
                            ->where('expense_item.product_id', $selectedProductId);
                    }
                    $posMetrics['total_expenses'] = (float) $posExpenseQuery
                        ->sum($filterPosExpensesByProduct ? 'expense_item.total_price' : 'exp.amount');

                    $monthlyExpenseQuery = DB::table('p_o_s_expenses as exp');
                    $applyDateFilter($monthlyExpenseQuery, 'exp.date');
                    if ($filterPosExpensesByProduct) {
                        $monthlyExpenseQuery->join('pos_expense_items as expense_item', 'expense_item.pos_expense_id', '=', 'exp.id')
                            ->where('expense_item.product_id', $selectedProductId);
                    }
                    $monthlyExpenseRows = $monthlyExpenseQuery
                        ->select(DB::raw('DATE_FORMAT(exp.date, "%Y-%m") as expense_month'), DB::raw('SUM('.($filterPosExpensesByProduct ? 'expense_item.total_price' : 'exp.amount').') as expenses'))
                        ->groupBy(DB::raw('DATE_FORMAT(exp.date, "%Y-%m")'))
                        ->get();
                    foreach ($monthlyExpenseRows as $monthlyExpenseRow) {
                        $monthIndex = isset($chartMonthIndexes[$monthlyExpenseRow->expense_month]) ? $chartMonthIndexes[$monthlyExpenseRow->expense_month] : -1;
                        if ($monthIndex >= 0 && $monthIndex < count($chartMonths)) {
                            $posMonthlyExpenses[$monthIndex] = (float) $monthlyExpenseRow->expenses;
                        }
                    }
                }
                $posMetrics['total_revenue'] = $posMetrics['total_sales'] - $posMetrics['total_expenses'];

                $posMonthlyQuery = DB::table('p_o_s_sales as pos');
                $applyDateFilter($posMonthlyQuery, 'pos.sales_date');
                if ($selectedProductId > 0 && Schema::hasTable('p_o_s_soldstocks')) {
                    $posMonthlyQuery->join('p_o_s_soldstocks as selected_pos_item', 'selected_pos_item.sales_id', '=', 'pos.id')
                        ->where('selected_pos_item.product_id', $selectedProductId)
                        ->select(DB::raw('DATE_FORMAT(pos.sales_date, "%Y-%m") as sale_month'), DB::raw('SUM(selected_pos_item.amount) as revenue'));
                } else {
                    $posMonthlyQuery->select(DB::raw('DATE_FORMAT(pos.sales_date, "%Y-%m") as sale_month'), DB::raw('SUM(pos.amount_due) as revenue'));
                }
                $monthlyRows = $posMonthlyQuery
                    ->groupBy(DB::raw('DATE_FORMAT(pos.sales_date, "%Y-%m")'))
                    ->get();
                foreach ($monthlyRows as $monthlyRow) {
                    $monthIndex = isset($chartMonthIndexes[$monthlyRow->sale_month]) ? $chartMonthIndexes[$monthlyRow->sale_month] : -1;
                    if ($monthIndex >= 0 && $monthIndex < count($chartMonths)) {
                        $posMonthlySales[$monthIndex] = (float) $monthlyRow->revenue;
                    }
                }
                foreach ($posMonthlySales as $monthIndex => $monthlySales) {
                    $posMonthlyRevenue[$monthIndex] = $monthlySales - $posMonthlyExpenses[$monthIndex];
                }
            } catch (\Exception $error) {
                Log::error('Bigbyte POS sales could not load: ' . $error->getMessage() . "\n" . $error->getTraceAsString());
                $posTablesReady = false;
                $posLoadError = true;
                $posSales = null;
                $posMetrics = [
                    'total_sales' => 0.0,
                    'total_expenses' => 0.0,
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
                $posMonthlyRevenue = array_fill(0, count($chartMonths), 0.0);
                $posMonthlySales = array_fill(0, count($chartMonths), 0.0);
                $posMonthlyExpenses = array_fill(0, count($chartMonths), 0.0);
            }
        }

        $combinedMetrics = [
            'total_sales' => $salesMetrics['total_sales'] + $posMetrics['total_sales'],
            'total_expenses' => $salesMetrics['total_expenses'] + $posMetrics['total_expenses'],
            'total_revenue' => $salesMetrics['total_revenue'] + $posMetrics['total_revenue'],
            'total_orders' => $salesMetrics['total_orders'] + $posMetrics['total_orders'],
            'app_revenue' => $salesMetrics['total_revenue'],
            'app_sales' => $salesMetrics['total_sales'],
            'app_expenses' => $salesMetrics['total_expenses'],
            'app_orders' => $salesMetrics['total_orders'],
            'pos_revenue' => $posMetrics['total_revenue'],
            'pos_sales' => $posMetrics['total_sales'],
            'pos_expenses' => $posMetrics['total_expenses'],
            'pos_orders' => $posMetrics['total_orders'],
        ];
        $monthLabels = $chartMonths;

        return $this->renderOrderPage('bigbyte-app.sales', compact(
            'tablesReady', 'posTablesReady', 'completedOrders', 'cancelledOrders', 'posSales', 'ordersItems',
            'ordersLoadError', 'posLoadError', 'salesMetrics', 'nonSalesMetrics',
            'posMetrics', 'combinedMetrics', 'appCostAvailable', 'appMonthlyRevenue',
            'appMonthlySales', 'appMonthlyExpenses', 'posMonthlySales',
            'posMonthlyExpenses', 'posMonthlyRevenue',
            'monthLabels', 'currentYear', 'salesProducts', 'selectedProductId',
            'dateRangeInput', 'dateRangeLabel', 'dateFrom', 'dateTo', 'source'
        ), 'sales rendering');
    }

    public function cancelOrder(\Illuminate\Http\Request $request, $orderId)
    {
        $this->authorizeBigbyteAppAccess();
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

        $validator = \Validator::make($request->all(), [
            'cancellation_note' => 'required|string|max:1000',
        ]);
        if ($validator->fails()) {
            return redirect()->back()
                ->with('error', $validator->errors()->first('cancellation_note'));
        }

        $cancelledAt = date('Y-m-d H:i:s');
        $cancellationNote = trim((string) $request->input('cancellation_note'));
        try {
            DB::transaction(function () use ($orderId, $cancelableStatuses, $cancelledAt, $cancellationNote) {
                $lockedOrder = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)->lockForUpdate()->first();
                if (!$lockedOrder || !in_array($lockedOrder->status, $cancelableStatuses, true)) {
                    throw new \RuntimeException('This order changed before it could be cancelled. Refresh the order list and try again.');
                }
                (new \App\Services\OrderInventoryReservationService())->release($orderId);
                DB::table('botkeeping_orders')->where('firestore_order_id', $orderId)->update([
                    'status' => 'cancelled',
                    'cancelled_at' => $cancelledAt,
                    'cancelled_by' => (string) Auth::id(),
                    'cancellation_note' => $cancellationNote,
                    'updated_at' => $cancelledAt,
                ]);
                (new \App\Services\OrderConversationService())->recordStatusTransition(
                    $orderId,
                    isset($lockedOrder->order_source) ? $lockedOrder->order_source : 'online',
                    $lockedOrder->status,
                    'cancelled',
                    $lockedOrder->customer_uid,
                    isset($lockedOrder->approved_by_uid) ? $lockedOrder->approved_by_uid : null,
                    (string) Auth::id()
                );
            });
        } catch (\RuntimeException $error) {
            return redirect('bigbyte-app/order-history')
                ->with('error', $error->getMessage());
        }

        return redirect('bigbyte-app/order-history')
            ->with('success', 'Order #' . $order->order_number . ' was cancelled.');
    }

    public function overrideOrderPrice(\Illuminate\Http\Request $request, $orderId)
    {
        $this->authorizeBigbyteAppAccess();
        $user = Auth::user();
        if (!$user || !$user->hasRole('admin')) {
            abort(403);
        }

        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderId) ||
            !Schema::hasTable('botkeeping_orders') ||
            !Schema::hasTable('botkeeping_order_items') ||
            !Schema::hasColumn('botkeeping_orders', 'price_override') ||
            !Schema::hasColumn('botkeeping_order_items', 'base_unit_price') ||
            !Schema::hasColumn('botkeeping_order_items', 'base_line_total') ||
            !Schema::hasColumn('botkeeping_order_items', 'base_quantity')) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Order item overrides are not available. Apply the latest order item migrations.');
        }

        $value = trim((string) $request->input('override_total', ''));
        if ($value !== '' && (!is_numeric($value) || (float) $value < 0 || (float) $value > 9999999999.99)) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Enter a valid non-negative order total.');
        }
        $selectedItemIds = array_values(array_unique(array_map('intval', (array) $request->input('selected_item_ids', []))));
        $itemQuantities = (array) $request->input('item_quantities', []);
        $removedItemIds = array_values(array_unique(array_map('intval', (array) $request->input('remove_item_ids', []))));
        $addedItems = (array) $request->input('added_items', []);
        $catalog = $this->orderOverrideCatalog();
        $catalogByKey = [];
        foreach ($catalog as $catalogItem) $catalogByKey[$catalogItem['key']] = $catalogItem;
        $clearOverride = filter_var($request->input('clear_override', false), FILTER_VALIDATE_BOOLEAN);
        $overrideStatus = trim((string) $request->input('override_status', ''));
        $detailFields = [
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'max:255',
            'customer_phone' => 'string|max:32',
            'fulfillment' => 'in:delivery,pickup',
            'payment_method' => 'in:cash,gcash',
            'delivery_address' => 'string|max:5000',
            'customer_note' => 'string|max:5000',
        ];
        $email = trim((string) $request->input('customer_email', ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect('bigbyte-app/order-history')->with('error', 'Enter a valid customer email address.');
        }
        $detailValidator = \Illuminate\Support\Facades\Validator::make($request->all(), $detailFields);
        if ($detailValidator->fails()) {
            return redirect('bigbyte-app/order-history')->withErrors($detailValidator)
                ->withInput()->with('error', 'Check the customer and order detail fields.');
        }
        $hasDetailChanges = false;
        $submittedFields = $request->all();
        foreach (array_keys($detailFields) as $field) {
            if (array_key_exists($field, $submittedFields)) $hasDetailChanges = true;
        }
        if ($request->input('fulfillment') === 'delivery' &&
            $request->input('payment_method', 'gcash') === 'cash') {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Delivery orders require GCash payment.');
        }
        $allowedOverrideStatuses = [
            'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
            'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
            'delivery_payment_received', 'out_for_delivery', 'delivered', 'rejected', 'cancelled',
        ];
        if ($overrideStatus !== '' && !in_array($overrideStatus, $allowedOverrideStatuses, true)) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Choose a valid order status.');
        }
        if (($value !== '' && $clearOverride) ||
            ($value === '' && !$clearOverride && empty($selectedItemIds) && empty($removedItemIds) && empty($addedItems) && $overrideStatus === '' && !$hasDetailChanges)) {
            return redirect('bigbyte-app/order-history')
                ->with('error', 'Choose a new status, change an item quantity, enter a new total, or clear the total override.');
        }
        foreach ($selectedItemIds as $itemId) {
            if ($itemId < 1 || !isset($itemQuantities[$itemId]) ||
                filter_var($itemQuantities[$itemId], FILTER_VALIDATE_INT) === false ||
                (int) $itemQuantities[$itemId] < 1) {
                return redirect('bigbyte-app/order-history')
                    ->with('error', 'Enter a whole quantity greater than zero for each selected item.');
            }
        }
        foreach ($removedItemIds as $itemId) {
            if ($itemId < 1) {
                return redirect('bigbyte-app/order-history')->with('error', 'Refresh the order and try removing the item again.');
            }
        }
        foreach ($addedItems as $addedItem) {
            if (!is_array($addedItem)) {
                return redirect('bigbyte-app/order-history')->with('error', 'Choose an available shop item and enter a valid quantity.');
            }
            $catalogKey = isset($addedItem['catalog_key']) ? (string) $addedItem['catalog_key'] : '';
            $quantity = isset($addedItem['quantity']) ? filter_var($addedItem['quantity'], FILTER_VALIDATE_INT) : false;
            if (!isset($catalogByKey[$catalogKey]) || $quantity === false || $quantity < 1) {
                return redirect('bigbyte-app/order-history')->with('error', 'Choose an available shop item and enter a whole quantity greater than zero.');
            }
            if ((int) $catalogByKey[$catalogKey]['stock'] < (int) $quantity) {
                return redirect('bigbyte-app/order-history')->with('error', 'There is not enough available stock for ' . $catalogByKey[$catalogKey]['name'] . '.');
            }
        }

        try {
            $result = DB::transaction(function () use ($request, $orderId, $value, $clearOverride, $selectedItemIds, $itemQuantities, $removedItemIds, $addedItems, $catalogByKey, $overrideStatus, $detailFields, $hasDetailChanges, $user) {
                $order = DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                $hasItemChanges = !empty($selectedItemIds) || !empty($removedItemIds) || !empty($addedItems);
                $hasPriceChanges = $value !== '' || $clearOverride || $hasItemChanges;
                $editableStatuses = [
                    'submitted', 'approved', 'item_photo_sent', 'payment_submitted',
                    'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted',
                    'delivery_payment_received', 'out_for_delivery',
                ];
                if ($hasPriceChanges && !in_array($order->status, $editableStatuses, true)) {
                    throw new \RuntimeException('Items and totals can only be overridden while an order is pending or ongoing.');
                }

                if (!empty($selectedItemIds)) {
                    $items = DB::table('botkeeping_order_items')
                        ->where('firestore_order_id', $orderId)
                        ->whereIn('id', $selectedItemIds)
                        ->lockForUpdate()
                        ->get(['id', 'quantity', 'base_quantity']);
                    if (count($items) !== count($selectedItemIds)) {
                        throw new \RuntimeException('A selected order item could not be found. Refresh the order and try again.');
                    }
                    foreach ($items as $item) {
                        DB::table('botkeeping_order_items')->where('id', $item->id)->update([
                            'base_quantity' => $item->base_quantity !== null
                                ? (int) $item->base_quantity
                                : (int) $item->quantity,
                            'quantity' => (int) $itemQuantities[$item->id],
                        ]);
                    }
                }

                $allChangingIds = array_values(array_unique(array_merge($selectedItemIds, $removedItemIds)));
                if (!empty($allChangingIds)) {
                    $foundIds = array_map('intval', DB::table('botkeeping_order_items')
                        ->where('firestore_order_id', $orderId)->whereIn('id', $allChangingIds)
                        ->lockForUpdate()->pluck('id'));
                    if (count($foundIds) !== count($allChangingIds)) {
                        throw new \RuntimeException('An order item could not be found. Refresh the order and try again.');
                    }
                }

                if (!empty($removedItemIds)) {
                    $remainingCount = DB::table('botkeeping_order_items')->where('firestore_order_id', $orderId)->count() - count($removedItemIds) + count($addedItems);
                    if ($remainingCount < 1) {
                        throw new \RuntimeException('An order must keep at least one item.');
                    }
                    DB::table('botkeeping_order_items')->where('firestore_order_id', $orderId)
                        ->whereIn('id', $removedItemIds)->delete();
                }

                foreach ($addedItems as $addedItem) {
                    $catalogItem = $catalogByKey[(string) $addedItem['catalog_key']];
                    $quantity = (int) $addedItem['quantity'];
                    $unitPrice = (float) $catalogItem['price'];
                    $now = date('Y-m-d H:i:s');
                    $orderItemData = [
                        'botkeeping_order_id' => (int) $order->id,
                        'firestore_order_id' => $orderId,
                        'product_id' => (int) $catalogItem['product_id'],
                        'product_name' => $catalogItem['name'],
                        'quantity' => $quantity,
                        'base_quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'base_unit_price' => $unitPrice,
                        'line_total' => round($unitPrice * $quantity, 2),
                        'base_line_total' => round($unitPrice * $quantity, 2),
                        'image_url' => $catalogItem['image_url'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    if (Schema::hasColumn('botkeeping_order_items', 'variant_id')) {
                        $orderItemData['variant_id'] = $catalogItem['variant_id'];
                    }
                    DB::table('botkeeping_order_items')->insert($orderItemData);
                }

                if ($value !== '') {
                    $override = round((float) $value, 2);
                } elseif ($clearOverride) {
                    $override = null;
                } else {
                    $override = isset($order->price_override) && $order->price_override !== null
                        ? (float) $order->price_override
                        : null;
                }
                $statusChanged = $overrideStatus !== '' && $overrideStatus !== $order->status;
                $now = date('Y-m-d H:i:s');
                $orderUpdates = ['updated_at' => $now];
                $detailsUpdated = false;
                $workflowDetailsChanged =
                    ($request->has('fulfillment') && $request->input('fulfillment') !== $order->fulfillment) ||
                    ($request->has('payment_method') && $request->input('payment_method') !== $order->payment_method);
                foreach (array_keys($detailFields) as $field) {
                    if (array_key_exists($field, $request->all())) {
                        $newValue = trim((string) $request->input($field));
                        if ((string) (isset($order->$field) ? $order->$field : '') !== $newValue) {
                            $orderUpdates[$field] = $newValue;
                            $detailsUpdated = true;
                        }
                    }
                }
                if ($statusChanged) {
                    $orderUpdates['status'] = $overrideStatus;
                    if ($overrideStatus === 'payment_submitted') $orderUpdates['payment_submitted_at'] = $now;
                    if ($overrideStatus === 'payment_received') $orderUpdates['payment_received_at'] = $now;
                    if ($overrideStatus === 'delivery_payment_submitted') $orderUpdates['delivery_payment_submitted_at'] = $now;
                    if ($overrideStatus === 'delivery_payment_received') $orderUpdates['delivery_payment_received_at'] = $now;
                    if ($overrideStatus === 'out_for_delivery') $orderUpdates['out_for_delivery_at'] = $now;
                    if ($overrideStatus === 'delivered') $orderUpdates['delivered_at'] = $now;
                    if ($overrideStatus === 'cancelled') $orderUpdates['cancelled_at'] = $now;
                }
                if ($hasPriceChanges) {
                    $baseTotal = $this->applyOrderItemPriceOverride($orderId, $override);
                    $total = $override === null ? $baseTotal : $override;
                    $orderUpdates['total'] = $total;
                    $orderUpdates['price_override'] = $override;
                }

                $workflowRestarted = ($hasPriceChanges || $workflowDetailsChanged) && in_array($order->status, [
                    'item_photo_sent', 'payment_submitted', 'payment_received', 'delivery_fee_requested',
                    'delivery_payment_submitted', 'delivery_payment_received', 'out_for_delivery',
                ], true);
                if ($workflowRestarted && $statusChanged) {
                    throw new \RuntimeException('Save the item or payment detail changes first. Then continue the order through its payment steps.');
                }
                if ($workflowRestarted) {
                    $orderUpdates['status'] = 'approved';
                    foreach ([
                        'item_photo_url', 'payment_proof_url', 'payment_submitted_at', 'payment_received_at',
                        'delivery_fee_amount', 'delivery_quote_url', 'delivery_payment_proof_url',
                        'delivery_payment_submitted_at', 'delivery_payment_received_at', 'out_for_delivery_at',
                    ] as $column) {
                        if (Schema::hasColumn('botkeeping_orders', $column)) $orderUpdates[$column] = null;
                    }
                }

                if ($statusChanged || $hasItemChanges || $workflowRestarted) {
                    $reservationService = new \App\Services\OrderInventoryReservationService();
                    $targetStatus = isset($orderUpdates['status'])
                        ? $orderUpdates['status']
                        : ($statusChanged ? $overrideStatus : $order->status);
                    if (in_array($targetStatus, ['rejected', 'cancelled'], true)) {
                        $reservationService->release($orderId);
                    } elseif (in_array($targetStatus, [
                        'approved', 'item_photo_sent', 'payment_submitted', 'payment_received',
                        'delivery_fee_requested', 'delivery_payment_submitted',
                        'delivery_payment_received', 'out_for_delivery', 'delivered',
                    ], true)) {
                        $reservationService->reserve($orderId);
                        if ($targetStatus === 'delivered') {
                            $reservationService->finalize($orderId);
                        }
                    } elseif ($targetStatus === 'submitted') {
                        $reservationService->reserve($orderId);
                        $reservationService->release($orderId);
                    }
                }

                DB::table('botkeeping_orders')
                    ->where('firestore_order_id', $orderId)
                    ->update($orderUpdates);
                if (isset($orderUpdates['status']) && $orderUpdates['status'] !== $order->status) {
                    (new \App\Services\OrderConversationService())->recordStatusTransition(
                        $orderId,
                        isset($order->order_source) ? $order->order_source : 'online',
                        $order->status,
                        $orderUpdates['status'],
                        $order->customer_uid,
                        isset($order->approved_by_uid) ? $order->approved_by_uid : null,
                        $user ? (string) $user->id : ''
                    );
                }

                return [
                    'total' => isset($total) ? $total : (float) $order->total,
                    'overridden' => $override !== null,
                    'quantities_updated' => !empty($selectedItemIds),
                    'items_added' => count($addedItems),
                    'items_removed' => count($removedItemIds),
                    'details_updated' => $detailsUpdated,
                    'cleared_override' => $clearOverride,
                    'status_changed' => $statusChanged,
                    'workflow_restarted' => $workflowRestarted,
                    'status_requested' => $overrideStatus !== '',
                ];
            });
        } catch (\RuntimeException $error) {
            return redirect('bigbyte-app/order-history')->with('error', $error->getMessage());
        } catch (\Exception $error) {
            Log::error('Bigbyte app order price override failed: ' . $error->getMessage());
            return redirect('bigbyte-app/order-history')
                ->with('error', 'The order details could not be updated. Refresh and try again.');
        }

        $messages = [];
        if ($result['status_changed']) {
            if ($overrideStatus === 'delivered') {
                $messages[] = strtolower((string) $order->fulfillment) === 'pickup'
                    ? 'Pickup confirmed. The order is complete and inventory was updated.'
                    : 'Delivery confirmed. The order is complete and inventory was updated.';
            } elseif ($overrideStatus === 'payment_received') {
                $messages[] = 'Customer payment proof confirmed. The order moved to the next step.';
            } elseif ($overrideStatus === 'delivery_payment_received') {
                $messages[] = 'Maxim delivery payment proof confirmed. The order moved to the next step.';
            } elseif (in_array($overrideStatus, ['cancelled', 'rejected'], true)) {
                $messages[] = 'Order ' . $overrideStatus . '. Its stock reservation was released.';
            } else {
                $messages[] = 'Order status updated.';
            }
        if ($result['workflow_restarted']) {
            $messages[] = 'Item or payment details changed. The order returned to approval and its old payment proofs were cleared.';
        }
        } elseif ($result['status_requested']) {
            $messages[] = 'Order status was already set to that value.';
        }
        if ($result['quantities_updated']) {
            $messages[] = 'Selected item quantities updated.';
        }
        if ($result['items_added'] > 0) {
            $messages[] = $result['items_added'] . ' shop item' . ($result['items_added'] === 1 ? '' : 's') . ' added.';
        }
        if ($result['items_removed'] > 0) {
            $messages[] = $result['items_removed'] . ' item' . ($result['items_removed'] === 1 ? '' : 's') . ' removed.';
        }
        if ($result['details_updated']) {
            $messages[] = 'Customer and order details updated.';
        }
        if ($value !== '') {
            $messages[] = 'Order total updated.';
        } elseif ($result['cleared_override']) {
            $messages[] = 'Total override cleared and item total recalculated.';
        } elseif ($result['overridden'] && $result['quantities_updated']) {
            $messages[] = 'Existing total override kept.';
        } elseif ($result['quantities_updated']) {
            $messages[] = 'Order total recalculated.';
        } elseif ($result['cleared_override']) {
            $messages[] = 'Price override cleared; the item total is restored.';
        }
        $message = implode(' ', $messages);
        return redirect('bigbyte-app/order-history')->with('success', $message);
    }

    private function authorizeBigbyteAppAccess()
    {
        $user = Auth::user();
        if (!$user || !$user->hasRole(['user', 'admin'])) {
            abort(403);
        }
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

    public function deleteCompletedOrder($orderId)
    {
        $this->authorizeBigbyteAppAccess();
        if (!Auth::user() || !Auth::user()->hasRole('admin')) {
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
