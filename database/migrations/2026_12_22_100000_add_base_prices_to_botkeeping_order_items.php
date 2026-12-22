<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddBasePricesToBotkeepingOrderItems extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('botkeeping_order_items')) {
            return;
        }

        Schema::table('botkeeping_order_items', function (Blueprint $table) {
            if (!Schema::hasColumn('botkeeping_order_items', 'base_unit_price')) {
                $table->decimal('base_unit_price', 12, 2)->nullable();
            }
            if (!Schema::hasColumn('botkeeping_order_items', 'base_line_total')) {
                $table->decimal('base_line_total', 12, 2)->nullable();
            }
        });

        DB::table('botkeeping_order_items')
            ->whereNull('base_unit_price')
            ->update(['base_unit_price' => DB::raw('unit_price')]);
        DB::table('botkeeping_order_items')
            ->whereNull('base_line_total')
            ->update(['base_line_total' => DB::raw('line_total')]);

        if (!Schema::hasTable('botkeeping_orders') ||
            !Schema::hasColumn('botkeeping_orders', 'price_override')) {
            return;
        }

        foreach (DB::table('botkeeping_orders')->whereNotNull('price_override')->get(['firestore_order_id', 'price_override']) as $order) {
            $items = DB::table('botkeeping_order_items')
                ->where('firestore_order_id', $order->firestore_order_id)
                ->orderBy('id')
                ->get(['id', 'quantity', 'base_line_total']);
            if (count($items) === 0) {
                continue;
            }

            $baseCents = 0;
            foreach ($items as $item) {
                $baseCents += (int) round((float) $item->base_line_total * 100);
            }
            $weightsTotal = $baseCents;
            if ($weightsTotal <= 0) {
                foreach ($items as $item) {
                    $weightsTotal += max(1, (int) $item->quantity);
                }
            }

            $targetCents = (int) round((float) $order->price_override * 100);
            $remainingCents = $targetCents;
            foreach ($items as $index => $item) {
                $weight = $baseCents > 0
                    ? (int) round((float) $item->base_line_total * 100)
                    : max(1, (int) $item->quantity);
                $lineCents = $index === count($items) - 1
                    ? $remainingCents
                    : (int) round($targetCents * $weight / $weightsTotal);
                $remainingCents -= $lineCents;
                $quantity = max(1, (int) $item->quantity);
                DB::table('botkeeping_order_items')->where('id', $item->id)->update([
                    'line_total' => $lineCents / 100,
                    'unit_price' => round(($lineCents / 100) / $quantity, 2),
                ]);
            }
        }
    }

    public function down()
    {
        if (!Schema::hasTable('botkeeping_order_items')) {
            return;
        }

        if (Schema::hasColumn('botkeeping_order_items', 'base_unit_price')) {
            DB::table('botkeeping_order_items')->whereNotNull('base_unit_price')
                ->update(['unit_price' => DB::raw('base_unit_price')]);
        }
        if (Schema::hasColumn('botkeeping_order_items', 'base_line_total')) {
            DB::table('botkeeping_order_items')->whereNotNull('base_line_total')
                ->update(['line_total' => DB::raw('base_line_total')]);
        }

        Schema::table('botkeeping_order_items', function (Blueprint $table) {
            foreach (['base_unit_price', 'base_line_total'] as $column) {
                if (Schema::hasColumn('botkeeping_order_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
}
