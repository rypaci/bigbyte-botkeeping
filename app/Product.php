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
                ->select('prod.id', 'prod.name', 'prod.stock_threshold')
                ->orderBy('prod.name', 'ASC')
                ->get();

            $stocks = [];
            foreach ($products as $product) {
                $remaining = (int) self::plainAvailableStock($product->id);
                $stocks[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'qty' => $remaining,
                    'status' => $remaining <= 0 ? 'Out of stock' : 'In stock',
                ];
            }

            return $stocks;
        }

        /**
         * Remaining stock of the plain product (not a size variant): inventory added, less POS
         * sales, completed online orders and open reservations that were not for a variant.
         * Variant sales draw from product_variants.stock_qty instead.
         * Pass $excludedSalesId to ignore one POS sale's rows (when editing that sale).
         */
        public static function plainAvailableStock($productId, $excludedSalesId = null)
        {
            $added = (float) \DB::table('inventories')->where('pro_id', $productId)->sum('added_qty');

            $posSoldQuery = \DB::table('p_o_s_soldstocks')->where('product_id', $productId);
            self::whereNoVariant($posSoldQuery, 'p_o_s_soldstocks');
            if ($excludedSalesId !== null) {
                $posSoldQuery->where('sales_id', '<>', $excludedSalesId);
            }
            $posSold = (float) $posSoldQuery->sum('qty');

            $reserved = 0;
            if (\Schema::hasTable('inventory_order_reservations')) {
                $reservedQuery = \DB::table('inventory_order_reservations')->where('product_id', $productId);
                self::whereNoVariant($reservedQuery, 'inventory_order_reservations');
                $reserved = (float) $reservedQuery->sum('quantity');
            }

            return $added - $posSold - self::plainOrderDeductedQty($productId) - $reserved;
        }

        /**
         * Completed online-order quantity taken from the plain product. inventory_order_deductions
         * has no variant_id and records sized items under the parent product too, so subtract the
         * sized order items of those same orders.
         */
        public static function plainOrderDeductedQty($productId)
        {
            if (!\Schema::hasTable('inventory_order_deductions')) {
                return 0;
            }
            $deducted = (float) \DB::table('inventory_order_deductions')->where('product_id', $productId)->sum('quantity');

            if ($deducted > 0 && \Schema::hasTable('botkeeping_order_items')
                && \Schema::hasColumn('botkeeping_order_items', 'variant_id')) {
                $variantQty = (float) \DB::table('botkeeping_order_items')
                    ->where('product_id', $productId)
                    ->whereNotNull('variant_id')
                    ->whereIn('firestore_order_id', function ($query) use ($productId) {
                        $query->select('order_id')->from('inventory_order_deductions')->where('product_id', $productId);
                    })
                    ->sum('quantity');
                $deducted -= $variantQty;
            }

            return max(0, $deducted);
        }

        /**
         * SQL expression for the plain product's used-up quantity (the SQL counterpart of
         * plainAvailableStock: remaining = total added - this). $alias is the products table alias.
         */
        public static function plainSoldQtySql($alias = 'prod')
        {
            $posVariant = \Schema::hasColumn('p_o_s_soldstocks', 'variant_id') ? ' AND ps_plain.variant_id IS NULL' : '';
            $sql = "(SELECT COALESCE(SUM(ps_plain.qty), 0) FROM p_o_s_soldstocks ps_plain WHERE ps_plain.product_id = {$alias}.id{$posVariant})";

            if (\Schema::hasTable('inventory_order_deductions')) {
                $sql .= " + (SELECT COALESCE(SUM(od_plain.quantity), 0) FROM inventory_order_deductions od_plain WHERE od_plain.product_id = {$alias}.id)";
                if (\Schema::hasTable('botkeeping_order_items') && \Schema::hasColumn('botkeeping_order_items', 'variant_id')) {
                    $sql .= " - (SELECT COALESCE(SUM(oi_plain.quantity), 0) FROM botkeeping_order_items oi_plain"
                        . " WHERE oi_plain.product_id = {$alias}.id AND oi_plain.variant_id IS NOT NULL"
                        . " AND oi_plain.firestore_order_id IN (SELECT od_v.order_id FROM inventory_order_deductions od_v WHERE od_v.product_id = {$alias}.id))";
                }
            }

            if (\Schema::hasTable('inventory_order_reservations')) {
                $resVariant = \Schema::hasColumn('inventory_order_reservations', 'variant_id') ? ' AND res_plain.variant_id IS NULL' : '';
                $sql .= " + (SELECT COALESCE(SUM(res_plain.quantity), 0) FROM inventory_order_reservations res_plain WHERE res_plain.product_id = {$alias}.id{$resVariant})";
            }

            return '(' . $sql . ')';
        }

        private static function whereNoVariant($query, $table)
        {
            if (\Schema::hasColumn($table, 'variant_id')) {
                $query->whereNull('variant_id');
            }
            return $query;
        }
}