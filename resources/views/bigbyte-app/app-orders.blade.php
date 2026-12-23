@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>App Orders</h1>
        <p>Orders waiting for farm-operator confirmation.</p>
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
                Pending app orders could not be loaded. The failure was recorded in the Laravel log; refresh the page or have the administrator check the latest error entry.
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
                            <h4>No pending app orders</h4>
                            <p class="text-muted">New orders waiting for farm-operator confirmation will appear here.</p>
                        </div>
                    @else
                        @include('bigbyte-app._orders-table', ['orders' => $pendingOrders, 'showCancel' => true, 'showDelete' => false, 'showOverride' => $canOverrideOrderPrices])
                    @endif
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
