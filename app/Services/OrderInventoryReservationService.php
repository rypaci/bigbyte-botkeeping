<?php

namespace App\Services;

use DB;
use RuntimeException;
use Schema;

class OrderInventoryReservationService
{
    public function isAvailable()
    {
        return Schema::hasTable('inventory_order_reservations') &&
            Schema::hasTable('botkeeping_order_items') &&
            Schema::hasTable('botkeeping_orders');
    }

    /** Reserve the current order item quantities. Caller owns the transaction. */
    public function reserve($orderId)
    {
        $this->requireTables();
        $items = DB::table('botkeeping_order_items')
            ->where('firestore_order_id', $orderId)
            ->orderBy('product_id')->orderBy('id')->lockForUpdate()->get();
        if (!$items || count($items) === 0) {
            throw new RuntimeException('This order has no items to reserve.');
        }

        $productIds = [];
        foreach ($items as $item) {
            if ((int) $item->product_id < 1 || (int) $item->quantity < 1) {
                throw new RuntimeException('The order contains an invalid product quantity.');
            }
            $productIds[] = (int) $item->product_id;
        }
        $productIds = array_values(array_unique($productIds));
        sort($productIds);
        foreach ($productIds as $productId) {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            if (!$product) {
                throw new RuntimeException('An ordered product no longer exists.');
            }
        }

        $reservedProducts = [];
        foreach (DB::table('inventory_order_reservations')
            ->where('order_id', '<>', $orderId)->whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('SUM(quantity) as quantity'))
            ->groupBy('product_id')->get() as $reservation) {
            $reservedProducts[(int) $reservation->product_id] = (int) $reservation->quantity;
        }
        $variantIds = [];
        foreach ($items as $item) {
            if (!empty($item->variant_id)) {
                $variantIds[] = (int) $item->variant_id;
            }
        }
        $reservedVariants = [];
        if (!empty($variantIds)) {
            foreach (DB::table('inventory_order_reservations')
                ->where('order_id', '<>', $orderId)->whereIn('variant_id', array_values(array_unique($variantIds)))
                ->select('variant_id', DB::raw('SUM(quantity) as quantity'))
                ->groupBy('variant_id')->get() as $reservation) {
                $reservedVariants[(int) $reservation->variant_id] = (int) $reservation->quantity;
            }
        }

        $productQuantities = [];
        $variantQuantities = [];
        foreach ($items as $item) {
            $pid = (int) $item->product_id;
            $qty = (int) $item->quantity;
            $productQuantities[$pid] = isset($productQuantities[$pid]) ? $productQuantities[$pid] + $qty : $qty;
            if (!empty($item->variant_id)) {
                $vid = (int) $item->variant_id;
                $variantQuantities[$vid] = isset($variantQuantities[$vid]) ? $variantQuantities[$vid] + $qty : $qty;
            }
        }

        foreach ($productQuantities as $productId => $quantity) {
            $added = (int) DB::table('inventories')->where('pro_id', $productId)->sum('added_qty');
            $posSold = (int) DB::table('p_o_s_soldstocks')->where('product_id', $productId)->sum('qty');
            $orderSold = Schema::hasTable('inventory_order_deductions')
                ? (int) DB::table('inventory_order_deductions')->where('product_id', $productId)->sum('quantity') : 0;
            $available = $added - $posSold - $orderSold - (isset($reservedProducts[$productId]) ? $reservedProducts[$productId] : 0);
            if ($available < $quantity) {
                $product = DB::table('products')->where('id', $productId)->first();
                throw new RuntimeException('Not enough stock for ' . ($product ? $product->name : 'product #' . $productId) . '. Available: ' . max(0, $available) . '. This order needs ' . $quantity . '.');
            }
        }
        foreach ($variantQuantities as $variantId => $quantity) {
            $variant = DB::table('product_variants')->where('id', $variantId)->lockForUpdate()->first();
            if (!$variant) {
                throw new RuntimeException('An ordered size variant no longer exists.');
            }
            $posVariantSold = Schema::hasColumn('p_o_s_soldstocks', 'variant_id')
                ? (int) DB::table('p_o_s_soldstocks')->where('variant_id', $variantId)->sum('qty') : 0;
            $available = (int) $variant->stock_qty - $posVariantSold -
                (isset($reservedVariants[$variantId]) ? $reservedVariants[$variantId] : 0);
            if ($available < $quantity) {
                throw new RuntimeException('Not enough stock for ' . $variant->variant_name . '. Available: ' . max(0, $available) . '. This order needs ' . $quantity . '.');
            }
        }

        DB::table('inventory_order_reservations')->where('order_id', $orderId)->delete();
        $now = date('Y-m-d H:i:s');
        foreach ($items as $item) {
            DB::table('inventory_order_reservations')->insert([
                'order_id' => $orderId,
                'order_item_id' => (int) $item->id,
                'product_id' => (int) $item->product_id,
                'variant_id' => !empty($item->variant_id) ? (int) $item->variant_id : null,
                'quantity' => (int) $item->quantity,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function release($orderId)
    {
        if (Schema::hasTable('inventory_order_reservations')) {
            DB::table('inventory_order_reservations')->where('order_id', $orderId)->delete();
        }
    }

    /** Convert the hold into completed deductions. Caller owns the transaction. */
    public function finalize($orderId)
    {
        $this->requireTables();
        if (!Schema::hasTable('inventory_order_deductions')) {
            throw new RuntimeException('The order stock deduction migration has not been applied.');
        }
        if (DB::table('inventory_order_deductions')->where('order_id', $orderId)->exists()) {
            $this->release($orderId);
            return;
        }

        $itemCount = DB::table('botkeeping_order_items')->where('firestore_order_id', $orderId)->count();
        $reservationCount = DB::table('inventory_order_reservations')->where('order_id', $orderId)->count();
        if ($itemCount === 0) {
            throw new RuntimeException('The order has no saved items to complete.');
        }
        if ($reservationCount !== $itemCount) {
            // Support orders that were already in progress when reservations were introduced.
            $this->reserve($orderId);
        }

        $items = DB::table('botkeeping_order_items')->where('firestore_order_id', $orderId)->get();
        $quantities = [];
        $variantQuantities = [];
        foreach ($items as $item) {
            $pid = (int) $item->product_id;
            $qty = (int) $item->quantity;
            $quantities[$pid] = isset($quantities[$pid]) ? $quantities[$pid] + $qty : $qty;
            if (!empty($item->variant_id)) {
                $vid = (int) $item->variant_id;
                $variantQuantities[$vid] = isset($variantQuantities[$vid]) ? $variantQuantities[$vid] + $qty : $qty;
            }
        }
        $productIds = array_keys($quantities);
        sort($productIds);
        foreach ($productIds as $productId) {
            DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            $added = (int) DB::table('inventories')->where('pro_id', $productId)->sum('added_qty');
            $posSold = (int) DB::table('p_o_s_soldstocks')->where('product_id', $productId)->sum('qty');
            $orderSold = (int) DB::table('inventory_order_deductions')->where('product_id', $productId)->sum('quantity');
            $ownReserved = (int) DB::table('inventory_order_reservations')->where('order_id', $orderId)->where('product_id', $productId)->sum('quantity');
            if ($added - $posSold - $orderSold - $ownReserved < 0 || $ownReserved < $quantities[$productId]) {
                throw new RuntimeException('The stock reservation for this order is missing or no longer valid. Contact the farm operator before completing it.');
            }
        }
        foreach ($variantQuantities as $variantId => $quantity) {
            $variant = DB::table('product_variants')->where('id', $variantId)->lockForUpdate()->first();
            $ownReserved = (int) DB::table('inventory_order_reservations')->where('order_id', $orderId)->where('variant_id', $variantId)->sum('quantity');
            if (!$variant || (int) $variant->stock_qty < $quantity || $ownReserved < $quantity) {
                throw new RuntimeException('The stock reservation for one of the sized items is missing or no longer valid. Contact the farm operator before completing it.');
            }
        }
        $now = date('Y-m-d H:i:s');
        foreach ($quantities as $productId => $quantity) {
            DB::table('inventory_order_deductions')->insert([
                'order_id' => $orderId, 'product_id' => $productId, 'quantity' => $quantity,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach ($variantQuantities as $variantId => $quantity) {
            DB::table('product_variants')->where('id', $variantId)->decrement('stock_qty', $quantity);
        }
        $this->release($orderId);
    }

    private function requireTables()
    {
        if (!$this->isAvailable() || !Schema::hasTable('products') ||
            !Schema::hasTable('inventories') || !Schema::hasTable('p_o_s_soldstocks')) {
            throw new RuntimeException('Order stock reservations are not configured. Apply the latest inventory reservation migration.');
        }
    }
}
