<style>
    .btn-override-brown {
        color: #3b2b1b;
        background-color: #d8b68c;
        border-color: #c5a276;
    }
    .btn-override-brown:hover,
    .btn-override-brown:focus,
    .btn-override-brown:active {
        color: #2f2114;
        background-color: #cba77a;
        border-color: #b89061;
    }
</style>
<div class="table-responsive orders-table-responsive">
    <table class="table table-bordered table-striped table-hover bigbyte-orders-table">
        <thead>
            <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Items</th>
                <th>Fulfillment</th>
                <th>Payment</th>
                <th class="text-right">Total</th>
                <th style="min-width: 120px; padding-right: 16px;">Status</th>
                <th style="min-width: 160px; padding-left: 18px;">Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($orders as $order)
                <?php
                    $status = isset($order->status) && $order->status !== ''
                        ? strtolower((string) $order->status)
                        : 'unknown';
                    $baseTotal = 0;
                    if (isset($itemsByOrder[$order->firestore_order_id])) {
                        foreach ($itemsByOrder[$order->firestore_order_id] as $orderItem) {
                            $baseUnitPrice = isset($orderItem->base_unit_price) && $orderItem->base_unit_price !== null
                                ? (float) $orderItem->base_unit_price
                                : (float) $orderItem->unit_price;
                            $baseTotal += (int) $orderItem->quantity * $baseUnitPrice;
                        }
                    }
                    $fulfillment = isset($order->fulfillment)
                        ? strtolower((string) $order->fulfillment)
                        : '';
                    $isPickup = $fulfillment === 'pickup';
                    $orderNumber = isset($order->order_number) ? $order->order_number : '—';
                    $paymentMethod = isset($order->payment_method) && $order->payment_method !== ''
                        ? strtolower($order->payment_method)
                        : '';
                    $customerName = isset($order->customer_name) && $order->customer_name !== ''
                        ? $order->customer_name
                        : 'Customer';
                    $customerEmail = isset($order->customer_email) && $order->customer_email !== ''
                        ? $order->customer_email
                        : 'No email provided';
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
                    $isCashPickup = $isPickup && $paymentMethod === 'cash';
                    $statusLabels = [
                        'submitted' => 'Pending farm operator confirmation',
                        'approved' => isset($order->order_source) && $order->order_source === 'walk_in'
                            ? 'Payment proof needed'
                            : 'Awaiting item photo',
                        'item_photo_sent' => $isCashPickup ? 'Cash due at pickup' : 'Payment required',
                        'payment_submitted' => 'Payment submitted · awaiting confirmation',
                        'payment_received' => 'Payment received',
                        'delivery_fee_requested' => 'Delivery fee sent · payment needed',
                        'delivery_payment_submitted' => 'Delivery payment submitted · awaiting confirmation',
                        'delivery_payment_received' => 'Delivery payment received',
                        'out_for_delivery' => $isPickup ? 'Ready for pickup' : 'Out for delivery',
                        'delivered' => $isPickup ? 'Picked up' : 'Delivered',
                        'rejected' => 'Rejected',
                        'cancelled' => 'Cancelled',
                    ];
                    $isWalkInOrder = isset($order->order_source) && $order->order_source === 'walk_in';
                    $customerTypeLabels = [
                        'walk_in' => 'Walk-in',
                        'fb' => 'Fb',
                        'text' => 'Text',
                        'call' => 'Call',
                    ];
                    $customerType = isset($order->customer_type) ? $order->customer_type : 'walk_in';
                    $customerTypeLabel = $isWalkInOrder
                        ? (isset($customerTypeLabels[$customerType]) ? $customerTypeLabels[$customerType] : 'Walk-in')
                        : 'App order';
                    $statusClass = in_array($status, ['delivered', 'payment_received', 'delivery_payment_received'], true)
                        ? 'success'
                        : (in_array($status, ['rejected', 'cancelled'], true)
                            ? 'danger'
                            : (in_array($status, ['submitted', 'item_photo_sent', 'payment_submitted', 'delivery_fee_requested', 'delivery_payment_submitted'], true)
                                ? 'warning'
                                : 'primary'));
                ?>
                <tr>
                    <td>
                        <strong>#{{ $orderNumber }}</strong><br>
                        <small class="text-muted">
                            @if($orderedAt)
                                {{ $orderedAt->format('M d, Y') }}<br>{{ $orderedAt->format('h:i A') }}
                            @else
                                Date unavailable
                            @endif
                            @if($bookingDate)
                                <br><span class="label label-success" style="display: inline-block; margin-top: 4px; padding: 2px 4px; font-size: 9px; line-height: 1.35; max-width: 100%; box-sizing: border-box;">
                                    <span style="display: block; white-space: nowrap;">Booked: {{ $bookingDate->format('M d, Y') }}</span>
                                    @if($bookingTime)<span style="display: block; white-space: nowrap;">at {{ $bookingTime }}</span>@endif
                                </span>
                            @endif
                        </small>
                    </td>
                    <td>
                        <strong>{{ $customerName }}</strong><br>
                        <span class="label label-{{ $isWalkInOrder ? 'info' : 'default' }}">
                            {{ $customerTypeLabel }}
                        </span><br>
                        <small class="text-muted">
                            {{ $customerEmail }}<br>
                            {{ isset($order->customer_phone) && $order->customer_phone !== '' ? $order->customer_phone : 'No contact number provided' }}
                        </small>
                    </td>
                    <td>
                        @if(isset($itemsByOrder[$order->firestore_order_id]))
                            <ul class="list-unstyled" style="margin-bottom: 0;">
                                @foreach($itemsByOrder[$order->firestore_order_id] as $item)
                                    <li>
                                        {{ $item->quantity }} &times; {{ $item->product_name }}
                                        <small class="text-muted">(&#8369;{{ number_format($item->line_total, 2) }})</small>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <span class="text-muted">No item details</span>
                        @endif
                    </td>
                    <td>{{ $fulfillment !== '' ? ucfirst($fulfillment) : 'Unknown' }}</td>
                    <td>
                        {{ $paymentMethod === 'cash' ? 'Cash on pickup' : ($paymentMethod === 'gcash' ? 'GCash QR' : 'Payment method not recorded') }}
                        @if(isset($order->delivery_fee_amount) && $order->delivery_fee_amount !== null)
                            <br><small class="text-muted">Delivery: &#8369;{{ number_format($order->delivery_fee_amount, 2) }}</small>
                        @endif
                    </td>
                    <td class="text-right">
                        &#8369;{{ number_format(isset($order->total) ? (float) $order->total : 0, 2) }}
                        @if(isset($order->price_override) && $order->price_override !== null)
                            <br><small class="text-muted">Price overridden</small>
                        @endif
                    </td>
                    <td style="min-width: 105px; padding-right: 16px;">
                        <span class="label label-{{ $statusClass }}" style="display: inline-block; max-width: 110px; white-space: normal; word-wrap: break-word; line-height: 1.3;">
                            {{ isset($statusLabels[$status]) ? $statusLabels[$status] : ucwords(str_replace('_', ' ', $status)) }}
                        </span>
                    </td>
                    <td style="white-space: nowrap; min-width: 160px; padding-left: 18px; border-left: 1px solid #e5e5e5;">
                        <div role="group" aria-label="Order actions" style="display: inline-flex; align-items: center; gap: 4px;">
                            @if(isset($showOverride) && $showOverride)
                                <button type="button" class="btn btn-override-brown btn-xs" data-toggle="modal" data-target="#order-price-override-{{ (int)$order->id }}" title="Override order details">
                                    <i class="fa fa-pencil"></i> Override
                                </button>
                                <div class="modal fade" id="order-price-override-{{ (int)$order->id }}" tabindex="-1" role="dialog" aria-labelledby="order-price-override-title-{{ (int)$order->id }}">
                                    <div class="modal-dialog" role="document" style="white-space: normal;">
                                        <div class="modal-content">
                                            <form method="POST" class="js-order-override-form" action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/price-override') }}">
                                                {{ csrf_field() }}
                                                <div class="modal-header" style="border-bottom:1px solid #e5e9ef;">
                                                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                                                    <h4 class="modal-title" id="order-price-override-title-{{ (int)$order->id }}"><i class="fa fa-pencil text-aqua"></i> Override order details</h4>
                                                    <p class="text-muted" style="margin:6px 20px 0 0;">Order #{{ $orderNumber }}</p>
                                                </div>
                                                <div class="modal-body" style="padding:20px; max-height:calc(100vh - 220px); overflow-y:auto;">
                                                    <div class="alert alert-info" style="padding:10px 12px; margin-bottom:18px; white-space:normal; word-wrap:break-word;">
                                                        <div><strong>Current item total:</strong> &#8369;{{ number_format($baseTotal, 2) }}</div>
                                                        <div><strong>Current amount due:</strong> &#8369;{{ number_format(isset($order->total) ? (float)$order->total : 0, 2) }}</div>
                                                        <div style="margin-top:6px;"><i class="fa fa-info-circle"></i> Update customer, fulfillment, payment, delivery details, items, total, and status. Changes are shared with the App. Item or payment changes after payment starts return the order to approval and clear old proofs.</div>
                                                    </div>
                                                    <h5><strong>Customer details</strong></h5>
                                                    <div class="form-group">
                                                        <label>Customer name</label>
                                                        <input class="form-control" name="customer_name" maxlength="255" value="{{ $order->customer_name }}" required>
                                                    </div>
                                                    <div class="row">
                                                        <div class="col-sm-6 form-group">
                                                            <label>Email</label>
                                                            <input class="form-control" type="email" name="customer_email" maxlength="255" value="{{ $order->customer_email }}">
                                                        </div>
                                                        <div class="col-sm-6 form-group">
                                                            <label>Phone</label>
                                                            <input class="form-control" name="customer_phone" maxlength="32" value="{{ $order->customer_phone }}">
                                                        </div>
                                                    </div>
                                                    <h5><strong>Order details</strong></h5>
                                                    <div class="row">
                                                        <div class="col-sm-6 form-group">
                                                            <label>Fulfillment</label>
                                                            <select class="form-control" name="fulfillment">
                                                                <option value="pickup" {{ strtolower($order->fulfillment) === 'pickup' ? 'selected' : '' }}>Pickup</option>
                                                                <option value="delivery" {{ strtolower($order->fulfillment) === 'delivery' ? 'selected' : '' }}>Delivery</option>
                                                            </select>
                                                        </div>
                                                        <div class="col-sm-6 form-group">
                                                            <label>Payment method</label>
                                                            <select class="form-control" name="payment_method">
                                                                <option value="gcash" {{ strtolower($order->payment_method) === 'gcash' ? 'selected' : '' }}>GCash QR</option>
                                                                <option value="cash" {{ strtolower($order->payment_method) === 'cash' ? 'selected' : '' }}>Cash</option>
                                                            </select>
                                                        </div>
                                                    </div>
                                                    <div class="form-group">
                                                        <label>Delivery address</label>
                                                        <textarea class="form-control" name="delivery_address" rows="2" maxlength="5000">{{ $order->delivery_address }}</textarea>
                                                    </div>
                                                    <div class="form-group">
                                                        <label>Customer note</label>
                                                        <textarea class="form-control" name="customer_note" rows="2" maxlength="5000">{{ $order->customer_note }}</textarea>
                                                    </div>
                                                    <div class="form-group">
                                                        <label for="order-status-override-{{ (int)$order->id }}">Override order status</label>
                                                        <select id="order-status-override-{{ (int)$order->id }}" class="form-control" name="override_status">
                                                            <option value="">Keep current status</option>
                                                            <option value="submitted" {{ $order->status === 'submitted' ? 'selected' : '' }}>Pending farm operator confirmation</option>
                                                            <option value="approved" {{ $order->status === 'approved' ? 'selected' : '' }}>{{ $isWalkInOrder ? 'Payment proof needed' : 'Awaiting item photo' }}</option>
                                                            <option value="item_photo_sent" {{ $order->status === 'item_photo_sent' ? 'selected' : '' }}>{{ $isCashPickup ? 'Cash due at pickup' : 'Payment required' }}</option>
                                                            <option value="payment_submitted" {{ $order->status === 'payment_submitted' ? 'selected' : '' }}>Payment submitted</option>
                                                            <option value="payment_received" {{ $order->status === 'payment_received' ? 'selected' : '' }}>Payment received</option>
                                                            <option value="delivery_fee_requested" {{ $order->status === 'delivery_fee_requested' ? 'selected' : '' }}>Delivery payment required</option>
                                                            <option value="delivery_payment_submitted" {{ $order->status === 'delivery_payment_submitted' ? 'selected' : '' }}>Delivery payment submitted</option>
                                                            <option value="delivery_payment_received" {{ $order->status === 'delivery_payment_received' ? 'selected' : '' }}>Delivery payment received</option>
                                                            <option value="out_for_delivery" {{ $order->status === 'out_for_delivery' ? 'selected' : '' }}>{{ $isPickup ? 'Ready for pickup' : 'Out for delivery' }}</option>
                                                            <option value="delivered" {{ $order->status === 'delivered' ? 'selected' : '' }}>{{ $isPickup ? 'Picked up' : 'Delivered' }}</option>
                                                            <option value="rejected" {{ $order->status === 'rejected' ? 'selected' : '' }}>Rejected</option>
                                                            <option value="cancelled" {{ $order->status === 'cancelled' ? 'selected' : '' }}>Cancelled</option>
                                                        </select>
                                                        <p class="help-block">Status changes save to Botkeeping immediately and appear in the App without requiring an uploaded photo.</p>
                                                    </div>
                                                    <div class="clearfix" style="margin-top:14px;">
                                                        <h5 class="pull-left" style="margin-top:8px;"><strong>Order items</strong></h5>
                                                        <button type="button" class="btn btn-primary btn-xs pull-right js-toggle-order-item-picker" aria-expanded="false" title="Add an item"><i class="fa fa-plus"></i></button>
                                                    </div>
                                                    <div class="well well-sm js-order-item-picker" style="display:none; margin-bottom:12px;">
                                                        @if(!empty($orderOverrideCatalog))
                                                            <div class="row">
                                                                <div class="col-sm-8 form-group" style="margin-bottom:8px;">
                                                                    <label>Shop item</label>
                                                                    <select class="form-control input-sm js-order-item-catalog">
                                                                        <option value="">Select a shop item</option>
                                                                        @foreach($orderOverrideCatalog as $catalogItem)
                                                                            <option value="{{ $catalogItem['key'] }}" data-stock="{{ (int)$catalogItem['stock'] }}" data-name="{{ $catalogItem['name'] }}" {{ (int)$catalogItem['stock'] < 1 ? 'disabled' : '' }}>
                                                                                {{ $catalogItem['name'] }} · &#8369;{{ number_format((float)$catalogItem['price'], 2) }} · {{ (int)$catalogItem['stock'] > 0 ? 'Stock: ' . (int)$catalogItem['stock'] : 'Out of stock' }}
                                                                            </option>
                                                                        @endforeach
                                                                    </select>
                                                                </div>
                                                                <div class="col-sm-2 form-group" style="margin-bottom:8px;">
                                                                    <label>Quantity</label>
                                                                    <input class="form-control input-sm js-order-item-add-quantity" type="number" min="1" step="1" value="1">
                                                                </div>
                                                                <div class="col-sm-2" style="padding-top:25px;">
                                                                    <button type="button" class="btn btn-primary btn-sm js-add-order-item" title="Add selected item"><i class="fa fa-plus"></i> Add</button>
                                                                </div>
                                                            </div>
                                                            <p class="help-block js-order-item-add-error" style="display:none; margin:0;"></p>
                                                        @else
                                                            <p class="text-muted" style="margin:0;">No active shop items are available to add.</p>
                                                        @endif
                                                    </div>
                                                    <div class="js-order-item-rows">
                                                    @if(isset($itemsByOrder[$order->firestore_order_id]))
                                                        @foreach($itemsByOrder[$order->firestore_order_id] as $orderItem)
                                                            <div class="row js-order-item-row" style="padding:8px 0; border-bottom:1px solid #f0f2f5;">
                                                                <div class="col-sm-7" style="padding-top:7px;">
                                                                    <label style="font-weight:normal; margin:0;">
                                                                        <input type="checkbox" name="selected_item_ids[]" value="{{ (int)$orderItem->id }}">
                                                                        {{ $orderItem->product_name }}
                                                                    </label>
                                                                    <small class="text-muted">Current: {{ (int)$orderItem->quantity }}</small>
                                                                </div>
                                                                <div class="col-sm-5">
                                                                    <div class="input-group input-group-sm">
                                                                        <input class="form-control" type="number" name="item_quantities[{{ (int)$orderItem->id }}]" min="1" step="1" value="{{ (int)$orderItem->quantity }}" aria-label="New quantity for {{ $orderItem->product_name }}">
                                                                        <span class="input-group-btn"><button type="button" class="btn btn-danger js-remove-existing-order-item" title="Remove item" aria-label="Remove {{ $orderItem->product_name }}">&minus;</button></span>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    @endif
                                                    </div>
                                                    <div class="js-removed-order-item-ids"></div>
                                                    <div class="js-new-order-item-rows"></div>
                                                    <div class="form-group" style="margin-top:18px;">
                                                        <label for="order-price-override-value-{{ (int)$order->id }}">Override total</label>
                                                        <div class="input-group">
                                                            <span class="input-group-addon">&#8369;</span>
                                                            <input id="order-price-override-value-{{ (int)$order->id }}" class="form-control" type="number" name="override_total" min="0" max="9999999999.99" step="0.01" placeholder="Leave blank to keep current total">
                                                        </div>
                                                        @if(isset($order->price_override) && $order->price_override !== null)
                                                            <p class="help-block">Current total override: &#8369;{{ number_format((float)$order->price_override, 2) }}</p>
                                                            <label style="font-weight:normal;"><input type="checkbox" name="clear_override" value="1"> Clear current total override</label>
                                                        @endif
                                                    </div>
                                                </div>
                                                <div class="modal-footer" style="border-top:1px solid #e5e9ef;">
                                                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                                    <button type="submit" class="btn btn-override-brown"><i class="fa fa-save"></i> Save override</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            @endif
                            <a class="btn btn-info btn-xs"
                               href="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id)) }}"
                               title="View order">
                                <i class="fa fa-eye"></i> View
                            </a>
                            @if($showCancel)
                                @include('bigbyte-app._cancel-order-modal', ['order' => $order, 'orderNumber' => $orderNumber, 'compact' => true])
                            @endif
                            @if(isset($showDelete) && $showDelete)
                                <form method="POST"
                                      action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/delete') }}"
                                      style="display: inline-block; margin: 0;"
                                      onsubmit="return confirm('Permanently delete completed order #{{ $orderNumber }}? Its stock ledger entries will remain.');">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-danger btn-xs" title="Delete completed order">
                                        <i class="fa fa-trash"></i> Delete
                                    </button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="text-center">
    {!! $orders->render() !!}
</div>

<script>
(function () {
    if (window.bigbyteOrderItemOverrideBound) return;
    window.bigbyteOrderItemOverrideBound = true;

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('.js-toggle-order-item-picker');
        if (toggle) {
            var toggleForm = toggle.closest('.js-order-override-form');
            var picker = toggleForm.querySelector('.js-order-item-picker');
            var isOpen = picker.style.display !== 'none';
            picker.style.display = isOpen ? 'none' : 'block';
            toggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
            return;
        }

        var removeExisting = event.target.closest('.js-remove-existing-order-item');
        if (removeExisting) {
            var existingRow = removeExisting.closest('.js-order-item-row');
            var existingForm = removeExisting.closest('.js-order-override-form');
            var checkbox = existingRow.querySelector('input[type="checkbox"]');
            var itemId = checkbox ? checkbox.value : '';
            var hiddenId = document.createElement('input');
            hiddenId.type = 'hidden';
            hiddenId.name = 'remove_item_ids[]';
            hiddenId.value = itemId;
            existingForm.querySelector('.js-removed-order-item-ids').appendChild(hiddenId);
            existingRow.style.display = 'none';
            if (checkbox) checkbox.checked = false;
            existingRow.querySelector('input[type="number"]').disabled = true;
            return;
        }

        var removeNew = event.target.closest('.js-remove-new-order-item');
        if (removeNew) {
            removeNew.closest('.js-new-order-item-row').remove();
            return;
        }

        var addButton = event.target.closest('.js-add-order-item');
        if (!addButton) return;
        var form = addButton.closest('.js-order-override-form');
        var select = form.querySelector('.js-order-item-catalog');
        var quantityInput = form.querySelector('.js-order-item-add-quantity');
        var error = form.querySelector('.js-order-item-add-error');
        var option = select.options[select.selectedIndex];
        var quantity = parseInt(quantityInput.value, 10);
        if (!option || !option.value || !Number.isInteger(quantity) || quantity < 1) {
            error.textContent = 'Choose an item and enter a whole quantity greater than zero.';
            error.style.display = 'block';
            return;
        }
        if (quantity > parseInt(option.getAttribute('data-stock') || '0', 10)) {
            error.textContent = 'That quantity is above the available stock.';
            error.style.display = 'block';
            return;
        }
        error.style.display = 'none';

        var nextIndex = parseInt(form.getAttribute('data-next-item-index') || '0', 10);
        form.setAttribute('data-next-item-index', String(nextIndex + 1));
        var row = document.createElement('div');
        row.className = 'row js-new-order-item-row';
        row.style.cssText = 'padding:8px 0;border-bottom:1px solid #f0f2f5;';

        var labelColumn = document.createElement('div');
        labelColumn.className = 'col-sm-7';
        labelColumn.style.paddingTop = '7px';
        var label = document.createElement('strong');
        label.textContent = option.getAttribute('data-name') || option.textContent;
        labelColumn.appendChild(label);
        var hiddenCatalog = document.createElement('input');
        hiddenCatalog.type = 'hidden';
        hiddenCatalog.name = 'added_items[' + nextIndex + '][catalog_key]';
        hiddenCatalog.value = option.value;
        labelColumn.appendChild(hiddenCatalog);

        var quantityColumn = document.createElement('div');
        quantityColumn.className = 'col-sm-5';
        var inputGroup = document.createElement('div');
        inputGroup.className = 'input-group input-group-sm';
        var newQuantity = document.createElement('input');
        newQuantity.type = 'number';
        newQuantity.min = '1';
        newQuantity.step = '1';
        newQuantity.value = String(quantity);
        newQuantity.className = 'form-control';
        newQuantity.name = 'added_items[' + nextIndex + '][quantity]';
        var buttonWrap = document.createElement('span');
        buttonWrap.className = 'input-group-btn';
        var removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'btn btn-danger js-remove-new-order-item';
        removeButton.title = 'Remove item';
        removeButton.setAttribute('aria-label', 'Remove ' + (option.getAttribute('data-name') || option.textContent));
        removeButton.textContent = '\u2212';
        buttonWrap.appendChild(removeButton);
        inputGroup.appendChild(newQuantity);
        inputGroup.appendChild(buttonWrap);
        quantityColumn.appendChild(inputGroup);
        row.appendChild(labelColumn);
        row.appendChild(quantityColumn);
        form.querySelector('.js-new-order-item-rows').appendChild(row);
        select.selectedIndex = 0;
        quantityInput.value = '1';
    });
})();
</script>
