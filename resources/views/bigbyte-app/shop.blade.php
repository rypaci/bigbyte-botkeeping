@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('header_style_postload')
    @parent
    <style>
        .bigbyte-shop-grid { display: flex; flex-wrap: wrap; }
        .bigbyte-shop-grid > [class*="col-"] { display: flex; margin-bottom: 18px; }
        .bigbyte-shop-card {
            display: flex;
            flex-direction: column;
            width: 100%;
            min-height: 480px;
            margin-bottom: 0;
            overflow: visible;
            border: 1px solid #d5dce5;
            border-radius: 16px;
            box-shadow: 0 2px 8px rgba(32, 60, 150, 0.08);
        }
        .bigbyte-shop-image { flex: 0 0 210px; height: 210px; display: flex; align-items: center; justify-content: center; background: #e8eef3; overflow: hidden; border-radius: 15px 15px 0 0; }
        .bigbyte-shop-image img { width: 100%; height: 100%; object-fit: cover; }
        .bigbyte-shop-image img.bigbyte-shop-no-image { object-fit: contain; padding: 0; background: #fff; border: 1px solid #d5dce5; }
        .bigbyte-shop-placeholder { color: #718096; text-align: center; }
        .bigbyte-shop-placeholder i { display: block; font-size: 38px; margin-bottom: 6px; }
        .bigbyte-shop-card .box-body { flex: 1; min-height: 0; padding: 16px; display: flex; flex-direction: column; }
        .bigbyte-shop-card h3 { min-height: 42px; max-height: 42px; overflow: hidden; margin: 0 0 12px; font-size: 17px; line-height: 21px; font-weight: 600; }
        .bigbyte-shop-price { margin-bottom: 10px; color: #203c96; font-size: 19px; font-weight: 700; }
        .bigbyte-shop-card .text-muted { min-height: 22px; }
        .bigbyte-shop-variants { flex: 1; max-height: 105px; overflow-y: auto; margin: 12px 0 0; padding-left: 18px; color: #596579; font-size: 12px; }
        .bigbyte-shop-variants li { margin-bottom: 3px; }
        .bigbyte-shop-card .box-footer { min-height: 70px; margin-top: auto; padding: 15px; border-top: 1px solid #edf0f4; border-radius: 0 0 16px 16px; }
        .bigbyte-shop-content { padding-top: 8px; }
        .bigbyte-shop-search { display: flex; justify-content: flex-end; align-items: center; margin: 8px 0; }
        .bigbyte-shop-edit-menu { min-width: 230px; padding: 6px; }
        .bigbyte-shop-edit-menu li a { margin: 3px 0; padding: 10px 12px; border: 1px solid #d5dce5; border-radius: 8px; }
        .bigbyte-shop-card .btn-group.open { z-index: 1001; }
    </style>
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <h1>Shop</h1>
        <p>Products shown in the BigByte App shop. Edit a product to update its details and size variants.</p>
    </section>

    <section class="content bigbyte-shop-content">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        <form method="GET" action="{{ url('bigbyte-app/shop') }}" class="form-inline bigbyte-shop-search" role="search">
            <input type="hidden" name="status" value="{{ $status }}">
            <div class="input-group" style="max-width: 520px; width: 100%;">
                <label class="sr-only" for="bigbyte-shop-search">Search shop products</label>
                <input id="bigbyte-shop-search" type="search" name="search" class="form-control" value="{{ $search }}" placeholder="Search products, SKU, barcode, or supplier" maxlength="100">
                <span class="input-group-btn">
                    <button class="btn btn-primary" type="submit" aria-label="Search shop">
                        <i class="fa fa-search"></i> Search
                    </button>
                </span>
            </div>
            @if($search !== '')
                <a class="btn btn-default" href="{{ url('bigbyte-app/shop?status=' . $status) }}" style="margin-left: 6px;">Clear</a>
            @endif
        </form>

        <ul class="nav nav-tabs" style="margin-bottom: 20px;">
            <li class="{{ $status === 'Active' ? 'active' : '' }}">
                <a href="{{ url('bigbyte-app/shop?status=Active' . ($search !== '' ? '&search=' . urlencode($search) : '')) }}" {{ $status === 'Active' ? 'aria-current=page' : '' }}>Active</a>
            </li>
            <li class="{{ $status === 'Inactive' ? 'active' : '' }}">
                <a href="{{ url('bigbyte-app/shop?status=Inactive' . ($search !== '' ? '&search=' . urlencode($search) : '')) }}" {{ $status === 'Inactive' ? 'aria-current=page' : '' }}>Inactive</a>
            </li>
        </ul>

        <div class="row bigbyte-shop-grid">
            @forelse($products as $product)
                @php
                    $shopGroup = $shopGroupsByProduct->get((int) $product->id);
                    $photoProductId = $shopGroup && (int) $shopGroup->display_photo_product_id > 0
                        ? (int) $shopGroup->display_photo_product_id
                        : (int) $product->id;
                    $productImages = $imagesByProduct->get($photoProductId);
                    $productImage = $productImages ? $productImages->first() : null;
                    $variants = $variantsByProduct->get($product->id, collect());
                    $supplier = trim(($product->company_name ?: trim(($product->first_name ?: '') . ' ' . ($product->last_name ?: ''))));
                    $cardTitle = $shopGroup && trim((string) $shopGroup->display_title) !== '' ? $shopGroup->display_title : $product->name;
                    $cardPrice = $shopGroup && $shopGroup->display_price !== null ? $shopGroup->display_price : $product->price;
                @endphp
                <div class="col-lg-3 col-md-4 col-sm-6 col-xs-12">
                    <div class="box box-default bigbyte-shop-card">
                        <div class="bigbyte-shop-image">
                            @if($productImage && $productImage->image_name)
                                <img src="{{ url('api/v1/product-images/' . $productImage->id) }}"
                                     alt="{{ $cardTitle }}"
                                     onerror="this.onerror=null;this.src='{{ asset('images/no_image.jpg') }}';this.classList.add('bigbyte-shop-no-image');this.alt='No image uploaded';">
                            @else
                                <img class="bigbyte-shop-no-image" src="{{ asset('images/no_image.jpg') }}" alt="No image uploaded">
                            @endif
                        </div>
                        <div class="box-body">
                            <h3 title="{{ $cardTitle }}">{{ $cardTitle }}</h3>
                            @if($shopGroup && trim((string) $shopGroup->display_description) !== '')
                                <p class="text-muted" style="min-height: 0; margin: -6px 0 8px;">{{ $shopGroup->display_description }}</p>
                            @endif
                            <div class="bigbyte-shop-price">&#8369;{{ number_format((float) $cardPrice, 2) }}</div>
                            <div class="text-muted small" style="margin: 8px 0;">
                                @if($shopGroup)
                                    {{ max(0, (int) $shopGroup->combined_stock) }} combined stock
                                @elseif((bool) $product->has_variants)
                                    Stock shown per size
                                @else
                                    {{ max(0, (int) $product->stock_remaining) }} in stock
                                @endif
                            </div>
                            <div class="text-muted">
                                {{ $supplier ?: 'No supplier' }}
                                <span class="pull-right label {{ $product->inventory_status === 'Active' ? 'label-success' : 'label-default' }}">
                                    {{ $product->inventory_status ?: 'Unknown' }}
                                </span>
                            </div>
                            @if($shopGroup)
                                <ul class="bigbyte-shop-variants">
                                    @foreach($shopGroup->member_names as $memberName)
                                        <li>{{ $memberName }}</li>
                                    @endforeach
                                </ul>
                            @elseif((bool) $product->has_variants && $variants->count())
                                <ul class="bigbyte-shop-variants">
                                    @foreach($variants as $variant)
                                        <li>
                                            {{ $variant->variant_name }}
                                            @if($variant->price_override !== null)
                                                · &#8369;{{ number_format((float) $variant->price_override, 2) }}
                                            @endif
                                            · {{ (int) $variant->stock_qty }} in stock
                                        </li>
                                    @endforeach
                                </ul>
                            @elseif((bool) $product->has_variants)
                                <p class="text-warning small" style="margin-top: 10px;">No size options configured.</p>
                            @endif
                        </div>
                        <div class="box-footer text-right">
                            @if($shopGroup)
                                <div class="btn-group">
                                    <button type="button" class="btn btn-primary btn-sm dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                        <i class="fa fa-edit"></i> Choose item to edit <span class="caret"></span>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-right bigbyte-shop-edit-menu">
                                        @foreach($shopGroup->member_ids as $memberIndex => $memberId)
                                            <li><a href="{{ url('bigbyte-app/shop/' . $memberId . '/edit') }}">{{ $shopGroup->member_names[$memberIndex] or 'Shop item' }}</a></li>
                                        @endforeach
                                    </ul>
                                </div>
                            @else
                                <a class="btn btn-primary btn-sm" href="{{ url('bigbyte-app/shop/' . $product->id . '/edit') }}">
                                    <i class="fa fa-edit"></i> Edit product
                                </a>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-xs-12">
                    <div class="box box-default">
                        <div class="box-body text-muted">
                            @if($search !== '')
                                No {{ strtolower($status) }} products matched “{{ $search }}”.
                            @else
                                No {{ strtolower($status) }} products found.
                            @endif
                        </div>
                    </div>
                </div>
            @endforelse
        </div>

        <div class="text-center">{{ $products->links() }}</div>
    </section>
</div>
@endsection
