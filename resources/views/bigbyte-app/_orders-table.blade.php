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
                    <td>
                        <span class="label label-{{ $order->status === 'delivered' ? 'success' : 'primary' }}">
                            {{ ucwords(str_replace('_', ' ', $order->status)) }}
                        </span>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="text-center">
    {!! $orders->render() !!}
</div>
