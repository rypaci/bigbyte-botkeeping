{{-- */ $expiry_notices = \App\ProductBatch::expiringNotices(); $signature_stocks = \App\Product::signatureProductStocks(); /* --}}
@if (count($expiry_notices) > 0 || count($signature_stocks) > 0)
<div class="alert alert-warning alert-product expiry-notice">
    <div class="row">
        <div class="col-md-7">
            @if (count($expiry_notices) == 0)
            <p><strong><i class="fa fa-exclamation-triangle"></i> Expiry warning:</strong> No expired or expiring batches.</p>
            @else
            <p><strong><i class="fa fa-exclamation-triangle"></i> Expiry warning:</strong>
                {{ count($expiry_notices) }} batch(es) are expired or will expire within {{ \App\ProductBatch::EXPIRY_WARNING_MONTHS }} months.</p>
            <table class="table table-condensed" style="background: #fff; color: #333; margin: 10px 0 0; width: 100%;">
                <tr>
                    <th>Product</th>
                    <th>Batch</th>
                    <th style="text-align: right;">Remaining Qty</th>
                    <th>Expiry</th>
                    <th>Status</th>
                    <th style="text-align: center;">Action</th>
                </tr>
                @foreach ($expiry_notices as $notice)
                <tr>
                    <td>{{ $notice['product_name'] }}</td>
                    <td>{{ $notice['batch_code'] }}</td>
                    <td align="right">{{ $notice['qty'] }}</td>
                    <td>{{ $notice['expiry_date'] }}</td>
                    <td>
                        @if ($notice['status'] == 'Expired')
                            <span class="label label-danger">Expired</span>
                        @else
                            <span class="label label-warning">Expires in {{ $notice['days_left'] }} day(s)</span>
                        @endif
                    </td>
                    <td align="center">
                        <form method="POST" action="{{ url('point-of-sale/expiry-notice/'.$notice['id'].'/sold') }}" style="margin: 0;"
                            onsubmit="return confirm('Mark this batch as sold? It will be taken off this list. Its stock quantity will not be changed.');">
                            {{ csrf_field() }}
                            <button type="submit" class="btn btn-success btn-xs" title="Mark as sold and take off this list"><i class="fa fa-check"></i> Sold</button>
                        </form>
                    </td>
                </tr>
                @endforeach
            </table>
            @endif
        </div>
        <div class="col-md-5">
            <p><strong><i class="fa fa-star"></i> Signature products</strong></p>
            <div style="max-height: 220px; overflow-y: auto; margin: 10px 0 0;">
                <table class="table table-condensed" style="background: #fff; color: #333; margin: 0; width: 100%;">
                    <tr>
                        <th>Product</th>
                        <th style="text-align: right;">Stocks Qty</th>
                        <th>Status</th>
                    </tr>
                    @forelse ($signature_stocks as $stock)
                    <tr>
                        <td>{{ $stock['product_name'] }}</td>
                        <td align="right">{{ $stock['qty'] }}</td>
                        <td>
                            @if ($stock['status'] == 'Out of stock')
                                <span class="label label-danger">Out of stock</span>
                            @else
                                <span class="label label-success">In stock</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="3" align="center" style="color: #777;">No signature products.</td>
                    </tr>
                    @endforelse
                </table>
            </div>
        </div>
    </div>
</div>
@endif
