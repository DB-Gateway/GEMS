(() => {
    const drafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;

    // Clean up any stale drafts for transmittals that are already uploaded on the server.
    if (drafts?.remove) {
        document.querySelectorAll('form[action*="/customer-transmittals/"]').forEach(undoForm => {
            const action = undoForm.getAttribute('action') || '';
            if (/\/signed-scan\/undo(?:[?#]|$)/.test(action)) {
                const uploadAction = action.replace(/\/undo(?=[?#]|$)/, '');
                const key = drafts.formKey({ action: uploadAction }, { name: 'document' }, 'transmittal');
                void drafts.remove(key);
            } else if (/\/bank-receipt\/undo(?:[?#]|$)/.test(action)) {
                const uploadAction = action.replace(/\/undo(?=[?#]|$)/, '');
                const key = drafts.formKey({ action: uploadAction }, { name: 'bank_receipt' }, 'transmittal');
                void drafts.remove(key);
            }
        });
    }

    document.querySelectorAll('.transmittal-signed-upload-form').forEach(form => {
        if (form.hasAttribute('data-bank-receipt-modal-form')) return;
        if (form.dataset.transmittalUploadBound === 'true') return;
        form.dataset.transmittalUploadBound = 'true';

        const input = form.querySelector('input[type="file"][name="document"], input[type="file"][name="bank_receipt"]');
        const zone = form.closest('[data-bank-transmittal-receipt-card], .rfp-registration-file');
        const status = form.querySelector('[data-transmittal-upload-status]');
        if (!input || !zone || !status) return;
        const isBankReceipt = form.hasAttribute('data-bank-receipt-upload-form') || input.name === 'bank_receipt';
        const draftKey = drafts?.formKey ? drafts.formKey(form, input, 'transmittal') : '';

        let depth = 0;
        let userInteracted = false;
        const isFileDrag = event => Array.from(event.dataTransfer?.types || []).includes('Files');
        const reset = () => {
            depth = 0;
            zone.classList.remove('is-dragging');
        };
        const showStatus = (message, error = false) => {
            status.textContent = message;
            status.classList.toggle('rfp-registration-drop-error', error);
        };
        const isValidFile = file => {
            if (!file) return false;
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name) ||
                (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
                return false;
            }
            if (file.size > 10 * 1024 * 1024) return false;
            return true;
        };

        input.addEventListener('change', () => {
            userInteracted = true;
            const file = input.files?.[0] || null;
            showStatus(file ? `Selected: ${file.name}` : '');
            if (file) {
                if (draftKey && isValidFile(file)) {
                    void drafts.save(draftKey, file);
                } else if (draftKey) {
                    void drafts.remove(draftKey);
                }
                globalThis.window?.GLSViewSnap?.snap?.(zone, { block: 'nearest' });
            } else if (draftKey) {
                void drafts.remove(draftKey);
            }
        });
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (draftKey) {
                drafts.markSubmitted(draftKey);
            }
            const stepContainer = form.closest?.('[data-transmittal-document-step]');
            const plateStep = form.closest?.('[data-transmittal-plate-step]');
            const selector = isBankReceipt
                ? (form.closest?.('#bankTransmittalReceipt') ? '#bankTransmittalReceipt' : '[data-bank-transmittal-receipt-card]')
                : (stepContainer
                    ? `[data-transmittal-document-step="${stepContainer.dataset.transmittalDocumentStep}"]`
                    : (plateStep ? '[data-transmittal-plate-step]' : '#signedTransmittal'));
            globalThis.window?.GLSViewSnap?.remember?.(selector, { block: 'start' });
        });
        zone.addEventListener('dragenter', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            if (!input.disabled && ++depth) zone.classList.add('is-dragging');
        });
        zone.addEventListener('dragover', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = input.disabled ? 'none' : 'copy';
        });
        zone.addEventListener('dragleave', event => {
            event.preventDefault();
            if (--depth <= 0) reset();
        });
        zone.addEventListener('drop', event => {
            event.preventDefault();
            reset();
            if (input.disabled) return;
            const files = event.dataTransfer?.files;
            if (!files?.length) return;
            if (files.length !== 1) {
                showStatus(isBankReceipt ? 'Please drop one Transmittal Receipt file at a time.' : 'Please drop one signed scan at a time.', true);
                return;
            }
            const file = files[0];
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name) ||
                (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
                showStatus('Please choose a PDF, JPG, or PNG file.', true);
                return;
            }
            if (file.size > 10 * 1024 * 1024) {
                showStatus(isBankReceipt ? 'The Transmittal Receipt must be no larger than 10 MB.' : 'The signed scan must be no larger than 10 MB.', true);
                return;
            }
            if (!drafts?.assignFiles?.(input, [file])) {
                input.files = files;
            }
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        if (draftKey && !input.disabled && !input.files?.length) {
            void drafts.load(draftKey).then(draft => {
                if (!draft?.file || userInteracted || input.disabled || input.files?.length) return;
                if (!isValidFile(draft.file)) {
                    void drafts.remove(draftKey);
                    return;
                }
                if (drafts.assignFiles(input, [draft.file])) {
                    showStatus(`Selected: ${draft.file.name}`);
                }
            });
        }
    });

    document.querySelectorAll('.transmittal-step-container--locked').forEach(lockedStep => {
        lockedStep.addEventListener('click', () => {
            globalThis.window?.GLSViewSnap?.snap?.(lockedStep, { block: 'center' });
        });
    });
})();
