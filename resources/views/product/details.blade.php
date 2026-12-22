@extends('layouts.adminlte')

@section('body_classes')

@if(isset($view_name)){{$view_name}}@endif

@endsection

@section('content')

<div class="content-wrapper">
    <div class="row">
        <section class="content-header">
        <div class="col-lg-12 margin-tb">
            <div class="pull-left">
                <h1>Product Details <a href="{{ route('product.create') }}" class="btn btn-primary btn-xs" title="Add New Product"><i class="fa fa-plus" aria-hidden="true"></i></a></h1>
            </div>
        </div>
        <div style="clear: both;"></div>

        <div class="col-lg-12">
            <h1><strong>{{ $productName->name }}</strong> ( Vendors/Suppliers: {{ $vendorName->first_name }} {{ $vendorName->middle_name }} {{ $vendorName->last_name }}{{ $vendorName->company_name }} )</h1>
        </div>
        </section>
    </div>

    @if ($message = Session::get('success'))
        <div class="alert alert-success alert-product">
            <p>{{ $message }}</p>
        </div>
    @endif
    @if ($message = Session::get('error'))
        <div class="alert alert-danger alert-product"><p>{{ $message }}</p></div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">
            @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <section class="content">
        <ul class="nav nav-tabs" role="tablist">
            <li role="presentation" class="{{ $activeTab === 'standard' ? 'active' : '' }}">
                <a href="#standard-stock" aria-controls="standard-stock" role="tab" data-toggle="tab">Stock Details</a>
            </li>
            @if ($variantsReady && count($variants))
                <li role="presentation" class="{{ $activeTab === 'variants' ? 'active' : '' }}">
                    <a href="#variant-stock" aria-controls="variant-stock" role="tab" data-toggle="tab">Variant Restocks</a>
                </li>
            @endif
        </ul>

        <div class="tab-content" style="padding-top: 15px;">
        <div role="tabpanel" class="tab-pane {{ $activeTab === 'standard' ? 'active' : '' }}" id="standard-stock">
        <div class="table-responsive">
            {!! Form::open(array('url' => 'product/details','method'=>'POST')) !!}
            <table class="table table-bordered table-striped table-hover" style="width:100%">
                <tr>
                    <th>No</th>
                    <th>Quantity</th>
                    <th>Date</th>
                </tr>
            {{-- */ $x=0; /* --}}
            @foreach ($details as $key => $item)
                @if(empty($item->inv_id))
                @else
                <tr>
                    <td width = "150">{{ ++$i }} {!! Form::hidden('invrow['.$x.'][inv_id]', $item->inv_id, ['class' => 'form-control']) !!}</td>
                    <td width = "150">{!! Form::text('invrow['.$x.'][added_qty]', $item->added_qty, ['class' => 'form-control']) !!}</td>
                    <td width = "150" align="right">{{ $item->date }}</td>
                    <td>
                        <button type="submit" class="btn btn-primary btn-xs" title="Update Stocks"><i class="fa fa-save"></i></button>
                        <a class="btn btn-danger btn-xs" href="{{ route('product.get.detailsdestroy', $item->inv_id) }}" onclick = 'return confirm("Are you sure to remove this stock details?")'><i class="fa fa-trash"></i></a>
                    </td>
                </tr>
                @endif
                {{-- */ $x++; /* --}}
            @endforeach
            </table>
            {!! Form::close() !!}
            <div class="row" style="margin-right: 0px; margin-left: 0px;">
                <div class="col-md-6">
                    <div class="pagination" style="margin:0;">{!! $details->render() !!}</div>
                </div>
                <div class="col-md-6" style="text-align: right;">
                    <a href="{{ url('/product') }}" class="btn btn-primary"><i class="fa fa-chevron-left"></i> Back</a>
                    <a href="{{ url('/product/details/add-stock', $productID->id) }}" class="btn btn-primary"><i class="fa fa-plus"></i> Add Stocks</a>
                    <!--<a href="{{ url('/inventory') }}" class="btn btn-primary">Go to stocks inventory</a>-->
                    <a href="{{ url('/point-of-sale/inventory') }}" class="btn btn-primary">Go to POS stocks inventory</a>
                </div>
            </div>
        </div>
        </div>

        @if ($variantsReady && count($variants))
        <div role="tabpanel" class="tab-pane {{ $activeTab === 'variants' ? 'active' : '' }}" id="variant-stock">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Restock a product variant</strong></div>
                <div class="panel-body">
                    <p>Each restock is recorded against its selected variant and added to the inventory history.</p>
                    <form method="POST" action="{{ url('product/details/variant-restock') }}" class="form-inline">
                        {{ csrf_field() }}
                        <input type="hidden" name="product_id" value="{{ $productID->id }}">
                        <div class="form-group" style="margin: 0 8px 8px 0;">
                            <label for="variant_id">Variant</label>
                            <select id="variant_id" name="variant_id" class="form-control" required>
                                <option value="">Select variant</option>
                                @foreach ($variants as $variant)
                                    <option value="{{ $variant->id }}" {{ (string) old('variant_id') === (string) $variant->id ? 'selected' : '' }}>
                                        {{ $variant->variant_name }} ({{ (int) $variant->stock_qty }} in stock)
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group" style="margin: 0 8px 8px 0;">
                            <label for="variant_quantity">Quantity</label>
                            <input id="variant_quantity" type="number" min="1" step="1" name="quantity" value="{{ old('quantity') }}" class="form-control" required>
                        </div>
                        <div class="form-group" style="margin: 0 8px 8px 0;">
                            <label for="variant_batch_code">Batch code</label>
                            <input id="variant_batch_code" type="text" maxlength="50" name="batch_code" value="{{ old('batch_code') }}" class="form-control" placeholder="Optional">
                        </div>
                        <div class="form-group" style="margin: 0 8px 8px 0;">
                            <label for="variant_expiry_date">Expiry date</label>
                            <input id="variant_expiry_date" type="date" name="expiry_date" value="{{ old('expiry_date') }}" class="form-control">
                        </div>
                        <div class="form-group" style="margin: 0 8px 8px 0;">
                            <label for="variant_batch_note">Note</label>
                            <input id="variant_batch_note" type="text" maxlength="255" name="batch_note" value="{{ old('batch_note') }}" class="form-control" placeholder="Optional">
                        </div>
                        <button type="submit" class="btn btn-primary" style="margin-bottom: 8px;"><i class="fa fa-plus"></i> Record restock</button>
                    </form>
                </div>
            </div>

            <h3>Variant restock history</h3>
            <div class="table-responsive">
                <table class="table table-bordered table-striped table-hover">
                    <thead>
                        <tr><th>Date</th><th>Variant</th><th>Quantity received</th><th>Batch</th><th>Expiry</th><th>Note</th><th>Recorded by</th></tr>
                    </thead>
                    <tbody>
                    @forelse ($variantRestocks as $restock)
                        <tr>
                            <td>{{ $restock->received_date }}</td>
                            <td>{{ $restock->variant_name ?: 'Removed variant' }}</td>
                            <td>{{ $restock->original_qty }}</td>
                            <td>{{ $restock->batch_code }}</td>
                            <td>{{ $restock->expiry_date ?: '—' }}</td>
                            <td>{{ $restock->note ?: '—' }}</td>
                            <td>{{ $restock->added_by_name ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center">No variant restocks recorded yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="pagination" style="margin: 0;">{!! $variantRestocks->appends(['tab' => 'variants'])->render() !!}</div>
            <div style="text-align: right; margin-top: 12px;">
                <a href="{{ url('/product') }}" class="btn btn-primary"><i class="fa fa-chevron-left"></i> Back</a>
                <a href="{{ url('/point-of-sale/inventory') }}" class="btn btn-primary">Go to POS stocks inventory</a>
            </div>
        </div>
        @endif
        </div>
    </section>
</div>
@endsection

<style type="text/css">
    ul.pagination{
        margin: 0px;
    }
</style>
