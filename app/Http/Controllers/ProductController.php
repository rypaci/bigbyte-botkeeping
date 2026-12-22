<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Product;
use App\Vendor;
use App\Inventory;
use App\ProductBatch;
use App\ProductVariant;
use App\AllImages;
use DateTime;
use Auth;
use DB;
use File;
use Illuminate\Support\Facades\Schema;

class ProductController extends Controller
{

    public function __construct(){
        $this->middleware('auth');
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
     public function index(Request $request){
        $search_products = $request->search_products;
        $inventory_status = $request->inventory_status;

        $products = DB::table('products')
        ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
        ->select('products.*', 'vendors.*', 'products.id as id')
        ->orderBy('products.name', 'ASC')
        ->paginate(10);

        $prod_images = AllImages::where('keys', 'prod_img')
        ->get();

        // $products = Product::orderBy('id','DESC')->paginate(10);
        return view('product.index',compact('products','inventory_status','search_products','prod_images'))
            ->with('i', ($request->input('page', 1) - 1) * 5);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $vendors = DB::table('vendors')
        ->where('vendors_status','=',' ')
        ->orWhere('vendors_status','=','Active')
        ->orderBy('first_name', 'ASC')
        ->orderBy('company_name', 'ASC')
        ->get();
        return view('product.create',compact('vendors'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $this->validate($request, [
            'name'  => 'required',
            'price' => 'required',
            'cost_price' => 'required',
            'vendor_id' => 'required',
            'inventory_status' => 'required',
            'signature_product' => 'required|in:Yes,No',
            'barcode' => 'required',
            'filename' => 'required',
            'filename.*' => 'image|mimes:jpeg,png,jpg,gif,svg'
        ]);

        // $request->merge([ 
        //     'product_image' => json_encode($img_name)
        // ]);
        
        Product::create($request->all());
        
        $currDate = date("Y-m-d");
        $latestRec = Product::latest()->first();
        $latestId = $latestRec->id;
        
        $addToInventory = new Inventory();
        $addToInventory->pro_id = $latestId;
        $addToInventory->added_qty = $request->added_qty;
        $addToInventory->date = $currDate;
        $addToInventory->save();

        $initialQty = (int) $request->input('added_qty', 0);
        if ($initialQty > 0 && Schema::hasTable('product_batches')) {
            ProductBatch::create(array_merge([
                'product_id' => $latestId,
                'inventory_id' => $addToInventory->id,
                'batch_code' => 'B-' . str_pad($addToInventory->id, 3, '0', STR_PAD_LEFT),
                'original_qty' => $initialQty,
                'received_date' => $currDate,
            ], $this->stockAuditAttributes(Auth::user())));
        }
        
        if($request->hasfile('filename'))
        {
            foreach ($request->file('filename') as $image) {
                $name = strtolower($image->getClientOriginalName());
                $imgname = date('mdYHis').$name;
                $image->move(public_path().'/uploads/images/', $imgname);
                $img_names[] = $imgname;
            }

            foreach($img_names as $img_name){

                $addtoImages = new AllImages();
                $addtoImages->image_name = $img_name;
                $addtoImages->foreign_id = $latestId;
                $addtoImages->keys = 'prod_img';
                $addtoImages->date = $currDate;
                $addtoImages->save();
            }
        }

        return redirect()
            ->route('product.index')
            ->with('success','Product created successfully');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        // $product = Product::find($id);
        $product = DB::table('products')
        ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
        ->select('products.*', 'vendors.*', 'products.id as id')
        ->where('products.id', $id)
        ->first();
        
        $product_images = AllImages::where('foreign_id', $id)
        ->where('keys', 'prod_img')
        ->get();
    
        return view('product.show',compact('product', 'product_images'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $product = Product::findOrFail($id);
        $variants = Schema::hasTable('product_variants')
            ? ProductVariant::where('product_id', $id)->orderBy('id')->get()
            : collect();
        $product_images = AllImages::where('foreign_id', $id)
        ->where('keys', 'prod_img')
        ->get();

        $vendors = DB::table('vendors')
        ->where('vendors_status','=',' ')
        ->orWhere('vendors_status','=','Active')
        ->orderBy('first_name', 'ASC')
        ->orderBy('company_name', 'ASC')
        ->get();

        $variantsEnabled = Schema::hasColumn('products', 'has_variants')
            && Schema::hasTable('product_variants');

        return view('product.edit', compact(
            'product', 'vendors', 'product_images', 'variants', 'variantsEnabled'
        ));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {

        $this->validate($request, [
            'name'  => 'required',
            'description' => 'sometimes|max:255',
            'price' => 'required|numeric|min:0|max:99999999.99',
            'cost_price' => 'required|numeric|min:0|max:99999999.99',
            'stock_threshold' => 'required|integer|min:0',
            'sku' => 'sometimes|string|max:255',
            'vendor_id' => 'required',
            'inventory_status' => 'required',
            'signature_product' => 'required|in:Yes,No',
            'barcode' => 'sometimes|string|max:255',
            'has_variants' => 'sometimes|boolean',
            'variants' => 'sometimes|array',
            'variants.*.id' => 'sometimes|integer',
            'variants.*.variant_name' => 'sometimes|string|max:100|distinct',
            'variants.*.price_override' => 'sometimes|numeric|min:0.01|max:99999999.99',
            'variants.*.stock_qty' => 'sometimes|integer|min:0',
            'variants.*._delete' => 'sometimes|boolean',
        ]);

        $product = Product::findOrFail($id);
        $variantsEnabled = Schema::hasColumn('products', 'has_variants')
            && Schema::hasTable('product_variants');

        $hasVariantsInput = filter_var(
            $request->input('has_variants', false),
            FILTER_VALIDATE_BOOLEAN
        );
        if ($variantsEnabled && $hasVariantsInput) {
            $activeVariants = 0;
            $variantNames = [];
            foreach ($request->input('variants', []) as $index => $variant) {
                if (!empty($variant['_delete'])) {
                    continue;
                }
                $activeVariants++;
                if (trim((string) ($variant['variant_name'] ?? '')) === '') {
                    return redirect()->back()->withInput()->withErrors([
                        "variants.$index.variant_name" => 'Enter a name for each product variant.',
                    ]);
                }
                $normalizedName = strtolower(trim($variant['variant_name']));
                if (in_array($normalizedName, $variantNames, true)) {
                    return redirect()->back()->withInput()->withErrors([
                        "variants.$index.variant_name" => 'Each variant must have a different name.',
                    ]);
                }
                $variantNames[] = $normalizedName;
            }
            if ($activeVariants === 0) {
                return redirect()->back()->withInput()->withErrors([
                    'variants' => 'Add at least one variant before saving this product.',
                ]);
            }
        }

        DB::transaction(function () use ($request, $product, $id, $variantsEnabled) {
            $product->update($request->only([
                'name', 'price', 'cost_price', 'vendor_id', 'inventory_status',
                'signature_product', 'barcode',
            ]));
            $product->description = trim((string) $request->input(
                'description',
                $product->description
            ));
            $product->stock_threshold = $request->input('stock_threshold');
            $product->sr_priority = $request->input('sku', '');
            $product->save();

            if (!$variantsEnabled) {
                return;
            }

            $hasVariants = filter_var(
                $request->input('has_variants', false),
                FILTER_VALIDATE_BOOLEAN
            );
            $product->has_variants = $hasVariants;
            $product->save();

            if (!$hasVariants) {
                ProductVariant::where('product_id', $id)->delete();
                return;
            }

            foreach ($request->input('variants', []) as $variant) {
                $variantId = $variant['id'] ?? null;
                if (!empty($variant['_delete'])) {
                    if ($variantId) {
                        ProductVariant::where('product_id', $id)
                            ->where('id', $variantId)
                            ->delete();
                    }
                    continue;
                }

                $variantData = [
                    'variant_name' => trim($variant['variant_name']),
                    'price_override' => ($variant['price_override'] ?? '') !== ''
                        ? $variant['price_override']
                        : null,
                    'stock_qty' => (int) ($variant['stock_qty'] ?? 0),
                ];

                if ($variantId) {
                    ProductVariant::where('product_id', $id)
                        ->where('id', $variantId)
                        ->update($variantData);
                } else {
                    ProductVariant::create(array_merge(
                        ['product_id' => $id],
                        $variantData
                    ));
                }
            }
        });

        return redirect()
            ->route('product.index')
            ->with('success','Product updated successfully');
    }

    public function productDetails(Request $request, $id){

        $productID = Product::find($id); // finding product ID
        $productName = Product::find($id); // finding product Name

        $vendorName = DB::table('products')
        ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
        ->select('products.*', 'vendors.*', 'vendors.id as v_id')
        ->where('products.id', '=', $id)
        ->first();

        $details = DB::table('products')
        ->leftjoin('inventories', 'inventories.pro_id', '=', 'products.id')
        ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
        ->select('products.*', 'inventories.*', 'vendors.*', 'inventories.id as inv_id')
        ->where('products.id', '=', $id)
        ->orderBy('inventories.date', 'DESC')
        ->paginate(10);

        $variantsReady = Schema::hasTable('product_variants') &&
            Schema::hasTable('product_batches') &&
            Schema::hasColumn('product_batches', 'variant_id');
        $variants = Schema::hasTable('product_variants')
            ? ProductVariant::where('product_id', $id)->orderBy('variant_name', 'asc')->get()
            : collect();
        $variantRestocks = $variantsReady
            ? DB::table('product_batches as pb')
                ->leftJoin('product_variants as pv', 'pv.id', '=', 'pb.variant_id')
                ->where('pb.product_id', $id)
                ->whereNotNull('pb.variant_id')
                ->select('pb.*', 'pv.variant_name')
                ->orderBy('pb.received_date', 'desc')
                ->orderBy('pb.id', 'desc')
                ->paginate(20, ['*'], 'variantPage')
            : null;
        $activeTab = $request->input('tab') === 'variants' ? 'variants' : 'standard';

        return view('product.details',compact(
            'details', 'productID', 'productName', 'vendorName', 'variantsReady',
            'variants', 'variantRestocks', 'activeTab'
        ))
        ->with('i', ($request->input('page', 1) - 1) * 5);
    }

    public function restockVariant(Request $request)
    {
        $this->validate($request, [
            'product_id' => 'required|integer|exists:products,id',
            'variant_id' => 'required|integer|exists:product_variants,id',
            'quantity' => 'required|integer|min:1',
            'batch_code' => 'max:50',
            'expiry_date' => 'date',
            'batch_note' => 'max:255',
        ]);

        if (!Schema::hasTable('product_batches') ||
            !Schema::hasColumn('product_batches', 'variant_id')) {
            return redirect()->back()->with('error', 'Variant stock history is not configured. Run the latest Botkeeping migrations.');
        }

        $productId = (int) $request->input('product_id');
        $variantId = (int) $request->input('variant_id');
        $quantity = (int) $request->input('quantity');
        $batchCode = trim((string) $request->input('batch_code', ''));
        $variant = ProductVariant::where('product_id', $productId)
            ->where('id', $variantId)
            ->first();
        if (!$variant) {
            return redirect()->back()->withInput()->withErrors([
                'variant_id' => 'Choose a variant belonging to this product.',
            ]);
        }
        if ($batchCode !== '' && ProductBatch::where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->where('batch_code', $batchCode)
            ->exists()) {
            return redirect()->back()->withInput()->withErrors([
                'batch_code' => 'This batch code already exists for the selected variant.',
            ]);
        }

        $receivedDate = date('Y-m-d');
        $user = Auth::user();
        DB::transaction(function () use (
            $productId, $variantId, $quantity, $batchCode, $request,
            $receivedDate, $user
        ) {
            $lockedVariant = ProductVariant::where('product_id', $productId)
                ->where('id', $variantId)
                ->lockForUpdate()
                ->first();
            if (!$lockedVariant) {
                throw new \RuntimeException('The selected variant no longer exists.');
            }

            $inventory = new Inventory();
            $inventory->pro_id = $productId;
            $inventory->added_qty = $quantity;
            $inventory->date = $receivedDate;
            $inventory->save();

            $batch = ProductBatch::create(array_merge([
                'product_id' => $productId,
                'variant_id' => $variantId,
                'inventory_id' => $inventory->id,
                'batch_code' => $batchCode !== '' ? $batchCode : 'pending',
                'original_qty' => $quantity,
                'expiry_date' => $request->input('expiry_date') ?: null,
                'received_date' => $receivedDate,
                'note' => $request->input('batch_note') ?: null,
            ], $this->stockAuditAttributes($user)));

            if ($batchCode === '') {
                $batch->batch_code = 'B-' . str_pad($batch->id, 3, '0', STR_PAD_LEFT);
                $batch->save();
            }

            $lockedVariant->increment('stock_qty', $quantity);
        });

        return redirect(url('product/details/' . $productId . '?tab=variants'))
            ->with('success', 'Variant stock restocked and recorded.');
    }

    public function addStock(Request $request, $id){

        $product_ID = Product::find($id); // finding product ID
        return view('product.addstock', compact('product_ID'));
    }

    public function restockInfo($id){

        $product = Product::findOrFail($id);
        $stock = ProductBatch::stockFor($id);

        return response()->json([
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->barcode,
            'current_qty' => $stock['current_qty'],
            'batches' => $stock['batches'],
        ]);
    }

    public function restock(Request $request){

        $this->validate($request, [
            'pro_id' => 'required|exists:products,id',
            'added_qty' => 'required|integer|min:1',
            'expiry_date' => 'date',
            'batch_code' => 'max:50',
            'batch_note' => 'max:255',
        ]);

        $proId = $request->pro_id;
        $batchCode = trim($request->batch_code);

        if($batchCode !== '' && ProductBatch::where('product_id', $proId)->where('batch_code', $batchCode)->exists()){
            return redirect()->back()->withInput()
                ->withErrors(['batch_code' => 'Batch code "'.$batchCode.'" already exists for this product.']);
        }

        $currDate = date('Y-m-d');
        $user = Auth::user();

        DB::transaction(function() use ($request, $proId, $batchCode, $currDate, $user){

            $inventory = new Inventory();
            $inventory->pro_id = $proId;
            $inventory->added_qty = $request->added_qty;
            $inventory->date = $currDate;
            $inventory->save();

            $batchData = [
                'product_id' => $proId,
                'inventory_id' => $inventory->id,
                'batch_code' => $batchCode !== '' ? $batchCode : 'pending',
                'original_qty' => $request->added_qty,
                'expiry_date' => $request->expiry_date ?: null,
                'received_date' => $currDate,
                'note' => $request->batch_note ?: null,
            ];
            $batch = ProductBatch::create(array_merge(
                $batchData,
                $this->stockAuditAttributes($user)
            ));

            if($batchCode === ''){
                $batch->batch_code = 'B-'.str_pad($batch->id, 3, '0', STR_PAD_LEFT);
                $batch->save();
            }
        });

        return redirect()->back()->with('success','Product is successfully restocked');
    }

    public function saveStock(Request $request){

        $date = $request->date;
        $date = date("Y-m-d", strtotime($date) );

        $addToInventory = new Inventory();
        $addToInventory->pro_id = $request->pro_id;
        $addToInventory->added_qty = $request->added_qty;
        $addToInventory->date = $date;
        $addToInventory->save();

        $quantity = (int) $request->input('added_qty', 0);
        if ($quantity > 0 && Schema::hasTable('product_batches')) {
            ProductBatch::create(array_merge([
                'product_id' => (int) $request->pro_id,
                'inventory_id' => $addToInventory->id,
                'batch_code' => 'B-' . str_pad($addToInventory->id, 3, '0', STR_PAD_LEFT),
                'original_qty' => $quantity,
                'received_date' => $date,
            ], $this->stockAuditAttributes(Auth::user())));
        }
        
        return redirect()->back()->with('success','Stock is added successfully');
    }

    public function updateQty(Request $request){

        foreach ($request->invrow as $rowdata) {

            $addedQty = $rowdata['added_qty'];
            $inv_id = $rowdata['inv_id'];

            if(!empty($addedQty)){
                Inventory::where('id',$inv_id)->update(
                    array(
                        'added_qty' => $rowdata['added_qty']
                    )
                );
            ProductBatch::where('inventory_id', $inv_id)->update(['original_qty' => $addedQty]);
            }
        }
        return redirect()->back()->with('success','Stock quantity is successfully updated');
    }

    public function searchProduct(Request $request){

        $search_products = $request->search_products;
        $inventory_status = $request->inventory_status;

        $prod_images = AllImages::where('keys', 'prod_img')
        ->get();

        if($inventory_status == 'All'){
            
            $products = DB::table('products')
            ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
            ->select('products.*', 'vendors.*', 'products.id as id')
            // ->where('products.inventory_status', '=', 'Active')
            // ->where('products.inventory_status', '=', 'Inactive')
            // ->orWhere('products.inventory_status', '=', " ")
            ->orderBy('products.name', 'ASC')
            ->paginate(10);
    
            return view('product.index',compact('products','inventory_status','search_products','prod_images'))
                ->with('i', ($request->input('page', 1) - 1) * 5);

        }elseif($inventory_status){

            $products = DB::table('products')
            ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
            ->select('products.*', 'vendors.*', 'products.id as id')
            ->where('products.inventory_status', '=', $inventory_status)
            ->orderBy('products.name', 'ASC')
            ->paginate(10);
    
            return view('product.index',compact('products','inventory_status','search_products','prod_images'))
                ->with('i', ($request->input('page', 1) - 1) * 5);
        }

        if(!empty($search_products)){
            $products = DB::table('products')
            ->leftjoin('vendors', 'vendors.id', '=', 'products.vendor_id')
            ->select('products.*', 'vendors.*', 'products.id as id')
            ->where('products.name', 'LIKE', "%$search_products%")
            ->orderBy('products.name', 'ASC')
            ->paginate(10);
    
            return view('product.index',compact('products','inventory_status','search_products','prod_images'))
                ->with('i', ($request->input('page', 1) - 1) * 5);
        }
    }
    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (Schema::hasTable('product_recommendations')) {
            DB::table('product_recommendations')
                ->where('product_id', $id)
                ->orWhere('recommended_product_id', $id)
                ->delete();
        }

        if (Schema::hasTable('product_variants')) {
            DB::table('product_variants')->where('product_id', $id)->delete();
        }

        Product::find($id)->delete();

        $images = AllImages::where('foreign_id', $id)
        ->where('keys', 'prod_img')
        ->get();

        foreach($images as $image){

            $image_name = $image->image_name;
            $image_path = public_path().'/uploads/images/'.$image_name;
            
            if(File::exists($image_path)){
                File::delete($image_path);
            }
        }
        
        AllImages::where('foreign_id', $id)
        ->where('keys', 'prod_img')
        ->delete();

        return redirect()
            ->route('product.index')
            ->with('success','Product deleted successfully');
    }

    public function detailsDestroy($id=null){
        Inventory::where('id', '=', $id)->delete();
        ProductBatch::where('inventory_id', '=', $id)->delete();
        return redirect()->back()->with('success','Stock detail is successfully deleted');
    }

    public function imageDelete($id){
        
        $image = AllImages::where('id', $id)->first();

        $image_name = $image->image_name;
        $image_path = public_path().'/uploads/images/'.$image_name;
        
        if(File::exists($image_path)){
            File::delete($image_path);
        }

        AllImages::where('id', $id)
        ->where('keys', 'prod_img')
        ->delete();

        return redirect()->back()->with('success','Image is successfully deleted');
    }

    public function editImage($id){

        $image = AllImages::where('id', $id)
        ->where('keys', 'prod_img')
        ->first();

        return view('product.edit-image',compact('image'));
    }

    public function updateImage(Request $request){

        $this->validate($request, [
            'filename' => 'required',
            'filename.*' => 'image|mimes:jpeg,png,jpg,gif,svg'
        ]);

        $id = $request->id;
        
        // This code will delete the old image store in the directory and replace the new image
        $image = AllImages::where('id', $id)->first();
        $image_name = $image->image_name;
        $image_path = public_path().'/uploads/images/'.$image_name;
        
        if(File::exists($image_path)){
            File::delete($image_path);
        }

        // This code will upload new image and update the old image name in the database
        if($request->hasfile('filename'))
        {
            $image = $request->file('filename');
            $name = strtolower($image->getClientOriginalName());
            $imgname = date('mdYHis').$name;
            $image->move(public_path().'/uploads/images/', $imgname);
        }

        AllImages::where('id', $id)
        ->where('keys', 'prod_img')
        ->update([
            'image_name' => $imgname
        ]);

        return redirect()->route('product.index')
        ->with('success','Product updated successfully');
    }

    public function addImage($id){

        $image = Product::where('id', $id)
        ->first();

        return view('product.add-image',compact('image'));
    }

    public function saveImage(Request $request){

        $id = $request->id;

        $this->validate($request, [
            'filename' => 'required',
            'filename.*' => 'image|mimes:jpeg,png,jpg,gif,svg'
        ]);

        if($request->hasfile('filename'))
        {
            foreach ($request->file('filename') as $image) {
                $name = strtolower($image->getClientOriginalName());
                $imgname = date('mdYHis').$name;
                $image->move(public_path().'/uploads/images/', $imgname);
                $img_names[] = $imgname;
            }
        }
        
        $currDate = date("Y-m-d");

        foreach($img_names as $img_name){

            $addtoImages = new AllImages();
            $addtoImages->image_name = $img_name;
            $addtoImages->foreign_id = $id;
            $addtoImages->keys = 'prod_img';
            $addtoImages->date = $currDate;
            $addtoImages->save();
        }

        return redirect()->route('product.index')
            ->with('success','Image is added successfully');
    }

    private function stockAuditAttributes($user)
    {
        $attributes = [];
        if (Schema::hasColumn('product_batches', 'added_by_name')) {
            $attributes['added_by_name'] = $user && isset($user->name) && trim((string) $user->name) !== ''
                ? trim((string) $user->name)
                : null;
        }
        if (Schema::hasColumn('product_batches', 'added_by_role')) {
            $attributes['added_by_role'] = $user && isset($user->role)
                ? (string) $user->role
                : null;
        }
        if (Schema::hasColumn('product_batches', 'added_by_uid')) {
            $attributes['added_by_uid'] = $user ? (string) $user->id : null;
        }

        return $attributes;
    }
}
