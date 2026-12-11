@php
    $displayFiles = ($showPreviousAssessmentFiles ?? false)
        ? $files
        : $files->reject(fn ($file) => isset($previousAssessmentFileIds) && $previousAssessmentFileIds->contains($file->id));
@endphp
@forelse($displayFiles as $attachment)
    <div class="attachment-file-item">
    <a class="workflow-file {{ ($gallery ?? false) ? 'workflow-file-tile' : '' }}" href="{{ route('attachments.show', $attachment) }}" @include('partials.attachment-preview-attributes', ['attachment' => $attachment, 'allowAttachmentRemove' => $allowRemove ?? true])>
        @if(($gallery ?? false) && $attachment->isImage())
            <img data-attachment-image src="{{ route('attachments.show', $attachment) }}" alt="{{ $attachment->original_name }}">
        @else
            <span class="workflow-file-icon {{ $attachment->isPdf() ? 'icon-pdf' : ($attachment->isWord() ? 'icon-word' : ($attachment->isExcel() ? 'icon-excel' : '')) }}">
                @if($attachment->isPdf())
                    PDF
                @elseif($attachment->isWord())
                    DOC
                @elseif($attachment->isExcel())
                    XLS
                @elseif($attachment->isImage())
                    IMG
                @else
                    ▤
                @endif
            </span>
        @endif
        <span class="workflow-file-copy">
            <strong>
                <span class="workflow-file-badge {{ $attachment->fileBadgeClass() }}">{{ $attachment->fileTypeLabel() }}</span>
                {{ $attachment->original_name }}
            </strong>
            <small>{{ number_format($attachment->size / 1024, 1) }} KB · Preview</small>
            @if($attachment->uploader_label)<small>c/o {{ $attachment->uploader_label }}</small>@endif
        </span>
    </a>
    @if(($allowRemove ?? true) && $attachment->canRemoveAttachment(auth()->user()))
        <button type="button" class="attachment-remove-btn" data-attachment-remove
                @if(auth()->user()->isAdmin()) data-admin-confirm-removal @endif
                data-attachment-remove-url="{{ route('attachments.destroy', $attachment) }}"
                data-attachment-name="{{ $attachment->original_name }}" data-token="{{ csrf_token() }}"
                title="Remove {{ $attachment->original_name }}"
                aria-label="Remove {{ $attachment->original_name }}">
            <svg viewBox="0 0 24 24" width="13" height="13" stroke="currentColor" stroke-width="2.5" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
        </button>
    @endif
    </div>
@empty
    @if($files->isNotEmpty())
        <p class="workflow-help">Assessment attachments are available under View Previous Assessments.</p>
    @else
    <div class="empty-state compact">{{ $emptyMessage ?? 'No files attached.' }}</div>
    @endif
@endforelse
