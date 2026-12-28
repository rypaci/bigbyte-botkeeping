@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<style>
    .bigbyte-order-history .orders-table-responsive {
        width: 100%;
        overflow-x: auto;
        overflow-y: hidden;
        -webkit-overflow-scrolling: touch;
    }

    .bigbyte-order-history .bigbyte-orders-table {
        width: 100%;
        min-width: 1205px;
        table-layout: fixed;
        margin-bottom: 0;
    }

    .bigbyte-order-history .bigbyte-orders-table th,
    .bigbyte-order-history .bigbyte-orders-table td {
        vertical-align: top;
        overflow-wrap: anywhere;
    }

    .bigbyte-order-history .bigbyte-orders-table th:nth-child(1) { width: 110px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(2) { width: 175px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(3) { width: 185px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(4) { width: 110px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(5) { width: 135px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(6) { width: 95px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(7) { width: 175px; }
    .bigbyte-order-history .bigbyte-orders-table th:nth-child(8) { width: 220px; }

    .bigbyte-order-history .bigbyte-orders-table td:first-child strong {
        white-space: nowrap;
    }

    .bigbyte-order-history .bigbyte-orders-table td:first-child small {
        display: inline-block;
    }
</style>
<div class="content-wrapper bigbyte-order-history">
    <section class="content-header">
        <h1>Orders</h1>
        <p>Customer and subscriber app orders, plus walk-in sales recorded by farm operators and subscribers.</p>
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
                Orders could not be loaded from Botkeeping. The failure was recorded in the Laravel log; refresh the page or have the administrator check the latest error entry.
            </div>
        @elseif(!$tablesReady)
            <div class="alert alert-warning">
                The Bigbyte app order tables are missing required fields or migrations. Apply the Botkeeping order-table migrations to enable these orders.
            </div>
        @else
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Pending Orders</h3>
                    <span class="label label-warning">{{ number_format($pendingOrders->total()) }}</span>
                </div>
                <div class="box-body">
                    @if($pendingOrders->count() === 0)
                        <div class="text-center" style="padding: 32px 15px;">
                            <i class="fa fa-clock-o" style="font-size: 34px; color: #9aa4af;"></i>
                            <h4>No pending orders</h4>
                            <p class="text-muted">New app orders awaiting farm-operator confirmation will appear here.</p>
                        </div>
                    @else
                        @include('bigbyte-app._orders-table', ['orders' => $pendingOrders, 'showCancel' => true, 'showDelete' => false, 'showOverride' => $canOverrideOrderPrices])
                    @endif
                </div>
            </div>

            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Ongoing Orders</h3>
                    <span class="label label-primary">{{ number_format($ongoingOrders->total()) }}</span>
                </div>
                <div class="box-body">
                    @if($ongoingOrders->count() === 0)
                        <div class="text-center" style="padding: 32px 15px;">
                            <i class="fa fa-refresh" style="font-size: 34px; color: #9aa4af;"></i>
                            <h4>No ongoing orders</h4>
                            <p class="text-muted">Orders being processed by the farm operator will appear here.</p>
                        </div>
                    @else
                        @include('bigbyte-app._orders-table', ['orders' => $ongoingOrders, 'showCancel' => true, 'showDelete' => false, 'showOverride' => $canOverrideOrderPrices])
                    @endif
                </div>
            </div>

            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Order History</h3>
                    <span class="label label-success">{{ number_format($completedOrders->total() + $cancelledOrders->total()) }}</span>
                </div>
                <div class="box-body">
                    <ul class="nav nav-tabs" role="tablist" style="margin-bottom: 15px;">
                        <li class="active" role="presentation">
                            <a href="#order-history-completed" role="tab" data-toggle="tab">
                                Completed Orders <span class="label label-success">{{ number_format($completedOrders->total()) }}</span>
                            </a>
                        </li>
                        <li role="presentation">
                            <a href="#order-history-cancelled" role="tab" data-toggle="tab">
                                Cancelled <span class="label label-danger">{{ number_format($cancelledOrders->total()) }}</span>
                            </a>
                        </li>
                    </ul>
                    <div class="tab-content">
                        <div class="tab-pane active" id="order-history-completed" role="tabpanel">
                            @if($completedOrders->count() === 0)
                                <div class="text-center" style="padding: 32px 15px;">
                                    <i class="fa fa-shopping-bag" style="font-size: 34px; color: #9aa4af;"></i>
                                    <h4>No completed orders yet</h4>
                                    <p class="text-muted">Delivered and picked-up orders will appear here.</p>
                                </div>
                            @else
                                @include('bigbyte-app._orders-table', ['orders' => $completedOrders, 'showCancel' => false, 'showDelete' => $canDeleteCompletedOrders])
                                <div class="text-center">{!! $completedOrders->appends(request()->except('completedPage', 'cancelledPage'))->render() !!}</div>
                            @endif
                        </div>
                        <div class="tab-pane" id="order-history-cancelled" role="tabpanel">
                            @if($cancelledOrders->count() === 0)
                                <div class="text-center" style="padding: 32px 15px;">
                                    <i class="fa fa-ban" style="font-size: 34px; color: #9aa4af;"></i>
                                    <h4>No cancelled orders</h4>
                                    <p class="text-muted">Cancelled and rejected orders will appear here.</p>
                                </div>
                            @else
                                @include('bigbyte-app._orders-table', ['orders' => $cancelledOrders, 'showCancel' => false, 'showDelete' => $canDeleteCompletedOrders])
                                <div class="text-center">{!! $cancelledOrders->appends(request()->except('completedPage', 'cancelledPage'))->render() !!}</div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
