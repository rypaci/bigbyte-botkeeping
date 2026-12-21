@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Order #{{ isset($order->order_number) ? $order->order_number : '—' }}</h1>
        <p>Order details from the Bigbyte app.</p>
    </section>

    <section class="content">
        <p>
            <a class="btn btn-default" href="{{ url('bigbyte-app/order-history') }}">
                <i class="fa fa-arrow-left"></i> Back to orders
            </a>
        </p>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Order details</h3>
            </div>
            <div class="box-body">
                <?php
                    $status = isset($order->status) && $order->status !== ''
                        ? strtolower((string) $order->status)
                        : 'unknown';
                    $fulfillment = isset($order->fulfillment)
                        ? strtolower((string) $order->fulfillment)
                        : '';
                    $isPickup = $fulfillment === 'pickup';
                    $paymentMethod = isset($order->payment_method) && $order->payment_method !== ''
                        ? strtolower((string) $order->payment_method)
                        : 'gcash';
                    $customerName = isset($order->customer_name) && $order->customer_name !== ''
                        ? $order->customer_name
                        : 'Customer';
                    $customerEmail = isset($order->customer_email) && $order->customer_email !== ''
                        ? $order->customer_email
                        : 'No email provided';
                    $customerPhone = isset($order->customer_phone) && $order->customer_phone !== ''
                        ? $order->customer_phone
                        : 'No contact number provided';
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

                <div class="row">
                    <div class="col-sm-6">
                        <p><strong>{{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'Walk-in customer' : 'Customer' }}:</strong> {{ $customerName }}</p>
                        <p><strong>Order source:</strong> {{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'Walk-in sale' : 'App order' }}</p>
                        <p><strong>Email:</strong> {{ $customerEmail }}</p>
                        <p><strong>Contact number:</strong> {{ $customerPhone }}</p>
                        <p><strong>Fulfillment:</strong> {{ $fulfillment !== '' ? ucfirst($fulfillment) : 'Unknown' }}</p>
                        <p><strong>Payment method:</strong> {{ $paymentMethod === 'cash' ? 'Cash on pickup' : 'GCash QR' }}</p>
                        @if(isset($order->delivery_fee_amount) && $order->delivery_fee_amount !== null)
                            <p><strong>Maxim delivery fee:</strong> &#8369;{{ number_format((float) $order->delivery_fee_amount, 2) }}</p>
                            <p><strong>Delivery quote screenshot:</strong> {{ isset($order->delivery_quote_url) && $order->delivery_quote_url ? 'Saved with order' : 'Not yet uploaded' }}</p>
                            <p><strong>Delivery payment proof:</strong> {{ isset($order->delivery_payment_proof_url) && $order->delivery_payment_proof_url ? 'Submitted' : 'Not yet submitted' }}</p>
                        @endif
                        @if($isPickup)
                            <p><strong>Pickup status:</strong> {{ isset($statusLabels[$status]) ? $statusLabels[$status] : ucwords(str_replace('_', ' ', $status)) }}</p>
                        @elseif(!empty($order->delivery_address))
                            <p><strong>Delivery address:</strong> {{ $order->delivery_address }}</p>
                        @endif
                    </div>
                    <div class="col-sm-6">
                        <p><strong>Status:</strong>
                            <span class="label label-{{ $statusClass }}">
                                {{ isset($statusLabels[$status]) ? $statusLabels[$status] : ucwords(str_replace('_', ' ', $status)) }}
                            </span>
                        </p>
                        <p><strong>Ordered:</strong> {{ $orderedAt ? $orderedAt->format('M d, Y h:i A') : 'Date unavailable' }}</p>
                        <p><strong>Booking:</strong>
                            @if($bookingDate)
                                <span class="label label-success">Confirmed</span>
                                <span>for {{ $bookingDate->format('M d, Y') }}{{ $bookingTime ? ' at ' . $bookingTime : '' }}</span>
                            @else
                                <span class="text-muted">No booking requested</span>
                            @endif
                        </p>
                        <p><strong>Total:</strong> &#8369;{{ number_format(isset($order->total) ? (float) $order->total : 0, 2) }}</p>
                        @if(!empty($order->customer_note))
                            <p><strong>Customer note:</strong> {{ $order->customer_note }}</p>
                        @endif
                        @if(!empty($order->cancellation_note))
                            <p><strong>Cancellation note:</strong> {{ $order->cancellation_note }}</p>
                        @endif
                    </div>
                </div>

                @if(!empty($order->payment_proof_url))
                    <h4>{{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'Walk-in payment proof' : 'Customer payment proof' }}</h4>
                    <div style="max-width: 540px; margin-bottom: 20px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px;">
                        <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/payment') }}"
                             alt="Payment proof"
                             style="display: block; max-width: 100%; max-height: 420px; margin: 0 auto; object-fit: contain;">
                    </div>
                @endif
                @if(!empty($order->delivery_quote_url))
                    <h4>Maxim delivery fee screenshot</h4>
                    <div style="max-width: 540px; margin-bottom: 20px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px;">
                        <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/delivery_quote') }}"
                             alt="Maxim delivery fee screenshot"
                             style="display: block; max-width: 100%; max-height: 420px; margin: 0 auto; object-fit: contain;">
                    </div>
                @endif
                @if(!empty($order->delivery_payment_proof_url))
                    <h4>Customer delivery payment proof</h4>
                    <div style="max-width: 540px; margin-bottom: 20px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px;">
                        <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/delivery_payment') }}"
                             alt="Customer delivery payment proof"
                             style="display: block; max-width: 100%; max-height: 420px; margin: 0 auto; object-fit: contain;">
                    </div>
                @endif

                <h4>Items</h4>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th class="text-right">Quantity</th>
                                <th class="text-right">Unit price</th>
                                <th class="text-right">Line total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($items as $item)
                                <tr>
                                    <td>{{ isset($item->product_name) && $item->product_name !== '' ? $item->product_name : 'Item details unavailable' }}</td>
                                    <td class="text-right">{{ number_format(isset($item->quantity) ? (float) $item->quantity : 0) }}</td>
                                    <td class="text-right">&#8369;{{ number_format(isset($item->unit_price) ? (float) $item->unit_price : 0, 2) }}</td>
                                    <td class="text-right">&#8369;{{ number_format(isset($item->line_total) ? (float) $item->line_total : 0, 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">No item details are available.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if(in_array($status, ['submitted', 'approved', 'item_photo_sent', 'payment_submitted', 'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted', 'delivery_payment_received', 'out_for_delivery'], true))
                    <form method="POST"
                          action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/cancel') }}"
                          onsubmit="return confirm('Cancel order #{{ $order->order_number }}?');">
                        {{ csrf_field() }}
                        <button type="submit" class="btn btn-danger">
                            <i class="fa fa-times"></i> Cancel order
                        </button>
                    </form>
                @endif
            </div>
        </div>
    </section>
</div>
@endsection
