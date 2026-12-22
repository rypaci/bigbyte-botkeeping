<button type="button"
        class="btn btn-danger btn-xs"
        data-toggle="modal"
        data-target="#stock-request-reject-{{ (int) $stockRequest->id }}"
        title="Reject stock request">
    <i class="fa fa-times"></i> Reject
</button>

<div class="modal fade" id="stock-request-reject-{{ (int) $stockRequest->id }}" tabindex="-1" role="dialog" aria-labelledby="stock-request-reject-title-{{ (int) $stockRequest->id }}">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <form method="POST" action="{{ url('bigbyte-app/stock-requests/'.$stockRequest->id.'/reject') }}">
                {{ csrf_field() }}
                <div class="modal-header" style="border-bottom:1px solid #e5e9ef;">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="stock-request-reject-title-{{ (int) $stockRequest->id }}"><i class="fa fa-times text-red"></i> Reject restock request?</h4>
                    <p class="text-muted" style="margin:6px 20px 0 0;">{{ $stockRequest->product_name }} · {{ number_format((int) $stockRequest->quantity) }} units</p>
                </div>
                <div class="modal-body" style="padding:20px;">
                    <div class="alert alert-warning" style="padding:10px 12px;">
                        <i class="fa fa-info-circle"></i> The request will be marked as rejected. Add a reason so the requester can see why it was declined.
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="stock-request-reject-reason-{{ (int) $stockRequest->id }}">Rejection reason <span class="text-red">*</span></label>
                        <textarea id="stock-request-reject-reason-{{ (int) $stockRequest->id }}"
                                  class="form-control"
                                  name="review_note"
                                  rows="4"
                                  maxlength="255"
                                  placeholder="Explain why this restock request is being rejected"
                                  required></textarea>
                        <p class="help-block" style="margin-bottom:0;">The reason will be saved in the request history.</p>
                    </div>
                </div>
                <div class="modal-footer" style="border-top:1px solid #e5e9ef;">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Keep request</button>
                    <button type="submit" class="btn btn-danger"><i class="fa fa-times"></i> Reject request</button>
                </div>
            </form>
        </div>
    </div>
</div>
