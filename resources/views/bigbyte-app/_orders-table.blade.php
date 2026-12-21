<div class="table-responsive orders-table-responsive">
    <table class="table table-bordered table-striped table-hover bigbyte-orders-table">
        <thead>
            <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Items</th>
                <th>Fulfillment</th>
                <th>Payment</th>
                <th class="text-right">Total</th>
                <th style="min-width: 120px; padding-right: 16px;">Status</th>
                <th style="min-width: 160px; padding-left: 18px;">Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($orders as $order)
                <?php
                    $status = isset($order->status) && $order->status !== ''
                        ? strtolower((string) $order->status)
                        : 'unknown';
                    $baseTotal = 0;
                    if (isset($itemsByOrder[$order->firestore_order_id])) {
                        foreach ($itemsByOrder[$order->firestore_order_id] as $orderItem) {
                            $baseTotal += (float) $orderItem->line_total;
                        }
                    }
                    $fulfillment = isset($order->fulfillment)
                        ? strtolower((string) $order->fulfillment)
                        : '';
                    $isPickup = $fulfillment === 'pickup';
                    $orderNumber = isset($order->order_number) ? $order->order_number : '—';
                    $paymentMethod = isset($order->payment_method) && $order->payment_method !== ''
                        ? strtolower($order->payment_method)
                        : '';
                    $customerName = isset($order->customer_name) && $order->customer_name !== ''
                        ? $order->customer_name
                        : 'Customer';
                    $customerEmail = isset($order->customer_email) && $order->customer_email !== ''
                        ? $order->customer_email
                        : 'No email provided';
                    $orderedAt = null;
                    if (isset($order->ordered_at) && $order->ordered_at !== '') {
                        try {
                            $orderedAt = \Carbon\Carbon::parse($order->ordered_at, 'Asia/Manila');
                        } catch (\Exception $error) {
                            $orderedAt = null;
                        }
                    }
                    $bookingDate = null;
                    if (isset($order->booking_date) && $order->booking_date !== '') {
                        try {
                            $bookingDate = \Carbon\Carbon::parse($order->booking_date, 'Asia/Manila');
                        } catch (\Exception $error) {
                            $bookingDate = null;
                        }
                    }
                    $bookingTime = null;
                    if (isset($order->booking_time) && $order->booking_time !== '') {
                        try {
                            $bookingTime = \Carbon\Carbon::parse($order->booking_time)->format('h:i A');
                        } catch (\Exception $error) {
                            $bookingTime = null;
                        }
                    }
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
                        <strong>#{{ $orderNumber }}</strong><br>
                        <small class="text-muted">
                            @if($orderedAt)
                                {{ $orderedAt->format('M d, Y') }}<br>{{ $orderedAt->format('h:i A') }}
                            @else
                                Date unavailable
                            @endif
                            @if($bookingDate)
                                <br><span class="label label-success" style="display: inline-block; margin-top: 4px; padding: 2px 4px; font-size: 9px; line-height: 1.35; max-width: 100%; box-sizing: border-box;">
                                    <span style="display: block; white-space: nowrap;">Booked: {{ $bookingDate->format('M d, Y') }}</span>
                                    @if($bookingTime)<span style="display: block; white-space: nowrap;">at {{ $bookingTime }}</span>@endif
                                </span>
                            @endif
                        </small>
                    </td>
                    <td>
                        <strong>{{ $customerName }}</strong><br>
                        <span class="label label-{{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'info' : 'default' }}">
                            {{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'Walk-in' : 'App order' }}
                        </span><br>
                        <small class="text-muted">
                            {{ $customerEmail }}<br>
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
                    <td>{{ $fulfillment !== '' ? ucfirst($fulfillment) : 'Unknown' }}</td>
                    <td>
                        {{ $paymentMethod === 'cash' ? 'Cash on pickup' : ($paymentMethod === 'gcash' ? 'GCash QR' : 'Payment method not recorded') }}
                        @if(isset($order->delivery_fee_amount) && $order->delivery_fee_amount !== null)
                            <br><small class="text-muted">Delivery: &#8369;{{ number_format($order->delivery_fee_amount, 2) }}</small>
                        @endif
                    </td>
                    <td class="text-right">
                        &#8369;{{ number_format(isset($order->total) ? (float) $order->total : 0, 2) }}
                        @if(isset($order->price_override) && $order->price_override !== null)
                            <br><small class="text-muted">Price overridden</small>
                        @endif
                    </td>
                    <td style="min-width: 105px; padding-right: 16px;">
                        <span class="label label-{{ $statusClass }}" style="display: inline-block; max-width: 110px; white-space: normal; word-wrap: break-word; line-height: 1.3;">
                            {{ isset($statusLabels[$status]) ? $statusLabels[$status] : ucwords(str_replace('_', ' ', $status)) }}
                        </span>
                    </td>
                    <td style="white-space: nowrap; min-width: 160px; padding-left: 18px; border-left: 1px solid #e5e5e5;">
                        <div role="group" aria-label="Order actions" style="display: inline-flex; align-items: center; gap: 4px;">
                            @if(isset($showOverride) && $showOverride && in_array($status, ['approved', 'item_photo_sent'], true))
                                <form method="POST"
                                      action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/price-override') }}"
                                      style="display: inline-block; margin: 0;"
                                      onsubmit="var value = window.prompt('Item total: PHP {{ number_format($baseTotal, 2, '.', '') }}. Enter an override total, or leave blank to use the item total.', '{{ isset($order->price_override) && $order->price_override !== null ? number_format((float) $order->price_override, 2, '.', '') : '' }}'); if (value === null) { return false; } this.elements.override_total.value = value.trim(); return true;">
                                    {{ csrf_field() }}
                                    <input type="hidden" name="override_total" value="">
                                    <button type="submit" class="btn btn-primary btn-xs" title="Override order total">
                                        <i class="fa fa-pencil"></i> Override
                                    </button>
                                </form>
                            @endif
                            <a class="btn btn-info btn-xs"
                               href="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id)) }}"
                               title="View order">
                                <i class="fa fa-eye"></i> View
                            </a>
                            @if($showCancel)
                                <form method="POST"
                                      action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/cancel') }}"
                                      style="display: inline-block; margin: 0;"
                               onsubmit="return confirm('Cancel order #{{ $orderNumber }}?');">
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
                                      onsubmit="return confirm('Permanently delete completed order #{{ $orderNumber }}? Its stock ledger entries will remain.');">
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
