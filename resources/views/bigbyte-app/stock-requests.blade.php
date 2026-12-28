@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Stock Requests</h1>
        <p>Farm-operator and subscriber stock requests from the Bigbyte app. Approving a request adds stock to Botkeeping inventory.</p>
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
                        'showActions' => $canReviewStockRequests,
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
                                                $overriddenAt = !empty($req->overridden_at)
                                                    ? \Carbon\Carbon::parse($req->overridden_at, 'Asia/Manila')
                                                    : null;
                                                $overrideChanges = !empty($req->override_changes) ? json_decode($req->override_changes, true) : null;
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
                                                    @if(!empty($req->review_note))
                                                        <div style="margin-top:5px;"><small class="{{ $status === 'rejected' ? 'text-danger' : 'text-muted' }}"><strong>{{ $status === 'rejected' ? 'Rejection reason:' : 'Review note:' }}</strong> {{ $req->review_note }}</small></div>
                                                    @endif
                                                    @if(!empty($req->overridden_by_name))
                                                        <div style="margin-top:5px;"><small class="text-info"><i class="fa fa-pencil"></i> Overridden by {{ $req->overridden_by_name }}@if($overriddenAt) on {{ $overriddenAt->format('M d, Y h:i A') }}@endif</small></div>
                                                        @if(is_array($overrideChanges) && isset($overrideChanges['before'], $overrideChanges['after']))
                                                            <details><summary><small>View original and updated values</small></summary>
                                                                <small class="text-muted">Original: {{ number_format((int) $overrideChanges['before']['quantity']) }} units; batch {{ $overrideChanges['before']['batch_code'] ?: '-' }}; expiry {{ $overrideChanges['before']['expiry_date'] ?: '-' }}; {{ $overrideChanges['before']['batch_note'] ?: 'no note' }}</small><br>
                                                                <small class="text-muted">Updated: {{ number_format((int) $overrideChanges['after']['quantity']) }} units; batch {{ $overrideChanges['after']['batch_code'] ?: '-' }}; expiry {{ $overrideChanges['after']['expiry_date'] ?: '-' }}; {{ $overrideChanges['after']['batch_note'] ?: 'no note' }}</small>
                                                                @if(!empty($overrideChanges['history']) && is_array($overrideChanges['history']))
                                                                    <ul style="padding-left:18px; margin:5px 0 0;">
                                                                        @foreach($overrideChanges['history'] as $change)
                                                                            <li><small>{{ $change['by'] or 'Admin' }} @if(!empty($change['at'])){{ \Carbon\Carbon::parse($change['at'], 'Asia/Manila')->format('M d, Y h:i A') }}@endif: {{ (int) $change['before']['quantity'] }} → {{ (int) $change['after']['quantity'] }} units</small></li>
                                                                        @endforeach
                                                                    </ul>
                                                                @endif
                                                            </details>
                                                        @endif
                                                    @endif
                                                    @if(empty($req->batch_code) && empty($req->expiry_date) && empty($req->batch_note) && empty($req->review_note))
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
                                                    <td style="min-width: 260px;">
                                                        @if($status === 'pending')
                                                            <button type="button" class="btn btn-info btn-xs" data-toggle="modal" data-target="#stock-request-override-{{ $req->id }}" style="margin:0 4px 4px 0;">
                                                                <i class="fa fa-pencil"></i> Override
                                                            </button>
                                                            <div class="modal fade" id="stock-request-override-{{ $req->id }}" tabindex="-1" role="dialog" aria-labelledby="stock-request-override-title-{{ $req->id }}">
                                                                <div class="modal-dialog" role="document">
                                                                    <div class="modal-content">
                                                                        <form method="POST" action="{{ url('bigbyte-app/stock-requests/'.$req->id.'/override') }}">
                                                                            {{ csrf_field() }}
                                                                            <div class="modal-header" style="border-bottom:1px solid #e5e9ef;">
                                                                                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                                                                                <h4 class="modal-title" id="stock-request-override-title-{{ $req->id }}"><i class="fa fa-pencil text-aqua"></i> Override stock request</h4>
                                                                                <p class="text-muted" style="margin:6px 20px 0 0;">{{ $req->product_name }}</p>
                                                                            </div>
                                                                            <div class="modal-body" style="padding:20px;">
                                                                                <div class="alert alert-info" style="padding:10px 12px; margin-bottom:18px;"><i class="fa fa-info-circle"></i> The override will be recorded with your name and the time it is saved.</div>
                                                                                <div class="form-group">
                                                                                    <label for="stock-request-quantity-{{ $req->id }}">Quantity</label>
                                                                                    <input id="stock-request-quantity-{{ $req->id }}" class="form-control" type="number" name="quantity" min="1" max="1000000" value="{{ (int)$req->quantity }}" required>
                                                                                </div>
                                                                                <div class="form-group">
                                                                                    <label for="stock-request-batch-{{ $req->id }}">Batch code</label>
                                                                                    <input id="stock-request-batch-{{ $req->id }}" class="form-control" type="text" name="batch_code" maxlength="50" value="{{ $req->batch_code }}" placeholder="Enter batch code">
                                                                                </div>
                                                                                <div class="form-group">
                                                                                    <label for="stock-request-expiry-{{ $req->id }}">Expiry date</label>
                                                                                    <input id="stock-request-expiry-{{ $req->id }}" class="form-control" type="date" name="expiry_date" value="{{ $req->expiry_date }}">
                                                                                </div>
                                                                                <div class="form-group" style="margin-bottom:0;">
                                                                                    <label for="stock-request-note-{{ $req->id }}">Batch note</label>
                                                                                    <textarea id="stock-request-note-{{ $req->id }}" class="form-control" name="batch_note" maxlength="255" rows="3" placeholder="Add a note about this stock batch">{{ $req->batch_note }}</textarea>
                                                                                </div>
                                                                            </div>
                                                                            <div class="modal-footer" style="border-top:1px solid #e5e9ef;">
                                                                                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                                                                <button type="submit" class="btn btn-info"><i class="fa fa-save"></i> Save override</button>
                                                                            </div>
                                                                        </form>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <form method="POST" action="{{ url('bigbyte-app/stock-requests/'.$req->id.'/approve') }}" style="display:inline-block; margin:0 4px 4px 0;" onsubmit="return confirm('Approve this request and add {{ (int)$req->quantity }} to {{ addslashes($req->product_name) }}?');">
                                                                {{ csrf_field() }}
                                                                <button type="submit" class="btn btn-success btn-xs" {{ $canApprove ? '' : 'disabled' }} title="{{ $canApprove ? 'Approve and add stock' : 'Product must be Active to approve' }}">
                                                                    <i class="fa fa-check"></i> Approve
                                                                </button>
                                                            </form>
                                                            @include('bigbyte-app._reject-stock-request-modal', ['stockRequest' => $req])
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
