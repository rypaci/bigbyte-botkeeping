@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Orders</h1>
        <p>Customer and subscriber orders received from the Bigbyte app.</p>
    </section>

    <section class="content">
        @if(!$tablesReady)
            <div class="alert alert-warning">
                The Bigbyte app order tables are not available yet. Run the Botkeeping order-table migration to enable these orders.
            </div>
        @else
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Outgoing Orders</h3>
                    <span class="label label-primary">{{ number_format($outgoingOrders->total()) }}</span>
                </div>
                <div class="box-body">
                    @if($outgoingOrders->count() === 0)
                        <div class="text-center" style="padding: 32px 15px;">
                            <i class="fa fa-truck" style="font-size: 34px; color: #9aa4af;"></i>
                            <h4>No outgoing orders</h4>
                            <p class="text-muted">New app orders will appear here until delivery is confirmed.</p>
                        </div>
                    @else
                        @include('bigbyte-app._orders-table', ['orders' => $outgoingOrders])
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
                            <h4>No completed app orders yet</h4>
                            <p class="text-muted">Orders move here after a customer confirms receipt in the Bigbyte app.</p>
                        </div>
                    @else
                        @include('bigbyte-app._orders-table', ['orders' => $completedOrders])
                    @endif
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
