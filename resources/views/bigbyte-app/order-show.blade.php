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
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif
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
                    $isWalkIn = isset($order->order_source) && $order->order_source === 'walk_in';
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
                        'item_photo_sent' => $isCashPickup ? 'Cash due at pickup' : 'Payment required',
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

                @if($status === 'submitted')
                    <div class="alert alert-info"><i class="fa fa-clock-o"></i> Waiting for farm operator approval.</div>
                @elseif($status === 'approved')
                    <div class="alert alert-info"><i class="fa fa-clock-o"></i> {{ $isWalkIn ? ($paymentMethod === 'cash' ? 'Waiting for cash payment at pickup.' : 'Waiting for walk-in payment proof.') : 'Waiting for the farm to send the item photo.' }}</div>
                @endif

                @if(!in_array($status, ['submitted', 'approved'], true))
                    <h4>Order item photo</h4>
                    <div style="width: 100%; max-width: 540px; min-height: 160px; margin-bottom: 12px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px; background: #f4f7fa;">
                        @if(!empty($order->item_photo_url))
                            <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/item') }}"
                                 alt="Order item photo"
                                 style="display: block; width: 100%; height: 260px; max-height: 420px; margin: 0 auto; object-fit: contain;"
                                 onerror="this.onerror=null;this.src='{{ asset('images/no_image.jpg') }}';this.alt='No image uploaded';">
                        @else
                            <img src="{{ asset('images/no_image.jpg') }}" alt="No image uploaded" style="display:block;width:100%;height:260px;object-fit:contain;">
                        @endif
                    </div>
                @endif

                @if($status === 'item_photo_sent' && empty($order->payment_proof_url))
                    <div class="alert alert-info"><i class="fa fa-clock-o"></i> {{ $isCashPickup ? 'Cash is due at pickup.' : 'Waiting for customer payment proof.' }}</div>
                @elseif(!$isCashPickup && $status === 'payment_submitted' && empty($order->payment_proof_url))
                    <div class="alert alert-info"><i class="fa fa-clock-o"></i> Payment submitted. Waiting for confirmation.</div>
                @elseif(!$isCashPickup && !in_array($status, ['submitted', 'approved'], true))
                    <h4>{{ isset($order->order_source) && $order->order_source === 'walk_in' ? 'Walk-in payment proof' : 'Customer payment proof' }}</h4>
                    <div style="width: 100%; max-width: 540px; min-height: 160px; margin-bottom: 12px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px; background: #f4f7fa;">
                        @if(!empty($order->payment_proof_url))
                            <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/payment') }}"
                                 alt="Payment proof"
                                 style="display: block; width: 100%; height: 260px; max-height: 420px; margin: 0 auto; object-fit: contain;"
                                 onerror="this.onerror=null;this.src='{{ asset('images/no_image.jpg') }}';this.alt='No image uploaded';">
                        @else
                            <img src="{{ asset('images/no_image.jpg') }}" alt="No image uploaded" style="display:block;width:100%;height:260px;object-fit:contain;">
                        @endif
                    </div>
                @endif
                @if(!empty($canOverrideOrderPrices) && $status === 'payment_submitted')
                    <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#confirm-customer-payment-{{ (int) $order->order_number }}">
                        <i class="fa fa-check"></i> Confirm customer payment
                    </button>
                @endif

                @if(isset($order->fulfillment) && strtolower((string) $order->fulfillment) === 'delivery')
                    @if($status === 'delivery_fee_requested' && empty($order->delivery_quote_url))
                        <div class="alert alert-info"><i class="fa fa-clock-o"></i> Waiting for the Maxim delivery fee screenshot.</div>
                    @elseif(!in_array($status, ['submitted', 'approved'], true))
                        <h4>Maxim delivery fee screenshot</h4>
                        <div style="width: 100%; max-width: 540px; min-height: 160px; margin-bottom: 12px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px; background: #f4f7fa;">
                            @if(!empty($order->delivery_quote_url))
                                <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/delivery_quote') }}"
                                     alt="Maxim delivery fee screenshot"
                                     style="display: block; width: 100%; height: 260px; max-height: 420px; margin: 0 auto; object-fit: contain;"
                                     onerror="this.onerror=null;this.src='{{ asset('images/no_image.jpg') }}';this.alt='No image uploaded';">
                            @else
                                <img src="{{ asset('images/no_image.jpg') }}" alt="No image uploaded" style="display:block;width:100%;height:260px;object-fit:contain;">
                            @endif
                        </div>
                    @endif

                    @if($status === 'delivery_payment_submitted' && empty($order->delivery_payment_proof_url))
                        <div class="alert alert-info"><i class="fa fa-clock-o"></i> Delivery payment submitted. Waiting for confirmation.</div>
                    @elseif(!in_array($status, ['submitted', 'approved'], true))
                        <h4>Customer delivery payment proof</h4>
                        <div style="width: 100%; max-width: 540px; min-height: 160px; margin-bottom: 12px; padding: 6px; border: 1px solid #d2d6de; border-radius: 10px; background: #f4f7fa;">
                            @if(!empty($order->delivery_payment_proof_url))
                                <img src="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/photo/delivery_payment') }}"
                                     alt="Customer delivery payment proof"
                                     style="display: block; width: 100%; height: 260px; max-height: 420px; margin: 0 auto; object-fit: contain;"
                                     onerror="this.onerror=null;this.src='{{ asset('images/no_image.jpg') }}';this.alt='No image uploaded';">
                            @else
                                <img src="{{ asset('images/no_image.jpg') }}" alt="No image uploaded" style="display:block;width:100%;height:260px;object-fit:contain;">
                            @endif
                        </div>
                    @endif
                    @if(!empty($canOverrideOrderPrices) && $status === 'delivery_payment_submitted')
                        <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#confirm-maxim-payment-{{ (int) $order->order_number }}">
                            <i class="fa fa-check"></i> Confirm Maxim delivery payment
                        </button>
                    @endif
                @endif

                @if(!empty($canViewCompletedConversation))
                    <h4>Order conversation</h4>
                    <div class="well well-sm" style="max-height: 420px; overflow-y: auto;">
                        @forelse($completedOrderMessages as $message)
                            <div style="padding: 8px 10px; margin-bottom: 8px; background: #fff; border: 1px solid #d2d6de; border-radius: 6px;">
                                <strong>{{ $message->sender_name }}</strong>
                                <span class="text-muted pull-right">{{ \Carbon\Carbon::parse($message->created_at)->format('M j, Y g:i A') }}</span>
                                <div style="white-space: pre-wrap; margin-top: 4px;">{{ $message->body }}</div>
                            </div>
                        @empty
                            <p class="text-muted" style="margin: 0;">No messages were sent for this order.</p>
                        @endforelse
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

                @if(!empty($canOverrideOrderPrices) && $status === 'payment_submitted')
                    <div class="modal fade" id="confirm-customer-payment-{{ (int) $order->order_number }}" tabindex="-1" role="dialog" aria-labelledby="confirm-customer-payment-title-{{ (int) $order->order_number }}" aria-hidden="true">
                        <div class="modal-dialog" role="document">
                            <div class="modal-content" style="border: 0; border-radius: 8px; overflow: hidden;">
                                <div class="modal-header" style="background: #3c8dbc; color: #fff; border-bottom: 0;">
                                    <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color: #fff; opacity: .9;"><span aria-hidden="true">&times;</span></button>
                                    <h4 class="modal-title" id="confirm-customer-payment-title-{{ (int) $order->order_number }}"><i class="fa fa-check-circle"></i> Confirm customer payment</h4>
                                </div>
                                {!! Form::open(['url' => 'bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/price-override', 'method' => 'POST']) !!}
                                    {!! Form::hidden('override_status', 'payment_received') !!}
                                    <div class="modal-body">
                                        <p>Confirm that the payment proof for order #{{ (int) $order->order_number }} is valid.</p>
                                        <p class="text-muted" style="margin-bottom: 0;">The order will move to the next payment and fulfillment step.</p>
                                    </div>
                                    <div class="modal-footer" style="background: #f7f9fb;">
                                        <button type="button" class="btn btn-default" data-dismiss="modal">Review proof</button>
                                        <button type="submit" class="btn btn-primary"><i class="fa fa-check"></i> Confirm payment</button>
                                    </div>
                                {!! Form::close() !!}
                            </div>
                        </div>
                    </div>
                @endif

                @if(!empty($canOverrideOrderPrices) && $status === 'delivery_payment_submitted')
                    <div class="modal fade" id="confirm-maxim-payment-{{ (int) $order->order_number }}" tabindex="-1" role="dialog" aria-labelledby="confirm-maxim-payment-title-{{ (int) $order->order_number }}" aria-hidden="true">
                        <div class="modal-dialog" role="document">
                            <div class="modal-content" style="border: 0; border-radius: 8px; overflow: hidden;">
                                <div class="modal-header" style="background: #3c8dbc; color: #fff; border-bottom: 0;">
                                    <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color: #fff; opacity: .9;"><span aria-hidden="true">&times;</span></button>
                                    <h4 class="modal-title" id="confirm-maxim-payment-title-{{ (int) $order->order_number }}"><i class="fa fa-truck"></i> Confirm Maxim payment</h4>
                                </div>
                                {!! Form::open(['url' => 'bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/price-override', 'method' => 'POST']) !!}
                                    {!! Form::hidden('override_status', 'delivery_payment_received') !!}
                                    <div class="modal-body">
                                        <p>Confirm that the Maxim delivery payment proof for order #{{ (int) $order->order_number }} is valid.</p>
                                        <p class="text-muted" style="margin-bottom: 0;">The order will be ready for the next delivery step.</p>
                                    </div>
                                    <div class="modal-footer" style="background: #f7f9fb;">
                                        <button type="button" class="btn btn-default" data-dismiss="modal">Review proof</button>
                                        <button type="submit" class="btn btn-primary"><i class="fa fa-check"></i> Confirm Maxim payment</button>
                                    </div>
                                {!! Form::close() !!}
                            </div>
                        </div>
                    </div>
                @endif

                @if(in_array($status, ['submitted', 'approved', 'item_photo_sent', 'payment_submitted', 'payment_received', 'delivery_fee_requested', 'delivery_payment_submitted', 'delivery_payment_received', 'out_for_delivery'], true))
                    @include('bigbyte-app._cancel-order-modal', ['order' => $order, 'orderNumber' => $order->order_number])
                @endif
            </div>
        </div>
    </section>
</div>
@endsection
