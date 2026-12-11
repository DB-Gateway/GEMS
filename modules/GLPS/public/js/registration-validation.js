(() => {
    'use strict';

    const types = ['official_receipt', 'certificate_of_registration'];
    const labels = {
        official_receipt: { short: 'OR', full: 'Official Receipt (OR)' },
        certificate_of_registration: { short: 'CR', full: 'Certificate of Registration (CR)' },
    };

    function uniqueMessages(value) {
        const messages = [];
        const seen = new Set();
        function add(item) {
            if (Array.isArray(item)) return item.forEach(add);
            if (typeof item !== 'string') return;
            const message = item.trim();
            const key = message.replace(/\s+/g, ' ');
            if (message && !seen.has(key)) {
                seen.add(key);
                messages.push(message);
            }
        }
        add(value);
        return messages;
    }

    function documentType(key) {
        const parts = String(key).split(/[.\[\]]+/);
        if (parts.includes('official_receipt')) return 'official_receipt';
        if (parts.includes('certificate_of_registration') || parts.includes('has_physical_plate')) return 'certificate_of_registration';
        return null;
    }

    const allowedMismatchFields = new Set(['customer', 'engine_no', 'chassis_no', 'mv_file_no', 'plate_assignment', 'address', 'color']);

    function hasPlateNumberMismatch(mismatches) {
        return (Array.isArray(mismatches) ? mismatches : []).some(item => item?.field === 'plate_assignment');
    }

    function filterMismatchFields(mismatches, seen = new Set()) {
        return (Array.isArray(mismatches) ? mismatches : []).filter(item => {
            const key = item?.field + ':' + (item?.document_type || '');
            if (!allowedMismatchFields.has(item?.field) || seen.has(key) || typeof item.proposed !== 'string' || !item.proposed.trim()) return false;
            seen.add(key);
            return true;
        });
    }

    function appendComparisonCards(container, items, docType) {
        const shortLabel = labels[docType]?.short || 'Document';
        items.forEach(item => {
            const row = document.createElement('div');
            row.className = 'rfp-mismatch-field';
            const heading = document.createElement('h3');
            heading.textContent = item.label || item.field;
            row.appendChild(heading);
            [['System value', item.current], [shortLabel + ' value', item.proposed]].forEach(([title, value]) => {
                const line = document.createElement('p');
                const caption = document.createElement('span');
                caption.textContent = title;
                const content = document.createElement('strong');
                content.textContent = String(value || 'Not provided');
                line.appendChild(caption);
                line.appendChild(content);
                row.appendChild(line);
            });
            container.appendChild(row);
        });
    }

    function buildEntry({ itemId = '', vehicleLabel = 'Vehicle', documents = [], errors = {}, message = '', mismatches = [] } = {}) {
        const grouped = new Map();
        (Array.isArray(documents) ? documents : []).forEach(item => {
            if (!types.includes(item?.type)) return;
            const current = grouped.get(item.type);
            grouped.set(item.type, {
                type: item.type,
                filename: String(item.filename || current?.filename || ''),
                errors: current?.errors || [],
                mismatches: filterMismatchFields([...(current?.mismatches || []), ...(item.mismatches || [])]),
            });
        });
        const generalErrors = [];
        function collect(value, key = '') {
            if (value && typeof value === 'object' && !Array.isArray(value)) {
                Object.entries(value).forEach(([name, messages]) => collect(messages, key ? `${key}.${name}` : name));
                return;
            }
            const messages = uniqueMessages(value);
            const type = documentType(key);
            if (type && messages.length) {
                if (!grouped.has(type)) grouped.set(type, { type, filename: '', errors: [], mismatches: [] });
                grouped.get(type).errors.push(...messages);
            } else {
                generalErrors.push(...messages);
            }
        }
        collect(errors);
        const docsWithErrors = types.filter(type => grouped.get(type)?.errors?.length);
        filterMismatchFields(mismatches).forEach(item => {
            const type = types.includes(item.document_type)
                ? item.document_type
                : (docsWithErrors.length === 1 ? docsWithErrors[0] : null);
            if (!type) return;
            if (!grouped.has(type)) grouped.set(type, { type, filename: '', errors: [], mismatches: [] });
            grouped.get(type).mismatches.push(item);
        });
        const result = {
            vehicleLabel: String(vehicleLabel || 'Vehicle'),
            documents: types.filter(type => grouped.has(type)).map(type => {
                const doc = grouped.get(type);
                const built = {
                    type: doc.type,
                    filename: doc.filename,
                    errors: uniqueMessages(doc.errors),
                };
                const docMismatches = filterMismatchFields(doc.mismatches);
                if (docMismatches.length) built.mismatches = docMismatches;
                return built;
            }),
            generalErrors: uniqueMessages(generalErrors),
        };
        if (itemId) result.itemId = String(itemId);
        if (!result.generalErrors.length && !result.documents.some(item => item.errors.length)) {
            result.generalErrors = uniqueMessages(message || 'The documents could not be uploaded. Please try again.');
        }
        return result;
    }

    const VALIDATION_HEADING = 'Registration document validation';
    const VALIDATION_DESCRIPTION = 'The upload was not accepted. Review the issues, then cancel the selection or choose a different file.';
    const MISMATCH_HEADING = 'Registration document validation';
    const MISMATCH_DESCRIPTION = 'The uploaded document does not match the system values. Use the OR / CR switch to review each document, then accept and upload it or cancel it.';
    const HISTORY_HEADING = 'Cancelled upload history';
    const HISTORY_DESCRIPTION = 'Review previously cancelled uploads and the issues or mismatches that caused them to be cancelled.';

    let ui = null;
    let dialogMode = 'validation';
    let entries = [];
    let vehicleIndex = 0;
    let activeType = null;
    let previousFocus = null;
    let activeUnifiedSession = null;
    let dialogWaiters = [];
    let mismatchCheckSequence = 0;
    let footerConfirmationPending = false;
    const pendingMismatchChecks = new Map();
    const documentStates = new Map();
    const queuedMismatchRequests = [];
    let drainingQueuedMismatchRequests = false;
    const cancelledUploadHistory = new Map(); // key: vehicleItemId (or 'global'), value: array of database-backed records

    const LEGACY_STORAGE_KEY = 'gls_reg_cancelled_history';
    let isFetchingHistory = false;
    let activeHistoryTargetItemId = null;
    let clearInProgress = false;
    const historyContext = {
        subjectType: null,
        rfpId: null,
        itemIds: [],
        canClear: false,
        clearUrl: '/registration/cancelled-history',
        hydratedFromServer: false,
    };

    function canUserClearHistory() {
        if (historyContext.canClear === true) return true;
        if (typeof document !== 'undefined' && typeof document.querySelector === 'function') {
            return Boolean(document.querySelector('meta[name="gls-can-clear-cancelled-history"][content="1"]'));
        }
        return false;
    }

    function purgeLegacyBrowserStorage() {
        try {
            if (typeof window !== 'undefined' && window.localStorage && typeof window.localStorage.removeItem === 'function') {
                window.localStorage.removeItem(LEGACY_STORAGE_KEY);
            }
        } catch (_) {}
        try {
            if (typeof window !== 'undefined' && window.sessionStorage && typeof window.sessionStorage.removeItem === 'function') {
                window.sessionStorage.removeItem(LEGACY_STORAGE_KEY);
            }
        } catch (_) {}
    }

    function getCsrfToken() {
        if (typeof document === 'undefined' || typeof document.querySelector !== 'function') return '';
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function normalizeDbRecord(dbItem) {
        const key = String(dbItem?.itemId || 'global');
        return {
            id: String(dbItem?.id || ('cancelled-' + Date.now() + '-' + Math.random().toString(36).slice(2, 7))),
            subjectType: dbItem?.subjectType || historyContext.subjectType || null,
            rfpId: dbItem?.rfpId != null ? String(dbItem.rfpId) : (historyContext.rfpId ? String(historyContext.rfpId) : null),
            itemId: key,
            vehicleLabel: dbItem?.vehicleLabel || 'Vehicle',
            docType: dbItem?.docType || 'official_receipt',
            filename: dbItem?.filename || '',
            mismatches: Array.isArray(dbItem?.mismatches) ? dbItem.mismatches : [],
            errors: Array.isArray(dbItem?.errors) ? dbItem.errors : [],
            actorName: dbItem?.actorName || null,
            timestamp: dbItem?.timestamp ? new Date(dbItem.timestamp) : new Date(),
            pendingSync: false,
        };
    }

    function rebuildGlobalHistoryIndex() {
        const globalOnly = (cancelledUploadHistory.get('global') || []).filter(item => String(item.itemId || 'global') === 'global');
        const combined = [...globalOnly];
        for (const [key, list] of cancelledUploadHistory.entries()) {
            if (key === 'global' || !Array.isArray(list)) continue;
            list.forEach(item => {
                if (!combined.some(existing => existing.id && item.id && String(existing.id) === String(item.id))) {
                    combined.push(item);
                }
            });
        }
        combined.sort((a, b) => new Date(b.timestamp) - new Date(a.timestamp));
        if (combined.length > 0) {
            cancelledUploadHistory.set('global', combined);
        } else {
            cancelledUploadHistory.delete('global');
        }
    }

    function applyDatabaseRecords(records, scopedItemId = null) {
        const normalized = (Array.isArray(records) ? records : []).map(normalizeDbRecord);

        if (scopedItemId && scopedItemId !== 'global') {
            const key = String(scopedItemId);
            const pendingLocal = (cancelledUploadHistory.get(key) || []).filter(item => item.pendingSync);
            const merged = [...normalized];
            pendingLocal.forEach(localItem => {
                const matched = merged.some(dbRec =>
                    dbRec.docType === localItem.docType &&
                    dbRec.filename === (localItem.filename || '') &&
                    Math.abs(new Date(dbRec.timestamp).getTime() - new Date(localItem.timestamp).getTime()) < 3500
                );
                if (!matched) merged.push(localItem);
            });
            merged.sort((a, b) => new Date(b.timestamp) - new Date(a.timestamp));
            if (merged.length > 0) {
                cancelledUploadHistory.set(key, merged);
            } else {
                cancelledUploadHistory.delete(key);
            }
            rebuildGlobalHistoryIndex();
            return;
        }

        const pendingByKey = new Map();
        for (const [key, list] of cancelledUploadHistory.entries()) {
            if (key === 'global' || !Array.isArray(list)) continue;
            const pending = list.filter(item => item.pendingSync);
            if (pending.length) pendingByKey.set(key, pending);
        }

        cancelledUploadHistory.clear();

        normalized.forEach(rec => {
            const key = String(rec.itemId || 'global');
            if (!cancelledUploadHistory.has(key)) {
                cancelledUploadHistory.set(key, []);
            }
            cancelledUploadHistory.get(key).push(rec);
        });

        for (const [key, pendingList] of pendingByKey.entries()) {
            if (!cancelledUploadHistory.has(key)) cancelledUploadHistory.set(key, []);
            const targetList = cancelledUploadHistory.get(key);
            pendingList.forEach(localItem => {
                const matched = targetList.some(dbRec =>
                    dbRec.docType === localItem.docType &&
                    dbRec.filename === (localItem.filename || '') &&
                    Math.abs(new Date(dbRec.timestamp).getTime() - new Date(localItem.timestamp).getTime()) < 3500
                );
                if (!matched) targetList.push(localItem);
            });
        }

        for (const [key, list] of cancelledUploadHistory.entries()) {
            if (key !== 'global') {
                list.sort((a, b) => new Date(b.timestamp) - new Date(a.timestamp));
            }
        }
        rebuildGlobalHistoryIndex();
    }

    function hydrateInitialHistoryFromDom() {
        if (typeof document === 'undefined' || typeof document.getElementById !== 'function') return false;
        const scriptEl = document.getElementById('rfp-cancelled-upload-history-data');
        if (!scriptEl) return false;
        try {
            const raw = scriptEl.textContent || '';
            if (!raw.trim()) return false;
            const payload = JSON.parse(raw);
            if (!payload || typeof payload !== 'object') return false;
            if (payload.subjectType) historyContext.subjectType = String(payload.subjectType);
            if (payload.rfpId != null && payload.rfpId !== '') historyContext.rfpId = String(payload.rfpId);
            if (Array.isArray(payload.itemIds)) historyContext.itemIds = payload.itemIds.map(id => String(id));
            if (typeof payload.canClear === 'boolean') historyContext.canClear = payload.canClear;
            if (payload.clearUrl) historyContext.clearUrl = String(payload.clearUrl);
            if (Array.isArray(payload.records)) {
                applyDatabaseRecords(payload.records);
                historyContext.hydratedFromServer = true;
                return true;
            }
        } catch (e) {
            console.warn('GLS: Failed parsing initial cancelled upload history payload', e);
        }
        return false;
    }

    function syncCancelledUploadToDatabase(entry) {
        if (typeof fetch !== 'function') return;
        try {
            const token = getCsrfToken();
            fetch('/registration/cancelled-history', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify({
                    item_id: entry.itemId,
                    subject_type: entry.subjectType || historyContext.subjectType || null,
                    payment_request_id: (entry.rfpId || historyContext.rfpId) ? Number(entry.rfpId || historyContext.rfpId) : null,
                    vehicle_label: entry.vehicleLabel,
                    doc_type: entry.docType,
                    filename: entry.filename,
                    mismatches: entry.mismatches,
                    errors: entry.errors,
                    timestamp: entry.timestamp instanceof Date ? entry.timestamp.toISOString() : entry.timestamp,
                }),
            })
            .then(res => (res && res.ok && typeof res.json === 'function') ? res.json() : null)
            .then(data => {
                entry.pendingSync = false;
                if (data && data.record) {
                    if (data.record.id) entry.id = String(data.record.id);
                    if (data.record.actorName) entry.actorName = data.record.actorName;
                    if (data.record.rfpId) entry.rfpId = String(data.record.rfpId);
                }
            })
            .catch(err => {
                entry.pendingSync = false;
                console.warn('GLS: Failed persisting cancelled upload to database', err);
            });
        } catch (e) {
            entry.pendingSync = false;
            console.warn('GLS: Error calling cancelled history endpoint', e);
        }
    }

    function buildHistoryQueryUrl(itemId = null) {
        const params = [];
        if (itemId && itemId !== 'global') {
            params.push('item_id=' + encodeURIComponent(String(itemId)));
        } else if (historyContext.rfpId) {
            params.push('rfp_id=' + encodeURIComponent(String(historyContext.rfpId)));
        } else if (historyContext.itemIds.length > 0) {
            params.push('item_ids=' + encodeURIComponent(historyContext.itemIds.join(',')));
        }
        if (historyContext.subjectType) {
            params.push('subject_type=' + encodeURIComponent(historyContext.subjectType));
        }
        return params.length ? `/registration/cancelled-history?${params.join('&')}` : '/registration/cancelled-history';
    }

    function fetchCancelledHistoryFromDatabase(itemId = null) {
        if (typeof fetch !== 'function' || isFetchingHistory) return Promise.resolve(false);
        isFetchingHistory = true;
        try {
            const url = buildHistoryQueryUrl(itemId);

            return fetch(url, {
                method: 'GET',
                headers: {
                    'Accept': 'application/json',
                },
            })
            .then(res => (res && res.ok && typeof res.json === 'function') ? res.json() : null)
            .then(data => {
                if (data && Array.isArray(data.records)) {
                    applyDatabaseRecords(data.records, itemId);
                    updateAllHistoryButtonVisibility();
                    dispatchCancelledHistoryUpdated({ itemId: itemId || 'global' });
                    return true;
                }
                return false;
            })
            .catch(() => false)
            .finally(() => {
                isFetchingHistory = false;
            });
        } catch (e) {
            isFetchingHistory = false;
            return Promise.resolve(false);
        }
    }

    function dispatchCancelledHistoryUpdated(detail = {}) {
        if (typeof window !== 'undefined' && typeof window.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
            window.dispatchEvent(new CustomEvent('registration:cancelled-history-updated', { detail }));
        }
    }

    function updateAllHistoryButtonVisibility() {
        if (typeof document === 'undefined') return;
        const globalHas = hasCancelledHistory();
        const globalBtn = typeof document.getElementById === 'function' ? document.getElementById('rfp-global-cancelled-history-btn') : null;
        if (globalBtn) {
            const btnItemId = globalBtn.dataset?.itemId;
            const showGlobal = btnItemId ? hasCancelledHistory(btnItemId) : globalHas;
            globalBtn.hidden = !showGlobal;
            globalBtn.style.display = showGlobal ? 'inline-flex' : 'none';
        }

        if (typeof document.querySelectorAll === 'function') {
            document.querySelectorAll('[data-registration-cancelled-history]').forEach(btn => {
                if (btn.id === 'rfp-global-cancelled-history-btn') return;
                const itemId = btn.dataset?.itemId || btn.closest?.('form.rfp-registration-upload, article.rfp-registration-vehicle')?.dataset?.itemId;
                const has = itemId ? hasCancelledHistory(itemId) : globalHas;
                btn.hidden = !has;
                btn.style.display = has ? 'inline-flex' : 'none';
            });
            document.querySelectorAll('[data-registration-cancelled-history-clear]').forEach(btn => {
                const itemId = btn.dataset?.itemId || btn.closest?.('article.rfp-registration-vehicle')?.dataset?.itemId;
                const has = itemId ? hasCancelledHistory(itemId) : globalHas;
                btn.hidden = !has;
                btn.style.display = has ? 'inline-flex' : 'none';
            });
        }
    }

    purgeLegacyBrowserStorage();
    if (typeof document !== 'undefined') {
        const seeded = hydrateInitialHistoryFromDom();
        if (!seeded && typeof window !== 'undefined') {
            void fetchCancelledHistoryFromDatabase();
        }
        if (document.readyState === 'loading' && typeof document.addEventListener === 'function') {
            document.addEventListener('DOMContentLoaded', () => {
                purgeLegacyBrowserStorage();
                const domSeeded = hydrateInitialHistoryFromDom();
                if (!domSeeded) {
                    void fetchCancelledHistoryFromDatabase();
                }
                updateAllHistoryButtonVisibility();
            });
        } else {
            updateAllHistoryButtonVisibility();
        }
    }

    function pendingMismatchTypes() {
        return new Set(pendingMismatchChecks.values());
    }

    function hasPendingMismatchChecks() {
        return pendingMismatchChecks.size > 0;
    }

    function documentStateKey(context = {}) {
        return context.itemId ? `item:${context.itemId}` : (context.vehicleLabel ? `vehicle:${context.vehicleLabel}` : 'global');
    }

    function knownDocumentStates(context) {
        return documentStates.get(documentStateKey(context)) || new Map();
    }

    function reportDocumentState(type, state, context = {}) {
        if (!types.includes(type) || !['checked', 'saved'].includes(state)) return false;
        const key = documentStateKey(context);
        if (!documentStates.has(key)) documentStates.set(key, new Map());
        documentStates.get(key).set(type, { state, filename: String(context.filename || '') });
        if (!ui?.dialog.open) return true;
        if (activeUnifiedSession && documentStateKey(activeUnifiedSession.context) === key) {
            activeUnifiedSession.setDocumentState(type, state, context.filename);
        } else if (!activeUnifiedSession && dialogMode === 'validation' && documentStateKey(entries[vehicleIndex]) === key) {
            const entry = entries[vehicleIndex];
            let doc = entry.documents.find(doc => doc.type === type);
            if (!doc) {
                doc = { type, filename: '', errors: [] };
                entry.documents.push(doc);
                entry.documents.sort((a, b) => types.indexOf(a.type) - types.indexOf(b.type));
            }
            doc.state = state;
            doc.errors = [];
            if (context.filename) doc.filename = String(context.filename);
            refreshValidationVehicle();
        }
        return true;
    }

    function finishDialog() {
        if (!ui || ui.dialog.open) return;
        const session = activeUnifiedSession;
        activeUnifiedSession = null;
        setMode('validation');
        session?.finish();
        if (previousFocus && previousFocus.isConnected !== false && typeof previousFocus.focus === 'function') previousFocus.focus();
        previousFocus = null;
        flushDialogWaiters();
    }

    function closeDialog() {
        ui.dialog.close();
        // Native close events are queued. Retire this session now, before a
        // late OR/CR response can attach to a closed review.
        finishDialog();
    }

    function updateCheckingProgress() {
        if (!ui) return;
        const pending = [...pendingMismatchTypes()];
        const checking = pending.length > 0 && dialogMode !== 'history';
        if (ui.checking) ui.checking.hidden = !checking;
        if (ui.checkStatus) ui.checkStatus.textContent = checking
            ? `Checking ${pending.map(type => labels[type].short).join(' and ')}...`
            : '';
        if (ui.checkProgress) {
            ui.checkProgress.hidden = !checking;
            ui.checkProgress.setAttribute('aria-busy', String(checking));
        }
    }

    // An upload can finish after its sibling has already been decided. Keep the
    // shared review open until every in-flight OR/CR check has reported back so
    // a late issue is added to this dialog instead of opening a second one.
    function beginMismatchCheck(type, context = {}) {
        if (!types.includes(type)) return null;
        if (context?.resetDocumentState) {
            documentStates.get(documentStateKey(context))?.delete(type);
            if (activeUnifiedSession && documentStateKey(activeUnifiedSession.context) === documentStateKey(context)) {
                activeUnifiedSession.clearDocumentState(type);
            }
        }
        const token = `registration-mismatch-check-${++mismatchCheckSequence}`;
        pendingMismatchChecks.set(token, type);
        updateCheckingProgress();
        if (activeUnifiedSession) activeUnifiedSession.pendingChanged();
        else refreshValidationVehicle();
        return token;
    }

    function endMismatchCheck(token) {
        if (!token || !pendingMismatchChecks.delete(token)) return false;
        updateCheckingProgress();
        if (activeUnifiedSession) activeUnifiedSession.pendingChanged();
        else refreshValidationVehicle();
        return true;
    }

    function fillErrors(list, messages) {
        list.replaceChildren();
        messages.forEach(message => {
            const item = document.createElement('li');
            item.textContent = message;
            list.appendChild(item);
        });
    }

    function setMode(mode) {
        dialogMode = mode;
        const mismatch = mode === 'mismatch';
        const history = mode === 'history';
        if (ui.heading) ui.heading.textContent = history ? HISTORY_HEADING : (mismatch ? MISMATCH_HEADING : VALIDATION_HEADING);
        if (ui.description) ui.description.textContent = history ? HISTORY_DESCRIPTION : (mismatch ? MISMATCH_DESCRIPTION : VALIDATION_DESCRIPTION);
        if (ui.defaultActions && ui.defaultActions !== ui.mismatchActions) ui.defaultActions.hidden = mismatch || history;
        if (ui.mismatchActions && ui.mismatchActions !== ui.defaultActions) ui.mismatchActions.hidden = (!mismatch && !history);
        if (ui.defaultActions && ui.defaultActions === ui.mismatchActions) ui.defaultActions.hidden = false;
        if (ui.historyClose) {
            ui.historyClose.hidden = !history;
            if (history) {
                ui.historyClose.textContent = (activeUnifiedSession && activeUnifiedSession.isReviewActive) ? 'Back to review' : 'Close';
            }
        }
        if (ui.historyClear) {
            ui.historyClear.hidden = !history || !canUserClearHistory();
        }
        if (ui.mismatchConfirm) {
            ui.mismatchConfirm.hidden = !mismatch;
            if (!mismatch) ui.mismatchConfirm.disabled = true;
        }
        if (ui.mismatchCancel) ui.mismatchCancel.hidden = history;
        if (ui.cancelBtn && ui.cancelBtn !== ui.mismatchCancel) ui.cancelBtn.hidden = history;
        if (ui.mismatchFields) ui.mismatchFields.hidden = (!mismatch && !history);
        ui.errors.hidden = mismatch || history;
        if (mismatch || history) {
            if (ui.picker) ui.picker.hidden = true;
            if (ui.vehicleLabel) ui.vehicleLabel.hidden = !history;
            if (ui.general) ui.general.hidden = true;
            if (ui.filename) ui.filename.hidden = false;
        }
        updateCheckingProgress();
    }

    function showDocument(type, focusTab = false) {
        const entry = entries[vehicleIndex];
        const item = entry?.documents?.find(item => item.type === type);
        activeType = item?.type || null;
        ui.document.hidden = !item;
        ui.tabs.querySelectorAll('[role="tab"]').forEach(tab => {
            const selected = tab.dataset.documentType === activeType;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            if (selected && focusTab) tab.focus();
        });
        if (!item) return;
        ui.document.setAttribute('aria-labelledby', `rfp-validation-tab-${item.type}`);
        ui.title.textContent = labels[item.type].full;
        ui.filename.textContent = item.filename;
        ui.filename.hidden = !item.filename;
        fillErrors(ui.errors, item.errors);
        const comparisons = filterMismatchFields(item.mismatches);
        if (ui.mismatchFields) {
            ui.mismatchFields.replaceChildren();
            if (comparisons.length > 0) {
                if (hasPlateNumberMismatch(comparisons)) {
                    const notice = document.createElement('div');
                    notice.className = 'rfp-mismatch-status-banner rfp-mismatch-status-cancelled';
                    notice.textContent = 'Plate number mismatch cannot be accepted. Cancel this upload and provide a document with the matching plate number.';
                    ui.mismatchFields.appendChild(notice);
                }
                appendComparisonCards(ui.mismatchFields, comparisons, item.type);
                ui.mismatchFields.hidden = false;
            } else {
                ui.mismatchFields.hidden = true;
            }
        }
        ui.empty.textContent = item.state === 'saved' ? 'This document has been uploaded.'
            : item.state === 'checked' ? 'Document checked. Ready to upload.'
            : 'No validation errors were reported for this document.';
        ui.empty.hidden = item.errors.length > 0 || comparisons.length > 0;
    }

    function renderVehicle(preferredType = null) {
        const entry = entries[vehicleIndex];
        if (!entry) return;
        if (ui.vehicle) ui.vehicle.value = String(vehicleIndex);
        if (ui.vehicleLabel) {
            ui.vehicleLabel.textContent = entry.vehicleLabel;
            ui.vehicleLabel.hidden = entries.length > 1;
        }
        ui.tabs.replaceChildren();
        entry.documents.forEach(item => {
            const tab = document.createElement('button');
            tab.type = 'button';
            tab.id = `rfp-validation-tab-${item.type}`;
            tab.className = 'rfp-validation-tab';
            tab.dataset.documentType = item.type;
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-controls', 'rfp-validation-document');
            const pending = pendingMismatchTypes().has(item.type);
            const state = item.errors.length ? 'review' : (item.state || (pending ? 'checking' : 'idle'));
            tab.dataset.documentState = state;
            tab.setAttribute('aria-busy', String(pending));
            tab.setAttribute('aria-label', state === 'saved' ? `${labels[item.type].full}: Uploaded`
                : state === 'checked' ? `${labels[item.type].full}: Checked, ready to upload` : pending
                ? `${labels[item.type].full}: checking for issues`
                : `${labels[item.type].full}: ${item.errors.length} ${item.errors.length === 1 ? 'issue' : 'issues'}`);
            const label = document.createElement('span');
            label.textContent = labels[item.type].short;
            const count = document.createElement('span');
            count.className = 'rfp-validation-count';
            count.textContent = ['checked', 'saved'].includes(state) ? '✓' : String(item.errors.length);
            if (['checked', 'saved'].includes(state)) count.className += ' rfp-count-accepted';
            count.setAttribute('aria-hidden', 'true');
            tab.appendChild(label);
            tab.appendChild(count);
            tab.addEventListener('click', () => showDocument(item.type));
            tab.addEventListener('keydown', event => {
                const index = entry.documents.findIndex(document => document.type === item.type);
                let next;
                if (event.key === 'ArrowRight') next = (index + 1) % entry.documents.length;
                if (event.key === 'ArrowLeft') next = (index - 1 + entry.documents.length) % entry.documents.length;
                if (event.key === 'Home') next = 0;
                if (event.key === 'End') next = entry.documents.length - 1;
                if (next === undefined) return;
                event.preventDefault();
                showDocument(entry.documents[next].type, true);
            });
            ui.tabs.appendChild(tab);
        });
        ui.tabs.hidden = !entry.documents.length;
        fillErrors(ui.generalErrors, entry.generalErrors);
        ui.general.hidden = !entry.generalErrors.length;
        const preferred = entry.documents.find(item => item.type === preferredType);
        const firstWithErrors = entry.documents.find(item => item.errors.length);
        if (preferred) {
            showDocument(preferred.type);
        } else if (firstWithErrors) {
            showDocument(firstWithErrors.type);
        } else if (entry.documents[0]) {
            showDocument(entry.documents[0].type);
        } else {
            ui.document.hidden = true;
        }
    }

    function refreshValidationVehicle() {
        if (!ui?.dialog.open || dialogMode !== 'validation') return;
        const focusedType = [...ui.tabs.querySelectorAll('[role="tab"]')]
            .find(tab => tab === document.activeElement)?.dataset.documentType;
        renderVehicle(activeType);
        if (focusedType) showDocument(focusedType, true);
    }

    function sameVehicle(first, second) {
        if (!first || !second) return false;
        if (first.itemId && second.itemId) return String(first.itemId) === String(second.itemId);
        return Boolean(first.vehicleLabel && first.vehicleLabel === second.vehicleLabel);
    }

    function mergeValidationEntry(current, incoming) {
        const documents = new Map(current.documents.map(item => [item.type, item]));
        incoming.documents.forEach(item => {
            const previous = documents.get(item.type);
            const mergedDoc = {
                ...item,
                filename: item.filename || previous?.filename || '',
                // Responses include the sibling's filename even when only the
                // current document was checked. Retain its reported issues.
                errors: item.errors.length ? item.errors : (previous?.errors || []),
            };
            const mergedMismatches = filterMismatchFields(item.mismatches?.length ? item.mismatches : (previous?.mismatches || []));
            if (mergedMismatches.length) mergedDoc.mismatches = mergedMismatches;
            else delete mergedDoc.mismatches;
            documents.set(item.type, mergedDoc);
        });
        current.documents = types.filter(type => documents.has(type)).map(type => documents.get(type));
        current.generalErrors = uniqueMessages([...current.generalErrors, ...incoming.generalErrors]);
        if (incoming.itemId) current.itemId = incoming.itemId;
    }

    function flushDialogWaiters() {
        const waiting = dialogWaiters;
        dialogWaiters = [];
        waiting.forEach(resolve => resolve());
    }

    async function waitForDialog() {
        while (ui.dialog.open) {
            await new Promise(resolve => dialogWaiters.push(resolve));
        }
    }

    function requestFooterAction(isAccept) {
        if (footerConfirmationPending) return;
        const session = activeUnifiedSession;
        const currentType = activeType;
        const currentVehicle = vehicleIndex;
        const entry = entries[currentVehicle];
        if (session?.resolvedStatus.has(currentType)) return;
        if (isAccept && session?.isAcceptBlocked?.(currentType)) return;

        const apply = (proceedWithoutWaiting = false) => {
            if (!ui.dialog.open) return;
            const convertedToReview = !session && activeUnifiedSession && entries[currentVehicle] === entry && (
                (entry?.itemId && String(activeUnifiedSession.context.itemId) === String(entry.itemId))
                || (!entry?.itemId && entry?.vehicleLabel === activeUnifiedSession.context.vehicleLabel)
            );
            if (activeUnifiedSession !== session && !convertedToReview) return;
            if (activeUnifiedSession) {
                activeUnifiedSession.decide(isAccept, currentType, proceedWithoutWaiting);
                return;
            }
            if (isAccept || entries[currentVehicle] !== entry) return;
            closeDialog();
            const event = typeof CustomEvent === 'function'
                ? new CustomEvent('registration:cancel-file', { detail: { docType: currentType, vehicleIndex: currentVehicle, itemId: entry?.itemId } })
                : null;
            if (event) {
                document.dispatchEvent?.(event);
                window.dispatchEvent?.(event);
            }
        };

        const pending = [...pendingMismatchTypes()].filter(type => type !== currentType);
        if (!pending.length) {
            apply();
            return;
        }
        if (typeof window.GLSDialog?.confirm !== 'function') return;
        const pendingLabel = pending.map(type => labels[type].short).join(' and ');
        const currentLabel = labels[currentType]?.short || 'selected document';
        const action = isAccept ? `accept ${currentLabel} and upload it` : `cancel the ${currentLabel} upload`;
        footerConfirmationPending = true;
        void (async () => {
            try {
                const confirmed = await window.GLSDialog.confirm(
                    `${pendingLabel} is still being checked. Do you want to ${action} without waiting? ${pendingLabel} will continue checking.`,
                    {
                        title: 'Document check still running',
                        confirmText: isAccept ? `Accept ${currentLabel} and upload` : `Cancel ${currentLabel} upload`,
                        cancelText: 'Keep waiting',
                        tone: 'warning',
                    }
                );
                if (confirmed) apply(true);
            } finally {
                footerConfirmationPending = false;
            }
        })();
    }

    function initialize() {
        if (ui) return true;
        if (typeof document === 'undefined') return false;
        const dialog = document.getElementById('rfp-registration-validation-modal');
        if (!dialog || typeof dialog.showModal !== 'function') return false;
        const find = attribute => dialog.querySelector(`[data-validation-${attribute}]`);
        ui = {
            dialog, picker: find('vehicle-picker'), vehicle: find('vehicle'), vehicleLabel: find('vehicle-label'),
            tabs: find('tabs'), document: find('document'), title: find('document-title'), filename: find('filename'),
            errors: find('document-errors'), empty: find('empty'), general: find('general'), generalErrors: find('general-errors'),
            heading: find('heading'), description: find('description'), mismatchFields: find('mismatch-fields'),
            checking: find('checking'), checkStatus: find('check-status'), checkProgress: find('check-progress'),
            defaultActions: dialog.querySelector('[data-validation-default-actions]'),
            mismatchActions: dialog.querySelector('[data-validation-mismatch-actions]'),
            mismatchConfirm: dialog.querySelector('[data-validation-mismatch-confirm]'),
            mismatchCancel: dialog.querySelector('[data-validation-mismatch-cancel]'),
            cancelBtn: dialog.querySelector('[data-registration-validation-cancel]'),
            historyClose: dialog.querySelector('[data-registration-history-close]'),
            historyClear: dialog.querySelector('[data-registration-history-clear]'),
        };
        dialog.querySelectorAll('[data-registration-validation-close]').forEach(button => button.addEventListener('click', closeDialog));
        dialog.querySelectorAll('[data-registration-history-close]').forEach(button => button.addEventListener('click', () => {
            if (activeUnifiedSession && activeUnifiedSession.isReviewActive) {
                activeUnifiedSession.returnFromHistory();
                return;
            }
            closeDialog();
        }));
        dialog.querySelectorAll('[data-registration-history-clear]').forEach(button => button.addEventListener('click', () => {
            void promptAndClearCancelledHistory(activeHistoryTargetItemId);
        }));
        dialog.querySelectorAll('[data-registration-validation-cancel]').forEach(button => button.addEventListener('click', () => requestFooterAction(false)));
        ui.mismatchConfirm?.addEventListener('click', () => requestFooterAction(true));
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            closeDialog();
        });
        dialog.addEventListener('close', finishDialog);
        ui.vehicle?.addEventListener('change', () => {
            if (dialogMode === 'history' && typeof ui.dialog._onHistoryVehicleChange === 'function') {
                ui.dialog._onHistoryVehicleChange(ui.vehicle.value);
                return;
            }
            vehicleIndex = Number(ui.vehicle.value);
            renderVehicle();
        });
        return true;
    }

    function normalizeEntries(entryOrArray) {
        return (Array.isArray(entryOrArray) ? entryOrArray : [entryOrArray]).filter(Boolean).map(entry => {
            if (entry.errors || !Array.isArray(entry.generalErrors)) return buildEntry(entry);
            const item = {
                vehicleLabel: String(entry.vehicleLabel || 'Vehicle'),
                documents: (entry.documents || []).filter(item => types.includes(item.type)).map(item => {
                    const normalizedDoc = { type: item.type, filename: String(item.filename || ''), errors: uniqueMessages(item.errors) };
                    const docMismatches = filterMismatchFields(item.mismatches);
                    if (docMismatches.length) normalizedDoc.mismatches = docMismatches;
                    return normalizedDoc;
                }),
                generalErrors: uniqueMessages(entry.generalErrors),
            };
            if (entry.itemId) item.itemId = String(entry.itemId);
            return item;
        });
    }

    function ensureUnifiedSession() {
        if (activeUnifiedSession) return activeUnifiedSession;

        let activeDocType = 'official_receipt';
        const docErrors = new Map([['official_receipt', []], ['certificate_of_registration', []]]);
        const docComparisons = new Map([['official_receipt', []], ['certificate_of_registration', []]]);
        const docFilenames = new Map([['official_receipt', ''], ['certificate_of_registration', '']]);
        const docStates = new Map();
        const mismatchFields = [];
        const seenMismatches = new Set();
        const resolvedStatus = new Map();
        const resolvedDecisions = new Map();
        const docWaiters = new Map();
        const generalWaiters = [];
        let generalValidationErrors = [];

        function typeOf(item) {
            if (item.document_type && types.includes(item.document_type)) return item.document_type;
            return mismatchFields.some(f => f.document_type === 'certificate_of_registration') && !mismatchFields.some(f => f.document_type === 'official_receipt')
                ? 'certificate_of_registration'
                : 'official_receipt';
        }

        function fieldsFor(type) {
            return mismatchFields.filter(item => typeOf(item) === type);
        }

        function comparisonsFor(type) {
            return docComparisons.get(type) || [];
        }

        function displayMismatchesFor(type) {
            return filterMismatchFields([...fieldsFor(type), ...comparisonsFor(type)]);
        }

        function errorsFor(type) {
            return docErrors.get(type) || [];
        }

        function totalCount(type) {
            return errorsFor(type).length + fieldsFor(type).length;
        }

        function availableTypes() {
            return types.filter(type => totalCount(type) > 0 || resolvedStatus.has(type) || docStates.has(type));
        }

        function unresolvedTypes() {
            return types.filter(type => totalCount(type) > 0 && !resolvedStatus.has(type));
        }

        function updateFooterActions(type) {
            const currentMismatches = fieldsFor(type);
            const currentErrors = errorsFor(type);
            const hasMismatches = currentMismatches.length > 0;
            const hasErrors = currentErrors.length > 0;
            const isResolved = resolvedStatus.has(type);
            const status = resolvedStatus.get(type);
            const saved = docStates.get(type) === 'saved';

            // Container visibility differentiated based on which side user is on
            if (ui.mismatchActions && ui.mismatchActions !== ui.defaultActions) ui.mismatchActions.hidden = !hasMismatches && !isResolved;
            if (ui.defaultActions && ui.defaultActions !== ui.mismatchActions) ui.defaultActions.hidden = hasMismatches && !hasErrors;
            if (ui.defaultActions && ui.defaultActions === ui.mismatchActions) ui.defaultActions.hidden = false;

            // Cancel button
            if (ui.mismatchCancel) {
                if (isResolved) {
                    ui.mismatchCancel.textContent = status === 'cancelled' ? 'Cancelled ✕' : 'Cancel ' + labels[type].short + ' upload';
                    ui.mismatchCancel.disabled = true;
                } else {
                    ui.mismatchCancel.textContent = 'Cancel ' + labels[type].short + ' upload';
                    ui.mismatchCancel.disabled = saved;
                }
            }
            if (ui.cancelBtn && ui.cancelBtn !== ui.mismatchCancel) {
                if (isResolved) {
                    ui.cancelBtn.textContent = status === 'cancelled' ? 'Cancelled ✕' : 'Cancel ' + labels[type].short + ' upload';
                    ui.cancelBtn.disabled = true;
                } else {
                    ui.cancelBtn.textContent = 'Cancel ' + labels[type].short + ' upload';
                    ui.cancelBtn.disabled = saved;
                }
            }

            // Continue upload button (the mismatch accept option)
            const plateBlocked = hasPlateNumberMismatch(displayMismatchesFor(type));
            if (ui.mismatchConfirm) {
                if (isResolved) {
                    ui.mismatchConfirm.hidden = false;
                    ui.mismatchConfirm.disabled = true;
                    ui.mismatchConfirm.textContent = status === 'accepted' ? 'Accepted ✓' : 'Continue ' + labels[type].short + ' upload';
                } else if (hasMismatches && !hasErrors && !plateBlocked) {
                    ui.mismatchConfirm.hidden = false;
                    ui.mismatchConfirm.disabled = false;
                    ui.mismatchConfirm.textContent = 'Accept ' + labels[type].short + ' and upload';
                } else {
                    ui.mismatchConfirm.hidden = true;
                    ui.mismatchConfirm.disabled = true;
                }
            }
        }

        function renderFields() {
            ui.document.hidden = false;
            ui.document.setAttribute('aria-labelledby', `rfp-validation-tab-${activeDocType}`);
            ui.title.textContent = labels[activeDocType].full;
            const filename = docFilenames.get(activeDocType) || '';
            ui.filename.textContent = filename;
            ui.filename.hidden = !filename;

            const isResolved = resolvedStatus.has(activeDocType);
            const status = resolvedStatus.get(activeDocType);

            if (!isResolved && !totalCount(activeDocType) && docStates.has(activeDocType)) {
                ui.errors.hidden = true;
                ui.mismatchFields?.replaceChildren();
                if (ui.mismatchFields) ui.mismatchFields.hidden = true;
                ui.empty.hidden = false;
                ui.empty.textContent = docStates.get(activeDocType) === 'saved'
                    ? 'This document has been uploaded.' : 'Document checked. Ready to upload.';
                updateFooterActions(activeDocType);
                return;
            }

            if (isResolved) {
                if (status === 'accepted') {
                    if (ui.mismatchFields) {
                        ui.mismatchFields.replaceChildren();
                        ui.mismatchFields.hidden = true;
                    }
                    ui.errors.hidden = true;
                    ui.empty.hidden = false;
                    const pending = [...pendingMismatchTypes()].filter(type => type !== activeDocType);
                    ui.empty.textContent = pending.length
                        ? `${labels[activeDocType].full} mismatch accepted. Checking ${pending.map(type => labels[type].short).join(' and ')}…`
                        : `${labels[activeDocType].full} mismatch accepted. The document will be uploaded.`;
                    updateFooterActions(activeDocType);
                    return;
                } else {
                    // Cancelled document: display cancelled banner AND mismatch fields!
                    const currentMismatches = displayMismatchesFor(activeDocType);
                    const errs = errorsFor(activeDocType);

                    if (ui.mismatchFields && currentMismatches.length > 0) {
                        ui.mismatchFields.replaceChildren();

                        const banner = document.createElement('div');
                        banner.className = 'rfp-mismatch-status-banner rfp-mismatch-status-cancelled';
                        banner.innerHTML = `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg><span>${labels[activeDocType].full} upload cancelled. The mismatches that caused this document to be cancelled are shown below:</span>`;
                        ui.mismatchFields.appendChild(banner);

                        appendComparisonCards(ui.mismatchFields, currentMismatches, activeDocType);
                        ui.mismatchFields.hidden = false;
                    } else if (ui.mismatchFields) {
                        ui.mismatchFields.replaceChildren();
                        ui.mismatchFields.hidden = true;
                    }

                    if (errs.length > 0) {
                        fillErrors(ui.errors, errs);
                        ui.errors.hidden = false;
                    } else {
                        ui.errors.hidden = true;
                    }

                    ui.empty.hidden = (currentMismatches.length > 0 || errs.length > 0);
                    ui.empty.textContent = `${labels[activeDocType].full} upload cancelled. No specific errors were recorded.`;

                    updateFooterActions(activeDocType);
                    return;
                }
            }

            // Display validation errors if any
            const errs = errorsFor(activeDocType);
            if (errs.length > 0) {
                fillErrors(ui.errors, errs);
                ui.errors.hidden = false;
            } else {
                ui.errors.hidden = true;
            }

            // Display mismatch fields (both overridable and read-only validation comparisons) if any
            const currentMismatches = displayMismatchesFor(activeDocType);
            if (ui.mismatchFields && currentMismatches.length > 0) {
                ui.mismatchFields.replaceChildren();
                if (hasPlateNumberMismatch(currentMismatches)) {
                    const notice = document.createElement('div');
                    notice.className = 'rfp-mismatch-status-banner rfp-mismatch-status-cancelled';
                    notice.textContent = 'Plate number mismatch cannot be accepted. Cancel this upload and provide a document with the matching plate number.';
                    ui.mismatchFields.appendChild(notice);
                }
                appendComparisonCards(ui.mismatchFields, currentMismatches, activeDocType);
                ui.mismatchFields.hidden = false;
            } else if (ui.mismatchFields) {
                ui.mismatchFields.replaceChildren();
                ui.mismatchFields.hidden = true;
            }

            const hasAnyIssues = errs.length > 0 || currentMismatches.length > 0;
            ui.empty.hidden = hasAnyIssues;
            ui.empty.textContent = 'No validation errors or mismatches were reported for this document.';

            updateFooterActions(activeDocType);
        }

        function select(type, focusTab = false) {
            if (!totalCount(type) && !resolvedStatus.has(type) && !docStates.has(type)) return;
            activeDocType = type;
            activeType = type;
            ui.tabs.querySelectorAll('[role="tab"]').forEach(tab => {
                const selected = tab.dataset.documentType === activeDocType;
                tab.setAttribute('aria-selected', String(selected));
                tab.tabIndex = selected ? 0 : -1;
                if (selected && focusTab) tab.focus();
            });
            renderFields();
        }

        function renderTabs() {
            updateCheckingProgress();
            ui.tabs.replaceChildren();
            ui.tabs.hidden = false;
            types.forEach(type => {
                const count = totalCount(type);
                const isResolved = resolvedStatus.has(type);
                const status = resolvedStatus.get(type);
                const isPending = !isResolved && pendingMismatchTypes().has(type);
                const completedState = docStates.get(type);

                const tab = document.createElement('button');
                tab.type = 'button';
                tab.id = `rfp-validation-tab-${type}`;
                tab.className = 'rfp-validation-tab';
                tab.dataset.documentType = type;
                tab.disabled = count === 0 && !isResolved && !completedState;
                tab.dataset.documentState = count && !isResolved ? 'review' : (completedState || (isResolved ? status : (isPending ? 'checking' : 'idle')));
                tab.setAttribute('role', 'tab');
                tab.setAttribute('aria-controls', 'rfp-validation-document');
                tab.setAttribute('aria-busy', String(isPending));

                const label = document.createElement('span');
                label.textContent = labels[type].short;

                const countSpan = document.createElement('span');
                countSpan.className = 'rfp-validation-count';
                countSpan.setAttribute('aria-hidden', 'true');

                if (isResolved) {
                    if (status === 'accepted') {
                        countSpan.textContent = '✓';
                        countSpan.className = 'rfp-validation-count rfp-count-accepted';
                        tab.setAttribute('aria-label', `${labels[type].full}: Accepted`);
                    } else {
                        countSpan.textContent = '✕';
                        countSpan.className = 'rfp-validation-count rfp-count-cancelled';
                        tab.setAttribute('aria-label', `${labels[type].full}: Cancelled`);
                    }
                } else if (!count && completedState) {
                    countSpan.textContent = '✓';
                    countSpan.className = 'rfp-validation-count rfp-count-accepted';
                    tab.setAttribute('aria-label', `${labels[type].full}: ${completedState === 'saved' ? 'Uploaded' : 'Checked, ready to upload'}`);
                } else {
                    countSpan.textContent = String(count);
                    tab.setAttribute('aria-label', isPending
                        ? `${labels[type].full}: checking for issues`
                        : `${labels[type].full}: ${count} ${count === 1 ? 'issue' : 'issues'}`);
                }

                tab.appendChild(label);
                tab.appendChild(countSpan);
                tab.addEventListener('click', () => select(type));
                tab.addEventListener('keydown', event => {
                    const available = availableTypes();
                    const index = available.indexOf(type);
                    let next;
                    if (event.key === 'ArrowRight') next = (index + 1) % available.length;
                    if (event.key === 'ArrowLeft') next = (index - 1 + available.length) % available.length;
                    if (event.key === 'Home') next = 0;
                    if (event.key === 'End') next = available.length - 1;
                    if (next === undefined) return;
                    event.preventDefault();
                    select(available[next], true);
                });
                ui.tabs.appendChild(tab);
            });

            const available = availableTypes();
            if (!activeDocType || (!totalCount(activeDocType) && !resolvedStatus.has(activeDocType) && !docStates.has(activeDocType))) {
                const firstPending = types.find(t => totalCount(t) > 0 && !resolvedStatus.has(t));
                select(firstPending || available[0] || types[0]);
            } else {
                select(activeDocType);
            }
        }

        function makeDecision(isAccept, doc = activeDocType) {
            const remaining = mismatchFields.filter(item => typeOf(item) !== doc && !resolvedStatus.has(typeOf(item)));
            const remainingTypes = [...new Set(remaining.map(item => typeOf(item)))];
            return {
                accepted: isAccept,
                cancelled: !isAccept,
                docType: doc,
                otherDocType: remainingTypes[0] || null,
                remainingMismatches: remaining,
            };
        }

        function resolveFor(doc, outcome) {
            const waiters = docWaiters.get(doc) || [];
            docWaiters.set(doc, []);
            waiters.forEach(fn => fn(outcome));
            if (generalWaiters.length) {
                const fn = generalWaiters.shift();
                fn(outcome);
            }
        }

        const session = {
            isReviewActive: true,
            returnFromHistory() {
                setMode('mismatch');
                renderTabs();
                renderFields();
            },
            context: {},
            clearDocumentState(type) {
                docStates.delete(type);
                renderTabs();
            },
            setDocumentState(type, state, filename, fromCache = false) {
                const selectedFilename = session.context.filenames?.[type];
                if (fromCache && (totalCount(type) || (filename && selectedFilename && filename !== selectedFilename))) return;
                docStates.set(type, state);
                if (filename) docFilenames.set(type, String(filename));
                if (!fromCache && !resolvedStatus.has(type)) docErrors.set(type, []);
                renderTabs();
            },
            setFilename(type, filename) {
                if (types.includes(type) && filename) {
                    docFilenames.set(type, String(filename));
                    if (activeDocType === type && ui?.filename) {
                        ui.filename.textContent = String(filename);
                        ui.filename.hidden = false;
                    }
                }
            },
            resolvedDecisions,
            resolvedStatus,
            typeOf,
            isAcceptBlocked(type = activeDocType) {
                return errorsFor(type).length > 0 || hasPlateNumberMismatch(displayMismatchesFor(type));
            },
            append(more) {
                const added = filterMismatchFields(more, seenMismatches);
                if (!added.length) return false;
                mismatchFields.push(...added);
                renderTabs();
                if (activeDocType && resolvedStatus.has(activeDocType)) {
                    const firstPending = types.find(t => totalCount(t) > 0 && !resolvedStatus.has(t));
                    if (firstPending) select(firstPending);
                }
                return true;
            },
            addErrors(normalizedList) {
                (normalizedList || []).forEach(entry => {
                    (entry.documents || []).forEach(doc => {
                        if (!types.includes(doc.type)) return;
                        const current = docErrors.get(doc.type) || [];
                        const merged = uniqueMessages([...current, ...(doc.errors || [])]);
                        docErrors.set(doc.type, merged);
                        if (doc.mismatches?.length) {
                            const existingComparisons = docComparisons.get(doc.type) || [];
                            docComparisons.set(doc.type, filterMismatchFields([...existingComparisons, ...doc.mismatches]));
                        }
                        if (doc.filename) docFilenames.set(doc.type, doc.filename);
                    });
                    if (entry.generalErrors?.length) {
                        generalValidationErrors = uniqueMessages([...generalValidationErrors, ...entry.generalErrors]);
                        fillErrors(ui.generalErrors, generalValidationErrors);
                        ui.general.hidden = !generalValidationErrors.length;
                    }
                });
                renderTabs();
                if (activeDocType && resolvedStatus.has(activeDocType)) {
                    const firstPending = types.find(t => totalCount(t) > 0 && !resolvedStatus.has(t));
                    if (firstPending) select(firstPending);
                } else {
                    renderFields();
                }
                return true;
            },
            addDocWaiter(type, fn) {
                if (resolvedDecisions.has(type)) {
                    fn(resolvedDecisions.get(type));
                    return;
                }
                if (!docWaiters.has(type)) docWaiters.set(type, []);
                docWaiters.get(type).push(fn);
            },
            addGeneralWaiter(fn) {
                generalWaiters.push(fn);
            },
            decide(isAccept, decidedDoc = activeDocType, proceedWithoutWaiting = false) {
                if (!decidedDoc || resolvedStatus.has(decidedDoc)) return;
                if (isAccept && hasPlateNumberMismatch(fieldsFor(decidedDoc))) return;
                resolvedStatus.set(decidedDoc, isAccept ? 'accepted' : 'cancelled');
                const outcome = makeDecision(isAccept, decidedDoc);
                if (proceedWithoutWaiting) outcome.proceedWithoutWaiting = true;
                resolvedDecisions.set(decidedDoc, outcome);
                resolveFor(decidedDoc, outcome);

                if (!isAccept) {
                    const currentMismatches = displayMismatchesFor(decidedDoc);
                    const currentErrors = errorsFor(decidedDoc);
                    const fname = docFilenames.get(decidedDoc) || session.context?.filenames?.[decidedDoc] || '';
                    const vItemId = session.context?.itemId || (entries[vehicleIndex]?.itemId) || 'global';
                    const vLabel = session.context?.vehicleLabel || (entries[vehicleIndex]?.vehicleLabel) || 'Vehicle';

                    recordCancelledUpload({
                        itemId: vItemId,
                        vehicleLabel: vLabel,
                        docType: decidedDoc,
                        filename: fname,
                        mismatches: currentMismatches,
                        errors: currentErrors,
                    });

                    const cancelEv = typeof CustomEvent === 'function'
                        ? new CustomEvent('registration:cancel-file', { detail: { docType: decidedDoc, vehicleIndex, itemId: vItemId } })
                        : null;
                    if (cancelEv) {
                        if (typeof document !== 'undefined' && typeof document.dispatchEvent === 'function') document.dispatchEvent(cancelEv);
                        if (typeof window !== 'undefined' && typeof window.dispatchEvent === 'function') window.dispatchEvent(cancelEv);
                    }
                }

                updateAllHistoryButtonVisibility();

                const remainingUnresolved = unresolvedTypes();
                if (remainingUnresolved.length > 0) {
                    activeDocType = remainingUnresolved[0];
                    renderTabs();
                    renderFields();
                } else {
                    renderTabs();
                    renderFields();
                    if (!hasPendingMismatchChecks()) closeDialog();
                }
            },
            pendingChanged() {
                if (!ui?.dialog?.open) return;
                if (unresolvedTypes().length || generalValidationErrors.length || hasPendingMismatchChecks()) {
                    renderTabs();
                    renderFields();
                    return;
                }
                closeDialog();
            },
            finish() {
                session.isReviewActive = false;
                types.forEach(type => {
                    if (!resolvedStatus.has(type) && totalCount(type) > 0) {
                        resolvedStatus.set(type, 'cancelled');
                        const outcome = makeDecision(false, type);
                        resolvedDecisions.set(type, outcome);
                        resolveFor(type, outcome);

                        const currentMismatches = displayMismatchesFor(type);
                        const currentErrors = errorsFor(type);
                        const fname = docFilenames.get(type) || session.context?.filenames?.[type] || '';
                        const vItemId = session.context?.itemId || (entries[vehicleIndex]?.itemId) || 'global';
                        const vLabel = session.context?.vehicleLabel || (entries[vehicleIndex]?.vehicleLabel) || 'Vehicle';
                        recordCancelledUpload({
                            itemId: vItemId,
                            vehicleLabel: vLabel,
                            docType: type,
                            filename: fname,
                            mismatches: currentMismatches,
                            errors: currentErrors,
                        });
                    }
                });
                updateAllHistoryButtonVisibility();
                while (generalWaiters.length) {
                    const fn = generalWaiters.shift();
                    fn(makeDecision(false, activeDocType || types[0]));
                }
            },
        };

        activeUnifiedSession = session;
        return session;
    }

    function open(entryOrArray) {
        if (!initialize()) return false;
        if (!ui.dialog.open && activeUnifiedSession) finishDialog();
        const normalized = normalizeEntries(entryOrArray);
        if (!normalized.length) return false;

        if (activeUnifiedSession && ui.dialog.open) {
            activeUnifiedSession.addErrors(normalized);
            return true;
        }

        if (ui.dialog.open && dialogMode === 'validation' && normalized.length === 1 && sameVehicle(entries[vehicleIndex], normalized[0])) {
            mergeValidationEntry(entries[vehicleIndex], normalized[0]);
            refreshValidationVehicle();
            return true;
        }

        normalized.forEach(entry => knownDocumentStates(entry).forEach((completed, type) => {
            const doc = entry.documents.find(doc => doc.type === type);
            if (doc && !doc.errors.length && (!completed.filename || doc.filename === completed.filename)) doc.state = completed.state;
        }));
        entries = normalized;
        setMode('validation');
        vehicleIndex = 0;
        if (ui.picker) ui.picker.hidden = entries.length < 2;
        if (ui.vehicle && entries.length > 1) {
            ui.vehicle.replaceChildren();
            entries.forEach((entry, index) => {
                const option = document.createElement('option');
                option.value = String(index);
                option.textContent = entry.vehicleLabel;
                ui.vehicle.appendChild(option);
            });
        }
        renderVehicle();

        if (!ui.dialog.open) {
            previousFocus = document.activeElement;
            ui.dialog.showModal();
        }
        const firstTab = ui.tabs.querySelector('[aria-selected="true"]');
        (firstTab || ui.dialog.querySelector('[data-registration-validation-close]'))?.focus?.();
        return true;
    }

    function startMismatchSession(fields, seen) {
        const session = ensureUnifiedSession();
        setMode('mismatch');
        session.append(fields);
        updateAllHistoryButtonVisibility();
        if (!ui.dialog.open) {
            previousFocus = document.activeElement;
            ui.dialog.showModal();
            (ui.mismatchCancel || ui.dialog).focus?.();
        }
        return session;
    }

    function waitForMismatchDecision(session, requestedTypes) {
        if (requestedTypes.length === 1 && session.resolvedDecisions.has(requestedTypes[0])) {
            return Promise.resolve(session.resolvedDecisions.get(requestedTypes[0]));
        }
        return new Promise(resolve => {
            if (requestedTypes.length === 1) {
                session.addDocWaiter(requestedTypes[0], resolve);
            } else {
                session.addGeneralWaiter(resolve);
            }
        });
    }

    async function drainQueuedMismatchRequests() {
        if (drainingQueuedMismatchRequests) return;
        drainingQueuedMismatchRequests = true;
        try {
            // Requests can arrive while a regular validation-details dialog is
            // visible. Once it closes, merge every waiting OR/CR request into
            // one mismatch session instead of opening a dialog per request.
            if (ui?.dialog?.open && !activeUnifiedSession) await waitForDialog();

            const waiting = queuedMismatchRequests.splice(0);
            if (!waiting.length) return;

            let session = activeUnifiedSession;
            waiting.forEach(request => {
                if (!session) {
                    session = startMismatchSession(request.fields, request.seen);
                } else {
                    session.append(request.fields);
                }
                if (request.context && session) {
                    session.context = { ...(session.context || {}), ...request.context };
                    if (request.context.filenames && typeof session.setFilename === 'function') {
                        Object.entries(request.context.filenames).forEach(([t, name]) => {
                            if (name) session.setFilename(t, name);
                        });
                    }
                    updateAllHistoryButtonVisibility();
                }
                waitForMismatchDecision(session, request.requestedTypes).then(request.resolve);
            });
        } catch (error) {
            const waiting = queuedMismatchRequests.splice(0);
            waiting.forEach(request => request.resolve(false));
        } finally {
            drainingQueuedMismatchRequests = false;
            if (queuedMismatchRequests.length) void drainQueuedMismatchRequests();
        }
    }

    function requestMismatchConfirmation(mismatches, context = {}) {
        const seen = new Set();
        const initialFields = filterMismatchFields(mismatches, seen);
        if (!initialFields.length) return Promise.resolve(false);

        const requestedTypes = [...new Set(initialFields.map(item => {
            if (item.document_type && types.includes(item.document_type)) return item.document_type;
            return types[0];
        }))];

        if (!initialize()) return Promise.resolve(false);
        if (!ui.dialog.open && activeUnifiedSession) finishDialog();

        function applyContext(session) {
            if (!session || !context) return;
            session.context = { ...(session.context || {}), ...context };
            if (context.filenames && typeof session.setFilename === 'function') {
                Object.entries(context.filenames).forEach(([t, name]) => {
                    if (name) session.setFilename(t, name);
                });
            }
            knownDocumentStates(session.context).forEach((completed, type) => session.setDocumentState(type, completed.state, completed.filename, true));
            updateAllHistoryButtonVisibility();
        }

        if (activeUnifiedSession) {
            applyContext(activeUnifiedSession);
            activeUnifiedSession.append(initialFields);
            return waitForMismatchDecision(activeUnifiedSession, requestedTypes);
        }

        // A regular validation dialog may already be open for the same
        // vehicle while its sibling OR/CR check is still running. Convert
        // that dialog into the unified mismatch review and carry its current
        // validation errors forward so the arriving tab/count updates in
        // place instead of waiting for the user to close and reopen it.
        if (ui.dialog.open) {
            const activeEntry = entries[vehicleIndex];
            const sameVehicle = activeEntry && (
                (context.itemId && activeEntry.itemId && String(context.itemId) === String(activeEntry.itemId))
                || (!activeEntry.itemId && context.vehicleLabel && activeEntry.vehicleLabel === context.vehicleLabel)
            );
            if (sameVehicle) {
                const existingErrors = activeEntry;
                const session = startMismatchSession(initialFields, seen);
                applyContext(session);
                session.addErrors([existingErrors]);
                return waitForMismatchDecision(session, requestedTypes);
            }
        }

        // Start immediately when no dialog is active. This closes the small
        // microtask race where two completed uploads could each queue their
        // own modal before the first session was created.
        if (!ui.dialog.open) {
            const session = startMismatchSession(initialFields, seen);
            applyContext(session);
            return waitForMismatchDecision(session, requestedTypes);
        }

        return new Promise(resolve => {
            queuedMismatchRequests.push({ fields: initialFields, seen, requestedTypes, resolve, context });
            void drainQueuedMismatchRequests();
        });
    }

    function appendMismatches(mismatches) {
        if (activeUnifiedSession && ui?.dialog.open) {
            return activeUnifiedSession.append(mismatches);
        }
        return false;
    }

    function isMismatchModalOpen() {
        return Boolean(activeUnifiedSession && ui?.dialog.open);
    }

    function recordCancelledUpload(record) {
        if (!record) return;
        purgeLegacyBrowserStorage();
        const key = String(record.itemId || 'global');
        if (!cancelledUploadHistory.has(key)) {
            cancelledUploadHistory.set(key, []);
        }
        const historyList = cancelledUploadHistory.get(key);
        const now = record.timestamp instanceof Date ? record.timestamp : new Date();
        const isDuplicate = historyList.some(item =>
            item.docType === record.docType &&
            item.filename === (record.filename || '') &&
            Math.abs(new Date(item.timestamp).getTime() - now.getTime()) < 1500
        );
        if (isDuplicate) return;

        const newEntry = {
            id: 'cancelled-' + Date.now() + '-' + Math.random().toString(36).substr(2, 5),
            subjectType: record.subjectType || historyContext.subjectType || null,
            rfpId: record.rfpId != null ? String(record.rfpId) : (historyContext.rfpId ? String(historyContext.rfpId) : null),
            itemId: key,
            vehicleLabel: record.vehicleLabel || 'Vehicle',
            docType: record.docType || 'official_receipt',
            filename: record.filename || '',
            mismatches: Array.isArray(record.mismatches) ? [...record.mismatches] : [],
            errors: Array.isArray(record.errors) ? [...record.errors] : [],
            actorName: record.actorName || null,
            timestamp: now,
            pendingSync: typeof fetch === 'function',
        };
        historyList.unshift(newEntry);

        if (key !== 'global') {
            if (!cancelledUploadHistory.has('global')) {
                cancelledUploadHistory.set('global', []);
            }
            cancelledUploadHistory.get('global').unshift(newEntry);
        }

        updateAllHistoryButtonVisibility();

        // Persist strictly to database (never browser storage)
        syncCancelledUploadToDatabase(newEntry);

        dispatchCancelledHistoryUpdated({ itemId: key, docType: record.docType });
    }

    function getCancelledHistory(itemId) {
        if (!itemId || itemId === 'global') {
            const all = [];
            for (const [k, list] of cancelledUploadHistory.entries()) {
                if (k !== 'global' && Array.isArray(list)) all.push(...list);
            }
            if (cancelledUploadHistory.has('global') && Array.isArray(cancelledUploadHistory.get('global'))) {
                cancelledUploadHistory.get('global').forEach(gItem => {
                    if (!all.some(item => item.id === gItem.id)) all.push(gItem);
                });
            }
            return all.sort((a, b) => new Date(b.timestamp) - new Date(a.timestamp));
        }
        const specific = cancelledUploadHistory.get(String(itemId));
        if (specific && specific.length) return specific;
        if (cancelledUploadHistory.has('global')) {
            const matched = cancelledUploadHistory.get('global').filter(item => String(item.itemId) === String(itemId));
            if (matched.length) return matched;
        }
        return [];
    }

    function hasCancelledHistory(itemId) {
        return getCancelledHistory(itemId).length > 0;
    }

    function clearCancelledHistory(itemId, docType = null) {
        purgeLegacyBrowserStorage();
        if (!itemId && !docType) {
            cancelledUploadHistory.clear();
        } else if (Array.isArray(itemId)) {
            itemId.forEach(id => cancelledUploadHistory.delete(String(id)));
            rebuildGlobalHistoryIndex();
        } else if (itemId && docType) {
            const key = String(itemId);
            if (cancelledUploadHistory.has(key)) {
                const remaining = cancelledUploadHistory.get(key).filter(item => item.docType !== docType);
                if (remaining.length) {
                    cancelledUploadHistory.set(key, remaining);
                } else {
                    cancelledUploadHistory.delete(key);
                }
            }
            if (cancelledUploadHistory.has('global')) {
                const filtered = cancelledUploadHistory.get('global').filter(item => !(String(item.itemId) === key && item.docType === docType));
                if (filtered.length) {
                    cancelledUploadHistory.set('global', filtered);
                } else {
                    cancelledUploadHistory.delete('global');
                }
            }
        } else if (itemId) {
            cancelledUploadHistory.delete(String(itemId));
            if (cancelledUploadHistory.has('global')) {
                const filtered = cancelledUploadHistory.get('global').filter(item => String(item.itemId) !== String(itemId));
                if (filtered.length) {
                    cancelledUploadHistory.set('global', filtered);
                } else {
                    cancelledUploadHistory.delete('global');
                }
            }
        }
        updateAllHistoryButtonVisibility();
        dispatchCancelledHistoryUpdated({ itemId, docType });
    }

    async function deleteCancelledHistory(options = {}) {
        const targetItemId = options.itemId && options.itemId !== 'global' ? String(options.itemId) : null;
        const targetRfpId = options.rfpId || (!targetItemId ? historyContext.rfpId : null);
        const targetSubjectType = options.subjectType || historyContext.subjectType || null;
        const targetDocType = options.docType || null;
        const targetItemIds = !targetItemId && Array.isArray(options.itemIds) && options.itemIds.length
            ? options.itemIds.map(String)
            : (!targetItemId && historyContext.itemIds.length ? historyContext.itemIds : []);

        if (typeof fetch !== 'function') {
            if (targetItemId) {
                clearCancelledHistory(targetItemId, targetDocType);
            } else {
                clearCancelledHistory();
            }
            return { ok: true, deleted: 0 };
        }

        const token = getCsrfToken();
        const payload = {};
        if (targetItemId) payload.item_id = targetItemId;
        if (!targetItemId && targetRfpId) payload.rfp_id = Number(targetRfpId);
        if (!targetItemId && targetItemIds.length) payload.item_ids = targetItemIds;
        if (!targetItemId && !targetRfpId && !targetItemIds.length) payload.clear_all = true;
        if (targetSubjectType) payload.subject_type = targetSubjectType;
        if (targetDocType) payload.doc_type = targetDocType;

        try {
            const res = await fetch(historyContext.clearUrl || '/registration/cancelled-history', {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify(payload),
            });
            let data = null;
            try {
                data = typeof res.json === 'function' ? await res.json() : null;
            } catch (_) {}

            if (!res.ok) {
                return {
                    ok: false,
                    message: data?.message || 'Cancelled upload history could not be cleared.',
                };
            }

            if (targetItemId) {
                clearCancelledHistory(targetItemId, targetDocType);
            } else if (Array.isArray(data?.cleared_item_ids) && data.cleared_item_ids.length) {
                clearCancelledHistory(data.cleared_item_ids);
            } else {
                clearCancelledHistory();
            }

            return {
                ok: true,
                deleted: Number(data?.deleted || 0),
                message: data?.message || 'Cancelled upload history cleared.',
            };
        } catch (error) {
            return {
                ok: false,
                message: 'A network error prevented clearing the cancelled upload history.',
            };
        }
    }

    async function promptAndClearCancelledHistory(itemId = null, customLabel = '') {
        if (clearInProgress) return false;
        const targetItemId = itemId && itemId !== 'global' ? String(itemId) : null;
        const records = targetItemId ? getCancelledHistory(targetItemId) : getCancelledHistory();
        const label = customLabel || (targetItemId ? (records[0]?.vehicleLabel || `Vehicle #${targetItemId}`) : 'all vehicles in this request');

        const confirmMessage = `Permanently clear the cancelled upload history for ${label} from the database? This action cannot be undone.`;
        let confirmed = false;
        if (typeof window !== 'undefined' && typeof window.GLSDialog?.confirm === 'function') {
            confirmed = await window.GLSDialog.confirm(confirmMessage, {
                title: 'Clear cancelled upload history?',
                confirmText: 'Clear history',
                cancelText: 'Keep history',
                tone: 'danger',
            });
        } else if (typeof window !== 'undefined' && typeof window.confirm === 'function') {
            confirmed = window.confirm(confirmMessage);
        } else {
            confirmed = true;
        }
        if (!confirmed) return false;

        clearInProgress = true;
        const clearBtn = ui?.historyClear;
        const originalText = clearBtn ? clearBtn.textContent : '';
        if (clearBtn) {
            clearBtn.disabled = true;
            clearBtn.textContent = 'Clearing...';
        }

        try {
            const outcome = await deleteCancelledHistory({ itemId: targetItemId });
            if (!outcome.ok) {
                if (typeof window !== 'undefined' && typeof window.GLSDialog?.alert === 'function') {
                    await window.GLSDialog.alert(outcome.message, {
                        title: 'Could not clear history',
                        tone: 'danger',
                    });
                }
                return false;
            }

            if (ui?.dialog?.open && dialogMode === 'history') {
                if (hasCancelledHistory()) {
                    showCancelledHistory();
                } else {
                    closeDialog();
                }
            }
            return true;
        } finally {
            clearInProgress = false;
            if (clearBtn) {
                clearBtn.disabled = false;
                clearBtn.textContent = originalText || 'Clear cancelled history';
            }
        }
    }

    function showCancelledHistory(itemId) {
        if (!initialize()) return false;
        const requestedSpecific = Boolean(itemId && itemId !== 'global');
        let allRecords = requestedSpecific ? getCancelledHistory(itemId) : getCancelledHistory();
        if (!allRecords || !allRecords.length) {
            if (requestedSpecific) return false;
            allRecords = getCancelledHistory();
        }
        if (!allRecords || !allRecords.length) return false;

        setMode('history');

        // Group records by vehicle itemId when opened globally across multiple vehicles
        const groupedByVehicle = [];
        const vehicleMap = new Map();
        allRecords.forEach(rec => {
            const vKey = String(rec.itemId || 'global');
            if (!vehicleMap.has(vKey)) {
                const group = { itemId: vKey, vehicleLabel: rec.vehicleLabel || 'Vehicle', records: [] };
                vehicleMap.set(vKey, group);
                groupedByVehicle.push(group);
            }
            vehicleMap.get(vKey).records.push(rec);
        });

        let selectedGroupIndex = 0;
        const useVehiclePicker = !requestedSpecific && groupedByVehicle.length > 1 && Boolean(ui.picker && ui.vehicle);

        if (useVehiclePicker) {
            ui.picker.hidden = false;
            ui.vehicle.replaceChildren();
            groupedByVehicle.forEach((group, idx) => {
                const opt = document.createElement('option');
                opt.value = String(idx);
                opt.textContent = group.vehicleLabel;
                ui.vehicle.appendChild(opt);
            });
            ui.vehicle.value = '0';
        } else if (ui.picker) {
            ui.picker.hidden = true;
        }

        // Only two switches: OR and CR
        const historyDocTypes = ['official_receipt', 'certificate_of_registration'];
        let activeHistoryDocType = 'official_receipt';

        function currentVehicleList() {
            return groupedByVehicle[selectedGroupIndex]?.records || allRecords;
        }

        function syncActiveVehicleHeader() {
            const currentGroup = groupedByVehicle[selectedGroupIndex];
            const list = currentVehicleList();
            activeHistoryTargetItemId = currentGroup && currentGroup.itemId !== 'global'
                ? currentGroup.itemId
                : (requestedSpecific ? String(itemId) : null);

            activeHistoryDocType = historyDocTypes.find(type => list.some(item => item.docType === type)) || 'official_receipt';

            if (ui.vehicleLabel) {
                ui.vehicleLabel.textContent = currentGroup?.vehicleLabel || list[0]?.vehicleLabel || 'Vehicle';
                ui.vehicleLabel.hidden = useVehiclePicker;
            }
            if (ui.filename) {
                ui.filename.hidden = true;
            }
        }

        ui.dialog._onHistoryVehicleChange = val => {
            selectedGroupIndex = Number(val) || 0;
            syncActiveVehicleHeader();
            renderHistoryTabs();
            renderHistoryIssues(activeHistoryDocType);
        };

        function renderHistoryTabs() {
            const list = currentVehicleList();
            ui.tabs.replaceChildren();
            ui.tabs.hidden = false;

            historyDocTypes.forEach(type => {
                const docRecords = list.filter(item => item.docType === type);
                const totalIssues = docRecords.reduce((sum, rec) => sum + (rec.mismatches?.length || 0) + (rec.errors?.length || 0), 0);

                const tab = document.createElement('button');
                tab.type = 'button';
                tab.id = `rfp-history-tab-${type}`;
                tab.className = 'rfp-validation-tab';
                tab.dataset.documentType = type;
                tab.setAttribute('role', 'tab');
                const isSelected = type === activeHistoryDocType;
                tab.setAttribute('aria-selected', String(isSelected));
                tab.tabIndex = isSelected ? 0 : -1;

                const label = document.createElement('span');
                label.textContent = labels[type]?.short || 'Doc';

                const countSpan = document.createElement('span');
                countSpan.className = totalIssues > 0 ? 'rfp-validation-count rfp-count-cancelled' : 'rfp-validation-count';
                countSpan.textContent = totalIssues > 0 ? String(totalIssues) : '0';
                countSpan.setAttribute('aria-hidden', 'true');

                tab.appendChild(label);
                tab.appendChild(countSpan);

                tab.addEventListener('click', () => {
                    activeHistoryDocType = type;
                    renderHistoryTabs();
                    renderHistoryIssues(type);
                });
                ui.tabs.appendChild(tab);
            });
        }

        function appendSafeFileLine(row, filename) {
            if (!filename) return;
            const fileP = document.createElement('p');
            fileP.className = 'rfp-mismatch-filename';
            const labelSpan = document.createElement('span');
            labelSpan.textContent = 'File: ';
            const nameStrong = document.createElement('strong');
            nameStrong.textContent = String(filename);
            fileP.appendChild(labelSpan);
            fileP.appendChild(nameStrong);
            row.appendChild(fileP);
        }

        function renderHistoryIssues(type) {
            const list = currentVehicleList();
            ui.document.hidden = false;
            ui.document.setAttribute('aria-labelledby', `rfp-history-tab-${type}`);
            ui.title.textContent = labels[type]?.full || 'Registration Document';

            const docRecords = list.filter(item => item.docType === type);

            if (!docRecords.length) {
                if (ui.mismatchFields) {
                    ui.mismatchFields.replaceChildren();
                    ui.mismatchFields.hidden = true;
                }
                ui.errors.hidden = true;
                ui.empty.hidden = false;
                ui.empty.textContent = `No cancelled upload issues were recorded for ${labels[type]?.full || type}.`;
                return;
            }

            ui.empty.hidden = true;
            ui.errors.hidden = true;

            if (ui.mismatchFields) {
                ui.mismatchFields.replaceChildren();

                docRecords.forEach(rec => {
                    const ts = rec.timestamp instanceof Date ? rec.timestamp : (rec.timestamp ? new Date(rec.timestamp) : null);
                    const dateStr = ts && !Number.isNaN(ts.getTime())
                        ? ts.toLocaleDateString([], { year: 'numeric', month: 'short', day: 'numeric' })
                        : '';
                    const timeStr = ts && !Number.isNaN(ts.getTime())
                        ? ts.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
                        : '';
                    const timeFormatted = [dateStr, timeStr].filter(Boolean).join(' at ');

                    (rec.mismatches || []).forEach(mismatch => {
                        const row = document.createElement('div');
                        row.className = 'rfp-mismatch-field';

                        const header = document.createElement('div');
                        header.className = 'rfp-mismatch-field-header';

                        const heading = document.createElement('h3');
                        heading.textContent = mismatch.label || mismatch.field;

                        const timeSpan = document.createElement('span');
                        timeSpan.className = 'rfp-mismatch-time';
                        timeSpan.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><span>Uploaded &amp; occurred: ${timeFormatted || 'Recorded'}</span>`;

                        header.appendChild(heading);
                        header.appendChild(timeSpan);
                        row.appendChild(header);

                        [['System value', mismatch.current], [(labels[type]?.short || 'Document') + ' value', mismatch.proposed]].forEach(([title, value]) => {
                            const line = document.createElement('p');
                            const caption = document.createElement('span');
                            caption.textContent = title;
                            const content = document.createElement('strong');
                            content.textContent = String(value || 'Not provided');
                            line.appendChild(caption);
                            line.appendChild(content);
                            row.appendChild(line);
                        });

                        appendSafeFileLine(row, rec.filename);

                        ui.mismatchFields.appendChild(row);
                    });

                    (rec.errors || []).forEach(err => {
                        const row = document.createElement('div');
                        row.className = 'rfp-mismatch-field';

                        const header = document.createElement('div');
                        header.className = 'rfp-mismatch-field-header';

                        const heading = document.createElement('h3');
                        heading.textContent = 'Upload Error';

                        const timeSpan = document.createElement('span');
                        timeSpan.className = 'rfp-mismatch-time';
                        timeSpan.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><span>Uploaded &amp; occurred: ${timeFormatted || 'Recorded'}</span>`;

                        header.appendChild(heading);
                        header.appendChild(timeSpan);
                        row.appendChild(header);

                        const p = document.createElement('p');
                        const issueLabel = document.createElement('span');
                        issueLabel.setAttribute('style', 'color:#9f1239;font-weight:700;');
                        issueLabel.textContent = 'Issue: ';
                        const issueText = document.createElement('strong');
                        issueText.textContent = String(err);
                        p.appendChild(issueLabel);
                        p.appendChild(issueText);
                        row.appendChild(p);

                        appendSafeFileLine(row, rec.filename);

                        ui.mismatchFields.appendChild(row);
                    });

                    // Handle cancelled upload entries that had neither mismatches nor errors
                    if ((!rec.mismatches || !rec.mismatches.length) && (!rec.errors || !rec.errors.length)) {
                        const row = document.createElement('div');
                        row.className = 'rfp-mismatch-field';

                        const header = document.createElement('div');
                        header.className = 'rfp-mismatch-field-header';

                        const heading = document.createElement('h3');
                        heading.textContent = 'Cancelled Upload';

                        const timeSpan = document.createElement('span');
                        timeSpan.className = 'rfp-mismatch-time';
                        timeSpan.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><span>Uploaded &amp; occurred: ${timeFormatted || 'Recorded'}</span>`;

                        header.appendChild(heading);
                        header.appendChild(timeSpan);
                        row.appendChild(header);
                        appendSafeFileLine(row, rec.filename);

                        ui.mismatchFields.appendChild(row);
                    }
                });

                ui.mismatchFields.hidden = false;
            }
        }

        syncActiveVehicleHeader();
        renderHistoryTabs();
        renderHistoryIssues(activeHistoryDocType);

        if (!ui.dialog.open) {
            previousFocus = document.activeElement;
            ui.dialog.showModal();
        }
        ui.historyClose?.focus?.();
        return true;
    }

    window.GLSRegistrationValidation = {
        buildEntry,
        open,
        beginMismatchCheck,
        endMismatchCheck,
        reportDocumentState,
        requestMismatchConfirmation,
        appendMismatches,
        isMismatchModalOpen,
        recordCancelledUpload,
        getCancelledHistory,
        hasCancelledHistory,
        clearCancelledHistory,
        deleteCancelledHistory,
        promptAndClearCancelledHistory,
        fetchCancelledHistoryFromDatabase,
        showCancelledHistory,
    };
})();
