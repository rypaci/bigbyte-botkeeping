@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Sales</h1>
        <p>Completed customer orders with sales metrics. Delivered and Picked Up count as sales revenue; Cancelled and Rejected are tracked separately.</p>
    </section>

    <section class="content">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif
        @if($ordersLoadError)
            <div class="alert alert-danger">
                Sales could not be loaded from Botkeeping. The failure was recorded in the Laravel log; refresh the page or have the administrator check the latest error entry.
            </div>
        @elseif(!$tablesReady)
            <div class="alert alert-warning">
                The Bigbyte app order tables are missing. Apply the Botkeeping order-table migrations to enable sales metrics.
            </div>
        @else
            <div class="row">
                <div class="col-md-4 col-sm-6 col-xs-12">
                    <div class="info-box bg-aqua">
                        <span class="info-box-icon"><i class="fa fa-money"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Total Sales Revenue</span>
                            <span class="info-box-number">&#8369;{{ number_format($salesMetrics['total_revenue'], 2) }}</span>
                            <div class="progress-description">{{ number_format($salesMetrics['total_orders']) }} completed orders</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 col-sm-6 col-xs-12">
                    <div class="info-box bg-green">
                        <span class="info-box-icon"><i class="fa fa-check"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Delivered</span>
                            <span class="info-box-number">{{ number_format($salesMetrics['delivered']['count']) }} orders</span>
                            <div class="progress-description">&#8369;{{ number_format($salesMetrics['delivered']['revenue'], 2) }}</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 col-sm-6 col-xs-12">
                    <div class="info-box bg-blue">
                        <span class="info-box-icon"><i class="fa fa-shopping-cart"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Picked Up</span>
                            <span class="info-box-number">{{ number_format($salesMetrics['pickedup']['count']) }} orders</span>
                            <div class="progress-description">&#8369;{{ number_format($salesMetrics['pickedup']['revenue'], 2) }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="callout callout-warning">
                <h4>Non-Sales Orders</h4>
                <p>Cancelled and Rejected orders do not count toward sales revenue.</p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="info-box bg-red">
                            <span class="info-box-icon"><i class="fa fa-times"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Cancelled</span>
                                <span class="info-box-number">{{ number_format($nonSalesMetrics['cancelled']['count']) }} orders</span>
                                <div class="progress-description">&#8369;{{ number_format($nonSalesMetrics['cancelled']['revenue'], 2) }}</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="info-box bg-red">
                            <span class="info-box-icon"><i class="fa fa-exclamation-triangle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Rejected</span>
                                <span class="info-box-number">{{ number_format($nonSalesMetrics['rejected']['count']) }} orders</span>
                                <div class="progress-description">&#8369;{{ number_format($nonSalesMetrics['rejected']['revenue'], 2) }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">All Completed Orders</h3>
                    <span class="label label-info">{{ number_format($orders->total()) }} total</span>
                </div>
                <div class="box-body">
                    @if($orders->count() === 0)
                        <div class="text-center" style="padding: 32px 15px;">
                            <i class="fa fa-shopping-bag" style="font-size: 34px; color: #9aa4af;"></i>
                            <h4>No completed orders yet</h4>
                            <p class="text-muted">Delivered, picked up, cancelled, and rejected orders will appear here.</p>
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
                                                : (in_array($displayStatus, ['cancelled', 'rejected'], true)
                                                    ? 'danger'
                                                    : 'primary');
                                        ?>
                                        <tr>
                                            <td>
                                                <strong>#{{ isset($order->order_number) ? $order->order_number : '—' }}</strong>
                                            </td>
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
                                            <td>
                                                <span class="label label-{{ $statusClass }}">{{ isset($statusLabels[$displayStatus]) ? $statusLabels[$displayStatus] : ucwords(str_replace('_', ' ', $status)) }}</span>
                                            </td>
                                            <td class="text-right">&#8369;{{ number_format((float) ($order->total ?: 0), 2) }}</td>
                                            <td>{{ $orderedAt ? $orderedAt->format('M d, Y h:i A') : '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="text-center">{!! $orders->render() !!}</div>
                    @endif
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
