<?php

namespace App;

use DB;
use Illuminate\Database\Eloquent\Model;

class ProductBatch extends Model
{
    // Batches are flagged this many months before their expiry date.
    const EXPIRY_WARNING_MONTHS = 3;

    protected $table = 'product_batches';

    public $fillable = ['product_id', 'variant_id', 'inventory_id', 'batch_code', 'original_qty', 'expiry_date', 'mfg_date', 'received_date', 'note', 'added_by_name', 'added_by_role', 'added_by_uid'];

    public static function warningDate()
    {
        return date('Y-m-d', strtotime('+'.self::EXPIRY_WARNING_MONTHS.' months'));
    }

    public static function statusFor($expiryDate)
    {
        if (!$expiryDate) {
            return 'Good';
        }
        if ($expiryDate < date('Y-m-d')) {
            return 'Expired';
        }
        if ($expiryDate <= self::warningDate()) {
            return 'Expiring Soon';
        }
        return 'Good';
    }

    public static function posBatchLinkReady()
    {
        return \Schema::hasColumn('p_o_s_soldstocks', 'batch_id');
    }

    public static function noticeDismissReady()
    {
        return \Schema::hasColumn('product_batches', 'notice_dismissed_at') &&
            \Schema::hasColumn('product_batches', 'notice_remarks');
    }

    /**
     * Batches of a product in FEFO order with their remaining quantity.
     * POS sale lines linked to a batch (batch_id) come off that batch. Unlinked sales
     * use stock added before batches existed first, then batches in FEFO order
     * (first expiry, first out). legacy_qty is what is left of that unbatched stock.
     * Pass $excludedSalesId to ignore one POS sale's rows (when editing that sale).
     */
    public static function stockFor($productId, $excludedSalesId = null)
    {
        $added = (int) DB::table('inventories')->where('pro_id', $productId)->sum('added_qty');
        $soldQuery = DB::table('p_o_s_soldstocks')->where('product_id', $productId);
        if ($excludedSalesId !== null) {
            $soldQuery->where('sales_id', '<>', $excludedSalesId);
        }
        $sold = (int) $soldQuery->sum('qty');

        $linked = [];
        if (self::posBatchLinkReady()) {
            $linkedQuery = DB::table('p_o_s_soldstocks')->where('product_id', $productId)->whereNotNull('batch_id');
            if ($excludedSalesId !== null) {
                $linkedQuery->where('sales_id', '<>', $excludedSalesId);
            }
            foreach ($linkedQuery->groupBy('batch_id')->select('batch_id', DB::raw('SUM(qty) as qty'))->get() as $row) {
                $linked[(int) $row->batch_id] = (int) $row->qty;
            }
        }

        $batches = self::where('product_id', $productId)
            ->orderByRaw('expiry_date IS NULL, expiry_date ASC, received_date ASC, id ASC')
            ->get();

        $unlinkedSold = max(0, $sold - array_sum($linked));
        $legacy = max(0, $added - (int) $batches->sum('original_qty'));
        $toAllocate = max(0, $unlinkedSold - $legacy);

        $rows = [];
        foreach ($batches as $batch) {
            $linkedQty = isset($linked[$batch->id]) ? $linked[$batch->id] : 0;
            $left = max(0, $batch->original_qty - $linkedQty);
            $take = min($left, $toAllocate);
            $toAllocate -= $take;

            $rows[] = [
                'id' => $batch->id,
                'batch_code' => $batch->batch_code,
                'qty' => $left - $take,
                'original_qty' => $batch->original_qty,
                'expiry_date' => $batch->expiry_date,
                'mfg_date' => $batch->mfg_date,
                'status' => self::statusFor($batch->expiry_date),
                'received_date' => $batch->received_date,
                'notice_dismissed' => !empty($batch->notice_dismissed_at),
            ];
        }

        return [
            'current_qty' => $added - $sold,
            'legacy_qty' => max(0, $legacy - $unlinkedSold),
            'batches' => $rows,
        ];
    }

    /**
     * Batches of active products that still have stock and are expired or
     * within the warning window, soonest expiry first. Batches a user
     * marked as sold are left out.
     */
    public static function expiringNotices()
    {
        $products = DB::table('product_batches as pb')
            ->join('products as prod', 'prod.id', '=', 'pb.product_id')
            ->where('prod.inventory_status', 'Active')
            ->whereNotNull('pb.expiry_date')
            ->where('pb.expiry_date', '<=', self::warningDate())
            ->groupBy('prod.id', 'prod.name')
            ->select('prod.id', 'prod.name')
            ->get();

        $notices = [];
        foreach ($products as $product) {
            $stock = self::stockFor($product->id);
            foreach ($stock['batches'] as $batch) {
                if ($batch['qty'] > 0 && $batch['status'] !== 'Good' && !$batch['notice_dismissed']) {
                    $batch['product_id'] = $product->id;
                    $batch['product_name'] = $product->name;
                    $batch['days_left'] = (int) floor((strtotime($batch['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
                    $notices[] = $batch;
                }
            }
        }

        usort($notices, function ($a, $b) {
            return strcmp($a['expiry_date'], $b['expiry_date']);
        });

        return $notices;
    }
}
