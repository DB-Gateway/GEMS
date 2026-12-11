<dialog class="attachment-dialog" id="attachmentPreviewDialog" aria-labelledby="attachmentPreviewTitle">
    <div class="attachment-dialog-header">
        <div><small>Attachment preview</small><h2 id="attachmentPreviewTitle"></h2></div>
        <button type="button" class="attachment-dialog-close" data-attachment-close aria-label="Close attachment preview" autofocus>&times;</button>
    </div>
    <div class="attachment-dialog-body" data-attachment-body aria-busy="false"></div>
    <div class="attachment-dialog-footer">
        <button type="button" class="attachment-remove attachment-dialog-remove-btn" data-attachment-remove data-token="{{ csrf_token() }}" @if(auth()->user()->isAdmin()) data-admin-confirm-removal @endif hidden>Remove attachment</button>
        <a class="attachment-download" data-attachment-download-link hidden>Download file</a>
        <button type="button" class="attachment-dialog-close" data-attachment-close>Close</button>
    </div>
</dialog>
