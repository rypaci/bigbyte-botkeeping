@php
    $cancelModalId = 'cancel-order-' . (int) $order->id;
    $compact = isset($compact) && $compact;
@endphp

<button type="button"
        class="btn btn-danger{{ $compact ? ' btn-xs' : '' }}"
        data-toggle="modal"
        data-target="#{{ $cancelModalId }}"
        title="Cancel order">
    <i class="fa fa-times"></i> Cancel{{ $compact ? '' : ' order' }}
</button>

<div class="modal fade" id="{{ $cancelModalId }}" tabindex="-1" role="dialog" aria-labelledby="{{ $cancelModalId }}-title">
    <div class="modal-dialog" role="document" style="white-space: normal;">
        <div class="modal-content">
            <form method="POST" action="{{ url('bigbyte-app/order-history/' . rawurlencode($order->firestore_order_id) . '/cancel') }}">
                {{ csrf_field() }}
                <div class="modal-header" style="border-bottom:1px solid #e5e9ef;">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="{{ $cancelModalId }}-title"><i class="fa fa-times text-red"></i> Cancel order #{{ $orderNumber }}?</h4>
                </div>
                <div class="modal-body" style="padding:20px;">
                    <div class="alert alert-warning" style="padding:10px 12px; white-space:normal; word-wrap:break-word;">
                        <i class="fa fa-info-circle"></i> <span>The order will be marked as cancelled. Add a reason so the cancellation is recorded with the order.</span>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="{{ $cancelModalId }}-reason">Cancellation reason <span class="text-red">*</span></label>
                        <textarea id="{{ $cancelModalId }}-reason"
                                  class="form-control"
                                  name="cancellation_note"
                                  rows="4"
                                  maxlength="1000"
                                  placeholder="Explain why this order is being cancelled"
                                  required></textarea>
                        <p class="help-block" style="margin-bottom:0;">This reason will be saved in the order history.</p>
                    </div>
                </div>
                <div class="modal-footer" style="border-top:1px solid #e5e9ef;">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Keep order</button>
                    <button type="submit" class="btn btn-danger"><i class="fa fa-times"></i> Cancel order</button>
                </div>
            </form>
        </div>
    </div>
</div>
