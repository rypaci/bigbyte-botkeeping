@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Stock Requests</h1>
        <p>Farm-operator stock requests from the Bigbyte app. Approving a request adds stock to Botkeeping inventory.</p>
    </section>

    <section class="content">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        @if($requestsLoadError)
            <div class="alert alert-danger">Stock requests could not be loaded. Check the Laravel log for details.</div>
        @elseif(!$tablesReady)
            <div class="alert alert-warning">The stock request table is missing. Run <code>php artisan migrate</code> in Botkeeping.</div>
        @else
            @php
                $statusBoxes = [
                    [
                        'title' => 'Pending Requests',
                        'labelClass' => 'label-warning',
                        'icon' => 'fa-inbox',
                        'emptyMsg' => 'No pending stock requests',
                        'requests' => $pendingRequests,
                        'count' => $pendingCount,
                        'showActions' => true,
                    ],
                    [
                        'title' => 'Approved Requests',
                        'labelClass' => 'label-success',
                        'icon' => 'fa-check',
                        'emptyMsg' => 'No approved stock requests',
                        'requests' => $approvedRequests,
                        'count' => $approvedCount,
                        'showActions' => false,
                    ],
                    [
                        'title' => 'Rejected Requests',
                        'labelClass' => 'label-danger',
                        'icon' => 'fa-times',
                        'emptyMsg' => 'No rejected stock requests',
                        'requests' => $rejectedRequests,
                        'count' => $rejectedCount,
                        'showActions' => false,
                    ],
                ];
            @endphp

            @foreach($statusBoxes as $box)
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">{{ $box['title'] }}</h3>
                        <span class="label {{ $box['labelClass'] }}">{{ number_format($box['count']) }}</span>
                    </div>
                    <div class="box-body">
                        @if($box['requests']->count() === 0)
                            <div class="text-center" style="padding: 32px 15px;">
                                <i class="fa {{ $box['icon'] }}" style="font-size: 34px; color: #9aa4af;"></i>
                                <h4>{{ $box['emptyMsg'] }}</h4>
                                <p class="text-muted">{{ strtolower($box['title']) }} sent by farm operators from the app will appear here.</p>
                            </div>
                        @else
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped table-hover">
                                    <thead>
                                        <tr>
                                            <th>Requested</th>
                                            <th>Product</th>
                                            <th class="text-right">Qty</th>
                                            <th>Batch / Note</th>
                                            <th>Requested by</th>
                                            <th>Reviewed by</th>
                                            @if($box['showActions'])
                                                <th>Action</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($box['requests'] as $req)
                                            <?php
                                                $status = strtolower((string) $req->status);
                                                $label = $status === 'approved' ? 'success' : ($status === 'rejected' ? 'danger' : 'warning');
                                                $productStatus = isset($req->inventory_status) ? (string) $req->inventory_status : '';
                                                $canApprove = $status === 'pending' && $productStatus === 'Active';
                                                $requestedAt = !empty($req->created_at)
                                                    ? \Carbon\Carbon::parse($req->created_at, 'Asia/Manila')
                                                    : null;
                                                $reviewedAt = !empty($req->reviewed_at)
                                                    ? \Carbon\Carbon::parse($req->reviewed_at, 'Asia/Manila')
                                                    : null;
                                            ?>
                                            <tr>
                                                <td>
                                                    @if($requestedAt)
                                                        {{ $requestedAt->format('M d, Y') }}<br>
                                                        <small class="text-muted">{{ $requestedAt->format('h:i A') }}</small>
                                                    @else
                                                        <span class="text-muted">-</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    <strong>{{ $req->product_name }}</strong>
                                                    @if($productStatus !== '')
                                                        <br><small class="text-muted">Product: {{ $productStatus }}</small>
                                                    @endif
                                                </td>
                                                <td class="text-right">{{ number_format((int) $req->quantity) }}</td>
                                                <td>
                                                    @if(!empty($req->batch_code))<div><small>Batch: {{ $req->batch_code }}</small></div>@endif
                                                    @if(!empty($req->expiry_date))<div><small>Expiry: {{ $req->expiry_date }}</small></div>@endif
                                                    @if(!empty($req->batch_note))<div><small class="text-muted">{{ $req->batch_note }}</small></div>@endif
                                                    @if(empty($req->batch_code) && empty($req->expiry_date) && empty($req->batch_note))
                                                        <span class="text-muted">-</span>
                                                    @endif
                                                </td>
                                                <td>{{ $req->requested_by_name ?: 'Farm operator' }}</td>
                                                <td>
                                                    @if(!empty($req->reviewed_by_name))
                                                        {{ $req->reviewed_by_name }}
                                                    @else
                                                        <span class="text-muted">-</span>
                                                    @endif
                                                    @if($reviewedAt)
                                                        <br><small class="text-muted">{{ $reviewedAt->format('M d, Y') }}<br>{{ $reviewedAt->format('h:i A') }}</small>
                                                    @endif
                                                </td>
                                                @if($box['showActions'])
                                                    <td style="white-space: nowrap;">
                                                        @if($status === 'pending')
                                                            <form method="POST" action="{{ url('bigbyte-app/stock-requests/'.$req->id.'/approve') }}" style="display:inline-block; margin:0 4px 4px 0;" onsubmit="return confirm('Approve this request and add {{ (int)$req->quantity }} to {{ addslashes($req->product_name) }}?');">
                                                                {{ csrf_field() }}
                                                                <button type="submit" class="btn btn-success btn-xs" {{ $canApprove ? '' : 'disabled' }} title="{{ $canApprove ? 'Approve and add stock' : 'Product must be Active to approve' }}">
                                                                    <i class="fa fa-check"></i> Approve
                                                                </button>
                                                            </form>
                                                            <form method="POST" action="{{ url('bigbyte-app/stock-requests/'.$req->id.'/reject') }}" style="display:inline-block; margin:0;" onsubmit="return confirm('Reject this stock request?');">
                                                                {{ csrf_field() }}
                                                                <button type="submit" class="btn btn-default btn-xs"><i class="fa fa-times"></i> Reject</button>
                                                            </form>
                                                        @else
                                                            <span class="text-muted">-</span>
                                                        @endif
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <div class="text-center">{!! $box['requests']->render() !!}</div>
                        @endif
                    </div>
                </div>
                @if($box['title'] === 'Approved Requests')
                    <div class="box box-info">
                        <div class="box-header with-border">
                            <h3 class="box-title">Added by Admin</h3>
                            @if($adminStockHistoryReady)
                                <span class="label label-info">{{ number_format($adminStockAdditions->total()) }}</span>
                            @endif
                        </div>
                        <div class="box-body">
                            @if(!$adminStockHistoryReady)
                                <div class="alert alert-warning" style="margin-bottom: 0;">
                                    Admin stock history is not configured yet. Run <code>php artisan migrate</code> in Botkeeping.
                                </div>
                            @elseif($adminStockAdditions->count() === 0)
                                <div class="text-center" style="padding: 24px 15px;">
                                    <i class="fa fa-cubes" style="font-size: 30px; color: #9aa4af;"></i>
                                    <h4>No direct admin stock additions yet</h4>
                                    <p class="text-muted">Stock added directly by an admin or branch manager will appear here.</p>
                                </div>
                            @else
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped table-hover">
                                        <thead>
                                            <tr>
                                                <th>Added</th>
                                                <th>Product</th>
                                                <th class="text-right">Qty</th>
                                                <th>Batch / Note</th>
                                                <th>Added by</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($adminStockAdditions as $addition)
                                                <tr>
                                                    <td>
                                                        {{ \Carbon\Carbon::parse($addition->received_date, 'Asia/Manila')->format('M d, Y') }}
                                                        @if(!empty($addition->created_at))
                                                            <br><small class="text-muted">{{ \Carbon\Carbon::parse($addition->created_at, 'Asia/Manila')->format('h:i A') }}</small>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        <strong>{{ $addition->product_name }}</strong>
                                                        @if(!empty($addition->variant_name))
                                                            <br><small class="text-muted">Variant: {{ $addition->variant_name }}</small>
                                                        @endif
                                                    </td>
                                                    <td class="text-right">{{ number_format((int) $addition->original_qty) }}</td>
                                                    <td>
                                                        @if(!empty($addition->batch_code))<div><small>Batch: {{ $addition->batch_code }}</small></div>@endif
                                                        @if(!empty($addition->expiry_date))<div><small>Expiry: {{ $addition->expiry_date }}</small></div>@endif
                                                        @if(!empty($addition->note))<div><small class="text-muted">{{ $addition->note }}</small></div>@endif
                                                        @if(empty($addition->batch_code) && empty($addition->expiry_date) && empty($addition->note))
                                                            <span class="text-muted">-</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        {{ $addition->added_by_name ?: ucwords(str_replace('_', ' ', $addition->added_by_role)) }}
                                                        <br><small class="text-muted">{{ ucwords(str_replace('_', ' ', $addition->added_by_role)) }}</small>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div class="text-center">{!! $adminStockAdditions->render() !!}</div>
                            @endif
                        </div>
                    </div>
                @endif
            @endforeach
        @endif
    </section>
</div>
@endsection
