@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Orders</h1>
        <p>Customer and subscriber app orders plus walk-in sales recorded by farm operators.</p>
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
                        @include('bigbyte-app._orders-table', ['orders' => $pendingOrders, 'showCancel' => true, 'showDelete' => false])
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
                        @include('bigbyte-app._orders-table', ['orders' => $ongoingOrders, 'showCancel' => true, 'showDelete' => false])
                    @endif
                </div>
            </div>

            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Completed Orders</h3>
                    <span class="label label-success">{{ number_format($completedOrders->total()) }}</span>
                </div>
                <div class="box-body">
                    @if($completedOrders->count() === 0)
                        <div class="text-center" style="padding: 32px 15px;">
                            <i class="fa fa-shopping-bag" style="font-size: 34px; color: #9aa4af;"></i>
                            <h4>No completed orders yet</h4>
                            <p class="text-muted">Delivered, rejected, and cancelled orders will appear here.</p>
                        </div>
                    @else
                        @include('bigbyte-app._orders-table', ['orders' => $completedOrders, 'showCancel' => false, 'showDelete' => $canDeleteCompletedOrders])
                    @endif
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
