@extends('layouts.adminlte')

@section('body_classes')
    @if(isset($view_name)){{ $view_name }}@endif
@endsection

@section('content')
<div class="content-wrapper">
    <section class="content-header">
        <a class="btn btn-default pull-right" href="{{ url('bigbyte-app/shop') }}">Back to Shop</a>
        <h1>Edit Shop Product</h1>
        <p>Changes here update the product and options used by the BigByte App shop.</p>
    </section>

    <section class="content">
        @if(count($errors) > 0)
            <div class="alert alert-danger">
                <strong>Review the product details.</strong>
                <ul style="margin-bottom: 0;">
                    @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif
        @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

        @php
            $checkedRecommendationIds = old('recommendations_submitted')
                ? array_map('intval', (array) old('recommended_product_ids', []))
                : $selectedRecommendationIds;
            $editVariants = old('variants', $variants->toArray());
            $checkedShopGroupIds = old('shop_group_submitted')
                ? array_map('intval', (array) old('shop_group_product_ids', []))
                : $shopGroupProductIds;
            $shopDisplayTitleValue = old('shop_display_title', $shopDisplayGroup->display_title ?? $product->name);
            $shopDisplayDescriptionValue = old('shop_display_description', $shopDisplayGroup->display_description ?? $product->description);
            $shopDisplayPriceValue = old('shop_display_price', $shopDisplayGroup->display_price ?? '');
            $shopDisplayPhotoProductId = (int) old('shop_display_photo_product_id', $shopDisplayGroup->display_photo_product_id ?? $product->id);
            $selectedPhotoRows = $shopPhotoImages->get($shopDisplayPhotoProductId, collect());
            $selectedPhotoRow = $selectedPhotoRows->first();
        @endphp

        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Product details</h3></div>
            <form id="bigbyte-app-product-edit-form" method="POST" enctype="multipart/form-data" action="{{ url('bigbyte-app/shop/' . $product->id) }}">
                {{ csrf_field() }}
                <input type="hidden" name="_method" value="PATCH">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="product_image">Shop card photo</label>
                                <div style="max-width: 460px; height: 240px; padding: 8px; margin-bottom: 10px; display: flex; align-items: center; justify-content: center; background: #e8eef3; border: 1px solid #d5dce5; border-radius: 8px;">
                                    <img id="product-image-preview"
                                         src="{{ $productImage ? asset('uploads/images/' . $productImage->image_name) : asset('images/no_image.jpg') }}"
                                         alt="{{ $productImage ? $product->name : 'No image uploaded' }}"
                                         style="max-width: 100%; max-height: 100%; object-fit: contain;"
                                         onerror="this.onerror=null;this.src='{{ asset('images/no_image.jpg') }}';this.alt='No image uploaded';">
                                </div>
                                <input id="product_image" class="form-control" type="file" name="product_image" accept="image/jpeg,image/png,image/gif,image/webp">
                                <p class="help-block">Choose a new photo to replace the current shop card image. JPG, PNG, GIF, or WebP, up to 5 MB.</p>
                            </div>
                            <div class="form-group">
                                <label for="name">Product name</label>
                                <input id="name" class="form-control" name="name" value="{{ old('name', $product->name) }}" required>
                            </div>
                            <div class="form-group">
                                <label for="description">Product description</label>
                                <textarea id="description" class="form-control" name="description" rows="4" maxlength="255" placeholder="Describe this product for customers">{{ old('description', $product->description) }}</textarea>
                                <p class="help-block">Shown in the product details in the BigByte app shop.</p>
                            </div>
                            <div class="form-group">
                                <label for="vendor_id">Supplier</label>
                                <select id="vendor_id" class="form-control" name="vendor_id" required>
                                    <option value="">Select a supplier</option>
                                    @foreach($vendors as $vendor)
                                        @php
                                            $vendorName = $vendor->company_name ?: trim(($vendor->first_name ?: '') . ' ' . ($vendor->middle_name ?: '') . ' ' . ($vendor->last_name ?: ''));
                                        @endphp
                                        <option value="{{ $vendor->id }}" {{ (string) old('vendor_id', $product->vendor_id) === (string) $vendor->id ? 'selected' : '' }}>{{ $vendorName }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="cost_price">Cost price</label>
                                <input id="cost_price" class="form-control" type="number" name="cost_price" min="0" step="0.01" value="{{ old('cost_price', $product->cost_price) }}" required>
                            </div>
                            <div class="form-group">
                                <label for="price">Selling price</label>
                                <input id="price" class="form-control" type="number" name="price" min="0" step="0.01" value="{{ old('price', $product->price) }}" required>
                            </div>
                            <div class="form-group">
                                <label for="stock_threshold">Low-stock threshold</label>
                                <input id="stock_threshold" class="form-control" type="number" name="stock_threshold" min="0" step="1" value="{{ old('stock_threshold', $product->stock_threshold) }}" required>
                            </div>
                            <div class="form-group">
                                <label for="sku">SKU</label>
                                <input id="sku" class="form-control" name="sku" value="{{ old('sku', $product->sr_priority) }}">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="inventory_status">Inventory status</label>
                                <select id="inventory_status" class="form-control" name="inventory_status">
                                    <option value="Active" {{ old('inventory_status', $product->inventory_status) === 'Active' ? 'selected' : '' }}>Active</option>
                                    <option value="Inactive" {{ old('inventory_status', $product->inventory_status) === 'Inactive' ? 'selected' : '' }}>Inactive</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="signature_product">Signature product</label>
                                <select id="signature_product" class="form-control" name="signature_product">
                                    <option value="No" {{ old('signature_product', $product->signature_product ?: 'No') === 'No' ? 'selected' : '' }}>No</option>
                                    <option value="Yes" {{ old('signature_product', $product->signature_product ?: 'No') === 'Yes' ? 'selected' : '' }}>Yes</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="barcode">Barcode</label>
                                <input id="barcode" class="form-control" name="barcode" value="{{ old('barcode', $product->barcode) }}">
                            </div>

                            @if($variantsReady)
                                <div class="well well-sm" style="margin-bottom: 0;">
                                    <input type="hidden" name="has_variants" value="0">
                                    <label style="font-weight: 600;">
                                        <input type="checkbox" id="has-variants" name="has_variants" value="1" {{ old('has_variants', $product->has_variants) ? 'checked' : '' }}>
                                        This product has size variants
                                    </label>
                                    <div id="variant-editor" style="margin-top: 12px; {{ old('has_variants', $product->has_variants) ? '' : 'display:none;' }}">
                                        <div id="variant-rows">
                                            @foreach($editVariants as $index => $variant)
                                                <div class="row variant-row" style="margin-bottom: 8px;">
                                                    <input type="hidden" name="variants[{{ $index }}][id]" value="{{ $variant['id'] ?? '' }}">
                                                    <input type="hidden" class="variant-delete" name="variants[{{ $index }}][_delete]" value="0">
                                                    <div class="col-sm-4">
                                                        <input class="form-control" name="variants[{{ $index }}][variant_name]" value="{{ $variant['variant_name'] ?? '' }}" placeholder="Size or type">
                                                    </div>
                                                    <div class="col-sm-4">
                                                        <input class="form-control" type="number" min="0.01" step="0.01" name="variants[{{ $index }}][price_override]" value="{{ $variant['price_override'] ?? '' }}" placeholder="Use product price">
                                                    </div>
                                                    <div class="col-sm-3">
                                                        <input class="form-control" type="number" min="0" step="1" name="variants[{{ $index }}][stock_qty]" value="{{ $variant['stock_qty'] ?? 0 }}" placeholder="Stock">
                                                    </div>
                                                    <div class="col-sm-1">
                                                        <button type="button" class="btn btn-default remove-variant" title="Remove variant">&times;</button>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                        <button type="button" class="btn btn-default btn-sm" id="add-variant"><i class="fa fa-plus"></i> Add variant</button>
                                        <p class="help-block">Leave the price blank to use the selling price above.</p>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <hr>
                    <h4>Merged shop card</h4>
                    @if($shopGroupsReady)
                        <input type="hidden" name="shop_group_submitted" value="1">
                        <input type="hidden" name="shop_group_product_ids[]" value="{{ $product->id }}">
                        <p class="text-muted">Group products into one customer-facing card. Their prices, variants, stock, and order records stay separate.</p>
                        @if(count($shopGroupCandidates))
                            <div class="row">
                                @foreach($shopGroupCandidates as $candidate)
                                    <div class="col-md-4 col-sm-6">
                                        <label style="display:block; margin:0 0 10px; padding:10px 12px; border:1px solid #d5dce4; border-radius:6px; font-weight:500;">
                                            <input type="checkbox" name="shop_group_product_ids[]" value="{{ $candidate->id }}" {{ in_array((int) $candidate->id, $checkedShopGroupIds, true) ? 'checked' : '' }}>
                                            {{ $candidate->name }}
                                            <small class="text-muted">&#8369;{{ number_format((float) $candidate->price, 2) }}</small>
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="text-muted">No other available products can be merged with this item.</p>
                        @endif
                        <div class="row">
                            <div class="col-md-4 form-group">
                                <label for="shop_display_title">Merged card title</label>
                                <input id="shop_display_title" class="form-control" name="shop_display_title" maxlength="255" value="{{ $shopDisplayTitleValue }}">
                            </div>
                            <div class="col-md-4 form-group">
                                <label for="shop_display_price">Displayed price (optional)</label>
                                <input id="shop_display_price" class="form-control" type="number" min="0" step="0.01" name="shop_display_price" value="{{ $shopDisplayPriceValue }}">
                                <p class="help-block">Display only. Checkout uses the selected product or variant price.</p>
                            </div>
                            <div class="col-md-4 form-group">
                                <label for="shop_display_photo_product_id">Merged card photo</label>
                                <select id="shop_display_photo_product_id" class="form-control" name="shop_display_photo_product_id">
                                    @foreach($shopPhotoProducts as $photoProduct)
                                        @php
                                            $photoRows = $shopPhotoImages->get($photoProduct->id, collect());
                                            $photoRow = $photoRows->first();
                                        @endphp
                                        <option value="{{ $photoProduct->id }}" data-photo="{{ $photoRow ? url('api/v1/product-images/' . $photoRow->id) : asset('images/no_image.jpg') }}" {{ $shopDisplayPhotoProductId === (int) $photoProduct->id ? 'selected' : '' }}>{{ $photoProduct->name }}</option>
                                    @endforeach
                                </select>
                                <p class="help-block">Choose any product’s shop photo for this shared card.</p>
                                <img id="shop-display-photo-preview" src="{{ $selectedPhotoRow ? url('api/v1/product-images/' . $selectedPhotoRow->id) : asset('images/no_image.jpg') }}" alt="Merged card photo preview" style="display:block; width:100%; max-height:150px; object-fit:contain; border:1px solid #d5dce4; border-radius:6px; padding:4px;">
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="shop_display_description">Merged card description</label>
                            <textarea id="shop_display_description" class="form-control" name="shop_display_description" maxlength="255" rows="3">{{ $shopDisplayDescriptionValue }}</textarea>
                        </div>
                    @else
                        <div class="alert alert-warning">Merged shop cards are not configured. Run the Botkeeping database migrations first.</div>
                    @endif

                    <hr>
                    <h4>Recommended products</h4>
                    @if($recommendationsReady)
                        <input type="hidden" name="recommendations_submitted" value="1">
                        <p class="text-muted">Selected products are suggested to customers when this product is in their cart.</p>
                        @if(count($activeProducts))
                            <div class="row">
                                @foreach($activeProducts as $recommended)
                                    <div class="col-md-4 col-sm-6">
                                        <label class="checkbox-inline" style="display: block; margin: 0 0 10px; padding: 10px 12px; border: 1px solid #d5dce4; border-radius: 4px;">
                                            <input type="checkbox" name="recommended_product_ids[]" value="{{ $recommended->id }}" {{ in_array((int) $recommended->id, $checkedRecommendationIds, true) ? 'checked' : '' }}>
                                            {{ $recommended->name }}
                                            <small class="text-muted">· &#8369;{{ number_format((float) $recommended->price, 2) }}</small>
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="text-muted">No other active products are available to recommend.</p>
                        @endif
                    @else
                        <div class="alert alert-warning">Product recommendations are not configured in this Botkeeping database yet.</div>
                    @endif
                </div>
                <div class="box-footer">
                    <a class="btn btn-default" href="{{ url('bigbyte-app/shop') }}">Cancel</a>
                    <button id="save-shop-product" type="submit" class="btn btn-primary pull-right" {{ count($errors) === 0 ? 'disabled' : '' }}><i class="fa fa-save"></i> Save changes</button>
                </div>
            </form>
        </div>
    </section>
</div>
@endsection

@section('footer_script')
<script>
    $(function () {
        var form = document.getElementById('bigbyte-app-product-edit-form');
        var saveButton = document.getElementById('save-shop-product');
        var forceEnabled = {{ count($errors) > 0 ? 'true' : 'false' }};
        function formState() {
            return JSON.stringify(Array.prototype.map.call(
                form.querySelectorAll('input[name], select[name], textarea[name]'),
                function (field) {
                    if (field.name === '_token' || field.name === '_method') return null;
                    return [field.name, field.type, field.value, !!field.checked];
                }
            ));
        }
        var initialState = formState();
        function refreshSaveState() {
            saveButton.disabled = !forceEnabled && formState() === initialState;
        }
        function userChangedForm() {
            forceEnabled = false;
            refreshSaveState();
        }
        form.addEventListener('input', userChangedForm);
        form.addEventListener('change', userChangedForm);
        var displayPhoto = document.getElementById('shop_display_photo_product_id');
        var displayPhotoPreview = document.getElementById('shop-display-photo-preview');
        if (displayPhoto && displayPhotoPreview) {
            displayPhoto.addEventListener('change', function () {
                var option = displayPhoto.options[displayPhoto.selectedIndex];
                displayPhotoPreview.src = option.getAttribute('data-photo') || '{{ asset('images/no_image.jpg') }}';
            });
        }

        var imageInput = document.getElementById('product_image');
        var imagePreview = document.getElementById('product-image-preview');
        imageInput.addEventListener('change', function () {
            if (!imageInput.files || !imageInput.files[0]) return;
            imagePreview.src = URL.createObjectURL(imageInput.files[0]);
            imagePreview.alt = imageInput.files[0].name;
        });

        var nextVariantIndex = {{ count($editVariants) }};
        $('#has-variants').on('change', function () {
            $('#variant-editor').toggle(this.checked);
        });
        $('#add-variant').on('click', function () {
            var index = nextVariantIndex++;
            var row = $('<div class="row variant-row" style="margin-bottom: 8px;">');
            row.append('<input type="hidden" name="variants[' + index + '][id]" value="">');
            row.append('<input type="hidden" class="variant-delete" name="variants[' + index + '][_delete]" value="0">');
            row.append('<div class="col-sm-4"><input class="form-control" name="variants[' + index + '][variant_name]" placeholder="Size or type"></div>');
            row.append('<div class="col-sm-4"><input class="form-control" type="number" min="0.01" step="0.01" name="variants[' + index + '][price_override]" placeholder="Use product price"></div>');
            row.append('<div class="col-sm-3"><input class="form-control" type="number" min="0" step="1" name="variants[' + index + '][stock_qty]" value="0" placeholder="Stock"></div>');
            row.append('<div class="col-sm-1"><button type="button" class="btn btn-default remove-variant" title="Remove variant">&times;</button></div>');
            $('#variant-rows').append(row);
            userChangedForm();
        });
        $('#variant-rows').on('click', '.remove-variant', function () {
            var row = $(this).closest('.variant-row');
            if (row.find('input[name$="[id]"]').val()) {
                row.find('.variant-delete').val('1');
                row.hide();
            } else {
                row.remove();
            }
            userChangedForm();
        });
    });
</script>
@endsection
