<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    protected $table = 'product_variants';

    public $fillable = ['product_id', 'variant_name', 'price_override', 'stock_qty'];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
