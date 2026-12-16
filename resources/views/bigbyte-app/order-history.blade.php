@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Bigbyte App Order History</h1>
        <p>Completed customer and subscriber orders received from the Bigbyte app.</p>
    </section>

    <section class="content">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Completed Orders</h3>
                @if($tablesReady)
                    <span class="label label-success">{{ number_format($orders->total()) }}</span>
                @endif
            </div>
            <div class="box-body">
                @if(!$tablesReady)
                    <div class="alert alert-warning">
                        The Bigbyte app order tables are not available yet. Run the Botkeeping order-table migration to enable this history.
                    </div>
                @elseif($orders->count() === 0)
                    <div class="text-center" style="padding: 40px 15px;">
                        <i class="fa fa-shopping-bag" style="font-size: 36px; color: #9aa4af;"></i>
                        <h4>No completed app orders yet</h4>
                        <p class="text-muted">Orders appear here after a customer confirms receipt in the Bigbyte app.</p>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Order</th>
                                    <th>Customer</th>
                                    <th>Items</th>
                                    <th>Fulfillment</th>
                                    <th class="text-right">Total</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($orders as $order)
                                    <tr>
                                        <td>
                                            <strong>#{{ $order->order_number }}</strong><br>
                                            <small class="text-muted">
                                                {{ \Carbon\Carbon::parse($order->ordered_at, 'Asia/Manila')->format('M d, Y h:i A') }}
                                            </small>
                                        </td>
                                        <td>
                                            <strong>{{ $order->customer_name }}</strong><br>
                                            <small class="text-muted">{{ $order->customer_email ?: 'No email provided' }}</small>
                                        </td>
                                        <td>
                                            @if(isset($itemsByOrder[$order->firestore_order_id]))
                                                <ul class="list-unstyled" style="margin-bottom: 0;">
                                                    @foreach($itemsByOrder[$order->firestore_order_id] as $item)
                                                        <li>
                                                            {{ $item->quantity }} &times; {{ $item->product_name }}
                                                            <small class="text-muted">(&#8369;{{ number_format($item->line_total, 2) }})</small>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @else
                                                <span class="text-muted">No item details</span>
                                            @endif
                                        </td>
                                        <td>{{ ucfirst($order->fulfillment) }}</td>
                                        <td class="text-right">&#8369;{{ number_format($order->total, 2) }}</td>
                                        <td><span class="label label-success">Delivered</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="text-center">
                        {!! $orders->render() !!}
                    </div>
                @endif
            </div>
        </div>
    </section>
</div>
@endsection
