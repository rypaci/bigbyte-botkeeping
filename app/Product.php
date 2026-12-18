<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $table = 'products';
    
    public $fillable = ['name', 'description', 'price', 'inventory_status', 'vendor_id', 'sr_priority', 'cost_price', 'stock_threshold', 'barcode', 'signature_product', 'has_variants'];

    public function variants()
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

        /**
         * Active signature products whose remaining stock is zero or at/below their stock threshold,
         * lowest remaining quantity first.
         */
        public static function signatureProductStocks()
        {
            $products = \DB::table('products as prod')
                ->where('prod.inventory_status', 'Active')
                ->where('prod.signature_product', 'Yes')
                ->select(
                    'prod.id',
                    'prod.name',
                    'prod.stock_threshold',
                    \DB::raw('(SELECT COALESCE(SUM(inv.added_qty), 0) FROM inventories inv WHERE inv.pro_id = prod.id) as total_stock'),
                    \DB::raw('(SELECT COALESCE(SUM(poss.qty), 0) FROM p_o_s_soldstocks poss WHERE poss.product_id = prod.id) as total_soldstock')
                )
                ->orderBy('prod.name', 'ASC')
                ->get();

            $stocks = [];
            foreach ($products as $product) {
                $remaining = (int) $product->total_stock - (int) $product->total_soldstock;
                $stocks[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'qty' => $remaining,
                    'status' => $remaining <= 0 ? 'Out of stock' : 'In stock',
                ];
            }

            return $stocks;
        }
}