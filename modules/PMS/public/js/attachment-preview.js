(() => {
    const lostImageIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M3 3l18 18M10 3h9a2 2 0 0 1 2 2v9M21 18v1a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5M3 17l5-5 4 4m3-3 6 6"/><circle cx="15.5" cy="7.5" r="1.5"/></svg>';

    function fallback(message, className = '') {
        const node = document.createElement('span');
        node.className = `attachment-fallback ${className}`;
        node.setAttribute('role', 'status');
        node.innerHTML = lostImageIcon;
        const text = document.createElement('span');
        text.textContent = message;
        node.append(text);
        return node;
    }

    function failedThumbnail(img) {
        if (!img.matches('img[data-attachment-image]')) return;
        const message = `Image unavailable: ${img.alt || 'Attachment'}`;
        const replacement = fallback('Image unavailable', img.className);
        replacement.title = message;
        replacement.setAttribute('aria-label', message);
        img.replaceWith(replacement);
    }

    // Image error events do not bubble; capture them for existing and new uploads.
    document.addEventListener('error', (event) => {
        if (event.target instanceof HTMLImageElement) failedThumbnail(event.target);
    }, true);

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('img[data-attachment-image]').forEach((img) => {
            if (img.complete && !img.naturalWidth) failedThumbnail(img);
        });

        const dialog = document.getElementById('attachmentPreviewDialog');
        if (!dialog) return;
        const body = dialog.querySelector('[data-attachment-body]');
        const title = document.getElementById('attachmentPreviewTitle');
        const download = dialog.querySelector('[data-attachment-download-link]');
        const remove = dialog.querySelector('[data-attachment-remove]');
        let pending;
        let previewUrl;
        let opener;

        function clearPreview() {
            pending?.abort();
            pending = null;
            body.replaceChildren();
            body.setAttribute('aria-busy', 'false');
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }

        async function openPreview(trigger) {
            clearPreview();
            opener = trigger;
            title.textContent = trigger.dataset.attachmentName;
            if (remove) {
                remove.hidden = !trigger.dataset.attachmentRemoveUrl;
                remove.dataset.attachmentRemoveUrl = trigger.dataset.attachmentRemoveUrl || '';
                remove.dataset.attachmentName = trigger.dataset.attachmentName;
                remove.textContent = trigger.dataset.attachmentKind === 'image' ? 'Remove photo' : 'Remove attachment';
            }
            download.hidden = true;
            download.href = trigger.dataset.attachmentDownload || trigger.dataset.attachmentUrl;
            download.download = trigger.dataset.attachmentName;
            body.textContent = 'Loading preview…';
            body.setAttribute('aria-busy', 'true');
            if (!dialog.open) dialog.showModal();
            document.body.classList.add('attachment-preview-open');
            const controller = new AbortController();
            pending = controller;
            const timeout = setTimeout(() => controller.abort(), 20000);
            const kind = trigger.dataset.attachmentKind;
            try {
                const localFile = kind === 'file' && trigger.dataset.attachmentUrl.startsWith('blob:');
                const response = localFile ? null : await fetch(trigger.dataset.attachmentUrl, {
                    method: kind === 'file' ? 'HEAD' : 'GET',
                    credentials: 'same-origin', signal: controller.signal,
                });
                if (!localFile && (!response.ok || response.redirected)) throw new Error('unavailable');
                const mime = response?.headers.get('content-type') || '';
                if ((kind === 'image' && !mime.startsWith('image/')) || (kind === 'pdf' && !mime.includes('application/pdf'))) {
                    throw new Error('invalid-type');
                }
                if (kind === 'file') {
                    if (pending !== controller) return;
                    body.textContent = 'Preview is not available for this file type. Download the file to open it.';
                } else {
                    const blob = await response.blob();
                    if (pending !== controller) return;
                    previewUrl = URL.createObjectURL(blob);
                    const media = document.createElement(kind === 'image' ? 'img' : 'iframe');
                    if (kind === 'image') media.alt = trigger.dataset.attachmentName;
                    else media.title = `PDF preview: ${trigger.dataset.attachmentName}`;
                    media.addEventListener('error', () => {
                        if (pending === controller) body.replaceChildren(fallback(kind === 'image' ? 'Image unavailable' : 'Preview unavailable. Download the file to open it.'));
                    });
                    media.src = previewUrl;
                    body.replaceChildren(media);
                }
                download.hidden = false;
            } catch (error) {
                if (pending !== controller) return;
                body.replaceChildren(fallback(kind === 'image' ? 'Image unavailable' : 'Attachment unavailable. Please try again later.'));
            } finally {
                clearTimeout(timeout);
                if (pending === controller) body.setAttribute('aria-busy', 'false');
            }
        }

        document.addEventListener('click', (event) => {
            const removal = event.target.closest('[data-attachment-remove]');
            if (removal && removal.dataset.attachmentRemoveUrl) {
                event.preventDefault?.();
                event.stopPropagation?.();
                const needsAdministratorPassword = removal.dataset.adminConfirmRemoval !== undefined;
                if (!needsAdministratorPassword && !window.confirm(`Permanently remove "${removal.dataset.attachmentName}"? This cannot be undone.`)) return;
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = removal.dataset.attachmentRemoveUrl;
                if (needsAdministratorPassword) {
                    form.dataset.adminConfirm = 'remove-attachment';
                    form.dataset.adminConfirmTitle = 'Remove Attachment';
                    form.dataset.adminConfirmDescription = `Permanently remove "${removal.dataset.attachmentName}"? This cannot be undone.`;
                    form.dataset.adminConfirmLabel = 'Remove Attachment';
                    form.dataset.adminConfirmLoading = 'Removing Attachment...';
                }
                for (const [name, value] of Object.entries({ _method: 'DELETE', _token: removal.dataset.token })) {
                    const field = document.createElement('input');
                    field.type = 'hidden';
                    field.name = name;
                    field.value = value;
                    form.append(field);
                }
                document.body.append(form);
                if (needsAdministratorPassword) {
                    form.requestSubmit();
                    return;
                }
                removal.disabled = true;
                form.submit();
                return;
            }
            const trigger = event.target.closest('[data-attachment-open]');
            if (!trigger) return;
            event.preventDefault();
            openPreview(trigger);
        });
        dialog.querySelectorAll('[data-attachment-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', (event) => {
            if (event.target !== dialog) return;
            const box = dialog.getBoundingClientRect();
            if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) dialog.close();
        });
        dialog.addEventListener('close', () => {
            clearPreview();
            document.body.classList.remove('attachment-preview-open');
            opener?.focus();
        });

        document.querySelectorAll('[data-file-input]').forEach((input) => {
            const field = input.closest('.form-field') || input.parentElement;
            let grid = field.querySelector('[data-attachment-preview]');
            if (!grid) {
                grid = document.createElement('div');
                grid.className = 'attachment-preview-grid';
                grid.dataset.attachmentPreview = '';
                field.append(grid);
            }
            const fileLabel = input.closest('.file-drop')?.querySelector('[data-file-label]');
            const fileList = field.querySelector('[data-file-list]');
            const emptyLabel = fileLabel?.textContent || 'Choose files';
            const maxFiles = Number(input.dataset.maxFiles || 5);
            const maxTotalMb = Number(input.dataset.maxTotalMb || 10);
            const maxTotalBytes = maxTotalMb * 1024 * 1024;

            let selectedFiles = [];
            let urls = [];
            let isInternalSync = false;

            function promptLimit() {
                const message = `You can only upload a maximum of ${maxFiles} files.`;
                if (typeof window !== 'undefined' && typeof window.alert === 'function') {
                    window.alert(message);
                } else if (typeof alert === 'function') {
                    alert(message);
                }
            }

            function promptSizeLimit() {
                const message = `The total file size cannot exceed ${maxTotalMb} MB.`;
                if (typeof window !== 'undefined' && typeof window.alert === 'function') {
                    window.alert(message);
                } else if (typeof alert === 'function') {
                    alert(message);
                }
            }

            function promptBothLimit() {
                const message = `You can only upload a maximum of ${maxFiles} files, and the total file size cannot exceed ${maxTotalMb} MB.`;
                if (typeof window !== 'undefined' && typeof window.alert === 'function') {
                    window.alert(message);
                } else if (typeof alert === 'function') {
                    alert(message);
                }
            }

            function updateFileListAndLabel() {
                const count = selectedFiles.length;
                if (fileLabel) {
                    fileLabel.textContent = count ? `${count} file${count === 1 ? '' : 's'} selected` : emptyLabel;
                }
                if (fileList) {
                    fileList.replaceChildren();
                    selectedFiles.forEach((file) => {
                        const size = file.size >= 1048576
                            ? `${(file.size / 1048576).toFixed(1)} MB`
                            : `${Math.max(1, Math.round(file.size / 1024))} KB`;
                        const item = document.createElement('li');
                        const name = document.createElement('span');
                        const fileSize = document.createElement('small');
                        name.textContent = file.name;
                        fileSize.textContent = size;
                        item.append(name, fileSize);
                        fileList.append(item);
                    });
                }
            }

            function syncInputFiles() {
                const dt = new DataTransfer();
                selectedFiles.forEach((file) => dt.items.add(file));
                isInternalSync = true;
                input.files = dt.files;
                isInternalSync = false;
            }

            function renderUploads() {
                urls.forEach((url) => URL.revokeObjectURL(url));
                urls = [];
                grid.replaceChildren();

                selectedFiles.forEach((file, index) => {
                    const url = URL.createObjectURL(file);
                    urls.push(url);
                    const extension = (file.name || '').split('.').pop().toLowerCase();
                    const kind = file.type?.startsWith('image/') ? 'image' : (file.type === 'application/pdf' ? 'pdf' : 'file');
                    const card = document.createElement('button');
                    card.type = 'button';
                    card.className = 'attachment-preview-card';
                    Object.assign(card.dataset, { attachmentOpen: '', attachmentUrl: url, attachmentName: file.name, attachmentKind: kind });
                    card.setAttribute('aria-haspopup', 'dialog');
                    if (kind === 'image') {
                        const img = document.createElement('img');
                        img.dataset.attachmentImage = '';
                        img.alt = file.name;
                        img.src = url;
                        card.append(img);
                    } else {
                        const icon = document.createElement('span');
                        icon.className = 'attachment-preview-icon';
                        icon.textContent = extension.toUpperCase();
                        card.append(icon);
                    }
                    const name = document.createElement('span');
                    name.className = 'attachment-preview-name';
                    name.textContent = file.name;
                    const size = document.createElement('small');
                    size.textContent = file.size >= 1048576
                        ? `${(file.size / 1048576).toFixed(1)} MB · Preview`
                        : `${(file.size / 1024).toFixed(1)} KB · Preview`;
                    card.append(name, size);

                    const item = document.createElement('div');
                    item.className = 'attachment-file-item';
                    const discard = document.createElement('button');
                    discard.type = 'button';
                    discard.className = 'attachment-remove-btn attachment-remove';
                    discard.innerHTML = '<svg viewBox="0 0 24 24" width="13" height="13" stroke="currentColor" stroke-width="2.5" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';
                    discard.title = `Remove ${file.name}`;
                    discard.setAttribute('aria-label', `Remove selected file ${file.name}`);
                    discard.addEventListener('click', (e) => {
                        e?.preventDefault?.();
                        e?.stopPropagation?.();
                        selectedFiles.splice(index, 1);
                        syncInputFiles();
                        renderUploads();
                        input.focus();
                    });
                    item.append(card, discard);
                    grid.append(item);
                });

                updateFileListAndLabel();
            }

            input.addEventListener('change', () => {
                if (isInternalSync) return;

                const newlyChosen = Array.from(input.files || []);
                if (newlyChosen.length === 0) {
                    if (selectedFiles.length > 0) {
                        syncInputFiles();
                    }
                    return;
                }

                const toAdd = newlyChosen.filter((newFile) =>
                    !selectedFiles.some((existing) =>
                        existing.name === newFile.name &&
                        existing.size === newFile.size &&
                        existing.lastModified === newFile.lastModified
                    )
                );

                const potentialTotal = selectedFiles.length + toAdd.length;
                let countExceeded = potentialTotal > maxFiles;
                let sizeExceeded = false;
                let currentTotalSize = selectedFiles.reduce((sum, file) => sum + (file.size || 0), 0);

                for (const file of toAdd) {
                    if (selectedFiles.length >= maxFiles) {
                        countExceeded = true;
                        continue;
                    }
                    if (currentTotalSize + (file.size || 0) > maxTotalBytes) {
                        sizeExceeded = true;
                        continue;
                    }
                    selectedFiles.push(file);
                    currentTotalSize += (file.size || 0);
                }

                if (countExceeded && sizeExceeded) {
                    promptBothLimit();
                } else if (countExceeded) {
                    promptLimit();
                } else if (sizeExceeded) {
                    promptSizeLimit();
                }

                syncInputFiles();
                renderUploads();
            });

            input.form?.addEventListener('submit', (e) => {
                const totalBytes = selectedFiles.reduce((sum, file) => sum + (file.size || 0), 0);
                if (totalBytes > maxTotalBytes) {
                    e?.preventDefault?.();
                    e?.stopPropagation?.();
                    promptSizeLimit();
                    return;
                }
                if (selectedFiles.length > maxFiles) {
                    e?.preventDefault?.();
                    e?.stopPropagation?.();
                    promptLimit();
                    return;
                }
            });

            input.form?.addEventListener('reset', () => {
                selectedFiles = [];
                urls.forEach((url) => URL.revokeObjectURL(url));
                urls = [];
                grid.replaceChildren();
                updateFileListAndLabel();
            });

            if (input.files && input.files.length > 0) {
                let currentTotalSize = 0;
                selectedFiles = [];
                for (const file of Array.from(input.files)) {
                    if (selectedFiles.length >= maxFiles) break;
                    if (currentTotalSize + (file.size || 0) > maxTotalBytes) break;
                    selectedFiles.push(file);
                    currentTotalSize += (file.size || 0);
                }
                syncInputFiles();
                renderUploads();
            }
        });
    });
})();
