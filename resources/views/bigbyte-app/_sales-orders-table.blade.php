@if($orders->count() === 0)
    <div class="text-center" style="padding: 32px 15px;">
        <i class="fa {{ $emptyIcon }}" style="font-size: 34px; color: #9aa4af;"></i>
        <h4>{{ $emptyTitle }}</h4>
    </div>
@else
    <div class="table-responsive">
        <table class="table table-bordered table-striped table-hover">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Customer</th>
                    <th>Items</th>
                    <th>Status</th>
                    <th class="text-right">Total</th>
                    <th>Ordered</th>
                    <th>Booking</th>
                </tr>
            </thead>
            <tbody>
                @foreach($orders as $order)
                    <?php
                        $status = isset($order->status) && $order->status !== ''
                            ? strtolower((string) $order->status)
                            : 'unknown';
                        $customerName = isset($order->customer_name) && $order->customer_name !== ''
                            ? $order->customer_name
                            : 'Customer';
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
                        $statusLabels = [
                            'delivered' => 'Delivered',
                            'pickedup' => 'Picked Up',
                            'cancelled' => 'Cancelled',
                            'rejected' => 'Rejected',
                        ];
                        $fulfillment = isset($order->fulfillment) && $order->fulfillment !== ''
                            ? strtolower((string) $order->fulfillment)
                            : '';
                        $isPickup = $fulfillment === 'pickup';
                        $displayStatus = ($status === 'delivered' && $isPickup) ? 'pickedup' : $status;
                        $statusClass = in_array($displayStatus, ['delivered', 'pickedup'], true)
                            ? 'success'
                            : (in_array($displayStatus, ['cancelled', 'rejected'], true) ? 'danger' : 'primary');
                    ?>
                    <tr>
                        <td><strong>#{{ isset($order->order_number) ? $order->order_number : '—' }}</strong></td>
                        <td>{{ $customerName }}</td>
                        <td>
                            @if(isset($order->firestore_order_id) && isset($ordersItems[$order->firestore_order_id]))
                                <ul class="list-unstyled" style="margin-bottom: 0;">
                                    @foreach($ordersItems[$order->firestore_order_id] as $item)
                                        <li>{{ $item->quantity }} &times; {{ $item->product_name }}</li>
                                    @endforeach
                                </ul>
                            @else
                                <span class="text-muted">No item details</span>
                            @endif
                        </td>
                        <td><span class="label label-{{ $statusClass }}">{{ isset($statusLabels[$displayStatus]) ? $statusLabels[$displayStatus] : ucwords(str_replace('_', ' ', $status)) }}</span></td>
                        <td class="text-right">&#8369;{{ number_format((float) ($order->total ?: 0), 2) }}</td>
                        <td>{{ $orderedAt ? $orderedAt->format('M d, Y h:i A') : '—' }}</td>
                        <td>
                            @if($bookingDate)
                                <span class="label label-success">Confirmed</span><br>
                                <small>{{ $bookingDate->format('M d, Y') }}{{ $bookingTime ? ' · ' . $bookingTime : '' }}</small>
                            @else
                                <span class="text-muted">No booking</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="text-center">{!! $orders->appends(request()->except('completedSalesPage', 'cancelledSalesPage'))->render() !!}</div>
@endif
