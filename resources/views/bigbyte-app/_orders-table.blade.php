<div class="table-responsive">
    <table class="table table-bordered table-striped table-hover">
        <thead>
            <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Items</th>
                <th>Fulfillment</th>
                <th>Payment</th>
                <th class="text-right">Total</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($orders as $order)
                <?php
                    $status = strtolower($order->status);
                    $isPickup = strtolower($order->fulfillment) === 'pickup';
                    $paymentMethod = isset($order->payment_method) && $order->payment_method !== ''
                        ? strtolower($order->payment_method)
                        : '';
                    $isCashPickup = $isPickup && $paymentMethod === 'cash';
                    $statusLabels = [
                        'submitted' => 'Pending farm operator confirmation',
                        'approved' => isset($order->order_source) && $order->order_source === 'walk_in'
                            ? 'Payment proof needed'
                            : 'Awaiting item photo',
                        'item_photo_sent' => $isCashPickup ? 'Cash due at pickup' : 'Payment needed',
                        'payment_submitted' => 'Payment submitted · awaiting confirmation',
                        'payment_received' => 'Payment received',
                        'delivery_fee_requested' => 'Delivery fee sent · payment needed',
                        'delivery_payment_submitted' => 'Delivery payment submitted · awaiting confirmation',
                        'delivery_payment_received' => 'Delivery payment received',
                        'out_for_delivery' => $isPickup ? 'Ready for pickup' : 'Out for delivery',
                        'delivered' => $isPickup ? 'Picked up' : 'Delivered',
                        'rejected' => 'Rejected',
                        'cancelled' => 'Cancelled',
                    ];
                    $statusClass = in_array($status, ['delivered', 'payment_received', 'delivery_payment_received'], true)
                        ? 'success'
                        : (in_array($status, ['rejected', 'cancelled'], true)
                            ? 'danger'
                            : (in_array($status, ['submitted', 'item_photo_sent', 'payment_submitted', 'delivery_fee_requested', 'delivery_payment_submitted'], true)
                                ? 'warning'
                                : 'primary'));
                ?>
                <tr>
                    <td>
                        <strong>#{{ $order->order_number }}</strong><br>
                        <small class="text-muted">
                            {{ \Carbon\Carbon::parse($order->ordered_at, 'Asia/Manila')->format('M d, Y h:i A') }}
                        </small>
                    </td>
                    <td>
                        <strong>{{ $order->customer_name }}</strong><br>
                        <span class="label label-{{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'info' : 'default' }}">
                            {{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'Walk-in' : 'App order' }}
                        </span><br>
                        <small class="text-muted">
                            {{ $order->customer_email ?: 'No email provided' }}<br>
                            {{ isset($order->customer_phone) && $order->customer_phone !== '' ? $order->customer_phone : 'No contact number provided' }}
                        </small>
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
                    <td>
                        {{ $paymentMethod === 'cash' ? 'Cash on pickup' : ($paymentMethod === 'gcash' ? 'GCash QR' : 'Payment method not recorded') }}
                        @if(isset($order->delivery_fee_amount) && $order->delivery_fee_amount !== null)
                            <br><small class="text-muted">Delivery: &#8369;{{ number_format($order->delivery_fee_amount, 2) }}</small>
                        @endif
                    </td>
                    <td class="text-right">&#8369;{{ number_format($order->total, 2) }}</td>
                    <td>
                        <span class="label label-{{ $statusClass }}">
                            {{ isset($statusLabels[$status]) ? $statusLabels[$status] : ucwords(str_replace('_', ' ', $status)) }}
                        </span>
                    </td>
                    <td style="white-space: nowrap;">
                        <div role="group" aria-label="Order actions" style="display: inline-flex; align-items: center; gap: 4px;">
                            <a class="btn btn-info btn-xs"
                               href="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id)) }}"
                               title="View order">
                                <i class="fa fa-eye"></i> View
                            </a>
                            @if($showCancel)
                                <form method="POST"
                                      action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/cancel') }}"
                                      style="display: inline-block; margin: 0;"
                                      onsubmit="return confirm('Cancel order #{{ $order->order_number }}?');">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-danger btn-xs" title="Cancel order">
                                        <i class="fa fa-times"></i> Cancel
                                    </button>
                                </form>
                            @endif
                            @if(isset($showDelete) && $showDelete)
                                <form method="POST"
                                      action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/delete') }}"
                                      style="display: inline-block; margin: 0;"
                                      onsubmit="return confirm('Permanently delete completed order #{{ $order->order_number }}? Its stock ledger entries will remain.');">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-danger btn-xs" title="Delete completed order">
                                        <i class="fa fa-trash"></i> Delete
                                    </button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="text-center">
    {!! $orders->render() !!}
</div>
