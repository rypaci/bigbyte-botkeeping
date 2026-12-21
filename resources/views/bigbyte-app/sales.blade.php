@extends('layouts.adminlte')

@section('header_style_postload')
    @parent
    <style>
        .sales-source-tabs { display: flex; width: 100%; margin: 0 0 20px; table-layout: fixed; }
        .sales-source-tabs > li { flex: 1 1 0; float: none; display: block; }
        .sales-source-tabs > li > a { margin: 0 4px; text-align: center; font-weight: 600; }
        .sales-source-tabs > li:first-child > a { margin-left: 0; }
        .sales-source-tabs > li:last-child > a { margin-right: 0; }
        .sales-summary-card .info-box-number { font-size: 23px; }
        .sales-source-mix { margin: 8px 0 16px; }
        .sales-source-mix .progress { height: 18px; margin-bottom: 6px; border-radius: 9px; }
        .sales-source-mix .progress-bar { line-height: 18px; font-size: 11px; }
        .sales-source-labels { display: flex; justify-content: space-between; color: #5d6875; }
        .sales-chart-box .box-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; }
        .sales-chart-legend { display: flex; gap: 14px; color: #687587; font-size: 12px; }
        .sales-chart-legend span { display: inline-flex; align-items: center; gap: 5px; }
        .sales-chart-legend i { display: inline-block; width: 9px; height: 9px; border-radius: 50%; }
        .sales-monthly-chart { height: 190px; display: flex; align-items: stretch; gap: 8px; padding: 10px 4px 0; border-bottom: 1px solid #dce3ea; }
        .sales-month-column { display: flex; flex: 1 1 0; min-width: 0; flex-direction: column; align-items: center; justify-content: flex-end; }
        .sales-month-bars { display: flex; align-items: flex-end; justify-content: center; gap: 3px; width: 100%; height: 155px; }
        .sales-month-bar { display: block; width: min(15px, 38%); min-height: 0; border-radius: 4px 4px 0 0; transition: height .2s ease; }
        .sales-month-column small { display: block; height: 24px; padding-top: 5px; color: #758194; }
        .sales-chart-empty { margin: 8px 0 0; }
        .sales-status-row { display: flex; align-items: center; gap: 12px; margin: 12px 0; }
        .sales-status-row strong { width: 75px; }
        .sales-status-row .progress { flex: 1; height: 12px; margin: 0; }
        .sales-status-row .sales-status-count { width: 90px; text-align: right; color: #667085; }
        @media (max-width: 480px) {
            .sales-monthly-chart { gap: 2px; }
            .sales-month-bars { gap: 1px; }
            .sales-month-bar { width: 42%; }
            .sales-month-column small { font-size: 10px; }
            .sales-status-row { gap: 6px; }
            .sales-status-row strong { width: 62px; font-size: 12px; }
            .sales-status-row .sales-status-count { width: 66px; font-size: 11px; }
        }
    </style>
@endsection

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Sales</h1>
        <p>Combined POS and App sales, with source-specific transactions and monthly revenue.</p>
    </section>

    <section class="content">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif
        @if(!$tablesReady && !$posTablesReady && ($ordersLoadError || $posLoadError))
            <div class="alert alert-danger">Sales could not be loaded. Check the Laravel log for the latest error details.</div>
        @elseif(!$tablesReady && !$posTablesReady)
            <div class="alert alert-warning">
                Neither the app order tables nor the POS sales table is available. Apply the required Botkeeping migrations to enable sales metrics.
            </div>
        @else
            <?php
                $activeSalesSource = isset($_GET['posSalesPage'])
                    ? 'pos'
                    : (isset($_GET['salesPage']) ? 'app' : 'all');
            ?>
            <ul class="nav nav-pills nav-justified sales-source-tabs" role="tablist">
                <li class="{{ $activeSalesSource === 'all' ? 'active' : '' }}"><a href="#sales-all" role="tab" data-toggle="tab">All Sales</a></li>
                <li class="{{ $activeSalesSource === 'pos' ? 'active' : '' }}"><a href="#sales-pos" role="tab" data-toggle="tab">POS</a></li>
                <li class="{{ $activeSalesSource === 'app' ? 'active' : '' }}"><a href="#sales-app" role="tab" data-toggle="tab">App</a></li>
            </ul>

            <div class="tab-content">
                <div class="tab-pane {{ $activeSalesSource === 'all' ? 'active' : '' }}" id="sales-all">
                    @php
                        $posShare = $combinedMetrics['total_revenue'] > 0
                            ? ($combinedMetrics['pos_revenue'] / $combinedMetrics['total_revenue']) * 100
                            : 0;
                        $appShare = $combinedMetrics['total_revenue'] > 0
                            ? ($combinedMetrics['app_revenue'] / $combinedMetrics['total_revenue']) * 100
                            : 0;
                    @endphp
                    <div class="row">
                        <div class="col-md-3 col-sm-6 col-xs-12">
                            <div class="info-box bg-aqua sales-summary-card">
                                <span class="info-box-icon"><i class="fa fa-money"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Combined Revenue</span>
                                    <span class="info-box-number">&#8369;{{ number_format($combinedMetrics['total_revenue'], 2) }}</span>
                                    <div class="progress-description">POS + App completed sales</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6 col-xs-12">
                            <div class="info-box bg-green sales-summary-card">
                                <span class="info-box-icon"><i class="fa fa-check"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Sales Transactions</span>
                                    <span class="info-box-number">{{ number_format($combinedMetrics['total_orders']) }}</span>
                                    <div class="progress-description">{{ number_format($combinedMetrics['app_orders']) }} App · {{ number_format($combinedMetrics['pos_orders']) }} POS</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6 col-xs-12">
                            <div class="info-box bg-blue sales-summary-card">
                                <span class="info-box-icon"><i class="fa fa-desktop"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">POS Revenue</span>
                                    <span class="info-box-number">&#8369;{{ number_format($posMetrics['total_revenue'], 2) }}</span>
                                    <div class="progress-description">{{ number_format($posMetrics['total_orders']) }} transactions</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3 col-sm-6 col-xs-12">
                            <div class="info-box bg-purple sales-summary-card">
                                <span class="info-box-icon"><i class="fa fa-mobile"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">App Revenue</span>
                                    <span class="info-box-number">&#8369;{{ number_format($salesMetrics['total_revenue'], 2) }}</span>
                                    <div class="progress-description">{{ number_format($salesMetrics['total_orders']) }} completed orders</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="box box-default">
                        <div class="box-header with-border"><h3 class="box-title">Revenue by Source</h3></div>
                        <div class="box-body">
                            @if(!$posTablesReady)
                                <div class="alert alert-warning">POS data is unavailable; the combined totals currently show App sales only.</div>
                            @endif
                            @if(!$tablesReady)
                                <div class="alert alert-warning">App data is unavailable; the combined totals currently show POS sales only.</div>
                            @endif
                            <div class="sales-source-mix">
                                <div class="progress">
                                    <div class="progress-bar bg-blue" role="progressbar" aria-valuenow="{{ round($posShare) }}" aria-valuemin="0" aria-valuemax="100" style="width: {{ $posShare }}%;">POS {{ round($posShare) }}%</div>
                                    <div class="progress-bar bg-purple" role="progressbar" aria-valuenow="{{ round($appShare) }}" aria-valuemin="0" aria-valuemax="100" style="width: {{ $appShare }}%;">App {{ round($appShare) }}%</div>
                                </div>
                                <div class="sales-source-labels">
                                    <span>POS: &#8369;{{ number_format($combinedMetrics['pos_revenue'], 2) }}</span>
                                    <span>App: &#8369;{{ number_format($combinedMetrics['app_revenue'], 2) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    @include('bigbyte-app._sales-monthly-chart', [
                        'chartTitle' => 'Monthly Revenue by Source · ' . $currentYear,
                        'chartSeries' => [
                            'POS' => ['values' => $posMonthlyRevenue, 'color' => '#3c8dbc'],
                            'App' => ['values' => $appMonthlyRevenue, 'color' => '#605ca8'],
                        ],
                    ])
                </div>

                <div class="tab-pane {{ $activeSalesSource === 'pos' ? 'active' : '' }}" id="sales-pos">
                    @if($posLoadError)
                        <div class="alert alert-danger">POS sales could not be loaded. Check the Laravel log for details.</div>
                    @elseif(!$posTablesReady)
                        <div class="alert alert-warning">The POS sales table is not available.</div>
                    @else
                        <div class="row">
                            <div class="col-md-4 col-sm-6 col-xs-12">
                                <div class="info-box bg-blue sales-summary-card">
                                    <span class="info-box-icon"><i class="fa fa-money"></i></span>
                                    <div class="info-box-content">
                                        <span class="info-box-text">POS Revenue</span>
                                        <span class="info-box-number">&#8369;{{ number_format($posMetrics['total_revenue'], 2) }}</span>
                                        <div class="progress-description">All POS transactions</div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6 col-xs-12">
                                <div class="info-box bg-aqua sales-summary-card">
                                    <span class="info-box-icon"><i class="fa fa-shopping-cart"></i></span>
                                    <div class="info-box-content">
                                        <span class="info-box-text">Transactions</span>
                                        <span class="info-box-number">{{ number_format($posMetrics['total_orders']) }}</span>
                                        <div class="progress-description">POS receipts</div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6 col-xs-12">
                                <div class="info-box bg-red sales-summary-card">
                                    <span class="info-box-icon"><i class="fa fa-balance-scale"></i></span>
                                    <div class="info-box-content">
                                        <span class="info-box-text">Outstanding Balance</span>
                                        <span class="info-box-number">&#8369;{{ number_format($posMetrics['outstanding'], 2) }}</span>
                                        <div class="progress-description">Unpaid and balanced receipts</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="box box-default">
                            <div class="box-header with-border"><h3 class="box-title">Payment Status</h3></div>
                            <div class="box-body">
                                @php $posStatusMaximum = max(1, $posMetrics['total_orders']); @endphp
                                @foreach($posMetrics['statuses'] as $statusName => $statusMetric)
                                    <div class="sales-status-row">
                                        <strong>{{ $statusName }}</strong>
                                        <div class="progress">
                                            <div class="progress-bar {{ $statusName === 'Paid' ? 'bg-green' : ($statusName === 'Other' ? 'bg-gray' : 'bg-orange') }}" style="width: {{ ($statusMetric['count'] / $posStatusMaximum) * 100 }}%;"></div>
                                        </div>
                                        <span class="sales-status-count">{{ number_format($statusMetric['count']) }} · &#8369;{{ number_format($statusMetric['revenue'], 2) }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        @include('bigbyte-app._sales-monthly-chart', [
                            'chartTitle' => 'Monthly POS Revenue · ' . $currentYear,
                            'chartSeries' => ['POS' => ['values' => $posMonthlyRevenue, 'color' => '#3c8dbc']],
                        ])
                        <div class="box box-primary">
                            <div class="box-header with-border">
                                <h3 class="box-title">POS Transactions</h3>
                                <span class="label label-info">{{ number_format($posSales->total()) }} total</span>
                            </div>
                            <div class="box-body">
                                @if($posSales->count() === 0)
                                    <div class="text-center" style="padding: 32px 15px;">
                                        <i class="fa fa-desktop" style="font-size: 34px; color: #9aa4af;"></i>
                                        <h4>No POS transactions yet</h4>
                                    </div>
                                @else
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-striped table-hover">
                                            <thead><tr><th>Receipt</th><th>Customer</th><th>Status</th><th class="text-right">Total</th><th class="text-right">Balance</th><th>Date</th></tr></thead>
                                            <tbody>
                                                @foreach($posSales as $posSale)
                                                    <?php
                                                        $posCustomer = trim((string) (($posSale->customer_first_name ?: '') . ' ' . ($posSale->customer_last_name ?: '')));
                                                        if (!empty($posSale->customer_business_name)) $posCustomer = $posSale->customer_business_name;
                                                        if ($posCustomer === '') $posCustomer = 'Walk-in Customer';
                                                        $posStatus = ucfirst(strtolower(trim((string) ($posSale->status ?: 'Unknown'))));
                                                        $posStatusClass = $posStatus === 'Paid' ? 'success' : ($posStatus === 'Unpaid' ? 'danger' : 'warning');
                                                    ?>
                                                    <tr>
                                                        <td><strong>#{{ $posSale->id }}</strong></td>
                                                        <td>{{ $posCustomer }}</td>
                                                        <td><span class="label label-{{ $posStatusClass }}">{{ $posStatus }}</span></td>
                                                        <td class="text-right">&#8369;{{ number_format((float) ($posSale->amount_due ?: 0), 2) }}</td>
                                                        <td class="text-right">&#8369;{{ number_format((float) ($posSale->amt_balance ?: 0), 2) }}</td>
                                                        <td>{{ !empty($posSale->sales_date) ? date('M d, Y', strtotime($posSale->sales_date)) : '—' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="text-center">{!! $posSales->render() !!}</div>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>

                <div class="tab-pane {{ $activeSalesSource === 'app' ? 'active' : '' }}" id="sales-app">
                    @if($ordersLoadError)
                        <div class="alert alert-danger">App sales could not be loaded. Check the Laravel log for details.</div>
                    @elseif(!$tablesReady)
                        <div class="alert alert-warning">The Bigbyte app order tables are missing. Apply the Botkeeping order-table migrations to enable App sales metrics.</div>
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

            @include('bigbyte-app._sales-monthly-chart', [
                'chartTitle' => 'Monthly App Revenue · ' . $currentYear,
                'chartSeries' => ['App' => ['values' => $appMonthlyRevenue, 'color' => '#605ca8']],
            ])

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
                        <div class="text-center">{!! $orders->render() !!}</div>
                    @endif
                </div>
            </div>
                    @endif
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
