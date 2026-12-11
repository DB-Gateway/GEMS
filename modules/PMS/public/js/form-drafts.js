/* Shared, per-account/per-tab drafts. Never persist credentials or upload contents. */
document.addEventListener('DOMContentLoaded', () => {
    const configElement = document.getElementById('formDraftConfig');
    if (!configElement) return;
    const config = JSON.parse(configElement.textContent);
    const prefix = `pms:drafts:v1:${config.scope}:`;
    const completedKey = `${prefix}completed`;
    const states = new Map();
    const repeaters = ['representative', 'in-house-personnel', 'in-house-equipment'];
    let restoring = false;
    let storage;
    // A cached edit page can contain account information from before a save.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && document.querySelector('form[data-draft-version]')) window.location.reload();
    });
    try {
        storage = window.sessionStorage;
        storage.setItem(`${prefix}probe`, '1');
        storage.removeItem(`${prefix}probe`);
    } catch (_) {
        // The forms remain usable when browser storage is disabled.
        return;
    }

    const read = (key, fallback = null) => {
        try { return JSON.parse(storage.getItem(key)) ?? fallback; } catch (_) { return fallback; }
    };
    const completed = () => new Set(read(completedKey, []));
    try {
        storage.setItem(completedKey, JSON.stringify([...new Set([...completed(), ...config.completed])].slice(-200)));
        const done = completed();
        for (const key of Object.keys(storage)) {
            if (key.startsWith(prefix) && key !== completedKey && done.has(read(key)?.id)) storage.removeItem(key);
        }
    } catch (_) { /* A full storage area must not prevent form use. */ }

    const controls = (form) => Array.from(form.elements).filter((field) =>
        /^(INPUT|SELECT|TEXTAREA)$/.test(field.tagName)
        && field.name && !field.disabled && !field.readOnly
        && !/^(hidden|password|file|submit|reset|button|image)$/i.test(field.type)
        && !/password|token|secret|confirmation|^_/.test(field.name.toLowerCase())
        && !field.closest('[data-no-draft]')
    );
    const identity = (form) => {
        const action = form.getAttribute('action');
        if (!action || form.method.toLowerCase() !== 'post' || form.matches('[data-no-draft], [data-reset-form]')) return null;
        const url = new URL(action, window.location.href);
        const method = form.querySelector('[name="_method"]')?.value.toUpperCase() || 'POST';
        if (url.origin !== location.origin || method === 'DELETE' || !controls(form).length) return null;
        return prefix + JSON.stringify([url.pathname, url.search, method, form.id]);
    };
    const snapshot = (form) => {
        const fields = Object.create(null);
        for (const field of controls(form)) {
            const value = /^(checkbox|radio)$/.test(field.type) ? field.checked
                : field.multiple ? Array.from(field.selectedOptions, (option) => option.value) : field.value;
            (fields[field.name] ??= []).push({ type: field.type, value });
        }
        return fields;
    };
    const newId = () => window.crypto?.randomUUID?.() || `draft-${Date.now()}-${Math.random().toString(36).slice(2)}`;

    function restore(form, fields) {
        restoring = true;
        const focus = document.activeElement;
        try {
            // Use the existing add/remove handlers so row limits and controls stay correct.
            for (const kind of repeaters) {
                for (const group of form.querySelectorAll(`[data-${kind}-group]`)) {
                    const name = group.querySelector('input[name]')?.name;
                    const values = fields[name];
                    if (!Array.isArray(values)) continue;
                    const count = () => group.querySelectorAll(`[data-${kind}-row]`).length;
                    const target = Math.max(1, Math.min(values.length, 10));
                    for (let i = 0; count() < target && i < 10; i++) group.querySelector(`[data-add-${kind}]`)?.click();
                    for (let i = 0; count() > target && i < 10; i++) {
                        const buttons = group.querySelectorAll(`[data-remove-${kind}]`);
                        buttons[buttons.length - 1]?.click();
                    }
                }
            }
            const apply = () => {
                const indexes = Object.create(null);
                for (const field of controls(form)) {
                    const index = indexes[field.name] || 0;
                    indexes[field.name] = index + 1;
                    const entry = fields[field.name]?.[index];
                    if (!entry || entry.type !== field.type) continue;
                    if (/^(checkbox|radio)$/.test(field.type)) field.checked = entry.value === true;
                    else if (field.multiple && Array.isArray(entry.value)) {
                        for (const option of field.options) option.selected = entry.value.includes(option.value);
                    } else if (typeof entry.value === 'string') field.value = entry.value;
                }
            };
            apply();
            for (const field of controls(form)) field.dispatchEvent(new Event('change', { bubbles: true }));
            // Dependent controls can fill defaults; the user's typed values take precedence.
            apply();
            form.dispatchEvent(new Event('pms:draft-restored'));
        } finally {
            restoring = false;
            if (focus instanceof HTMLElement) focus.focus({ preventScroll: true });
        }
    }

    function initialize(form) {
        const key = identity(form);
        if (!key) return null;
        const previous = states.get(form);
        if (previous?.key === key) return previous;
        let draft = read(key);
        const version = form.getAttribute('data-draft-version');
        // Saved account changes take precedence over drafts based on older values.
        if (draft && version !== null && draft.version !== version) {
            try { storage.removeItem(key); } catch (_) { /* Form remains usable. */ }
            draft = null;
        }
        const baseline = snapshot(form);
        let token = form.querySelector('[name="_pms_draft_id"]');
        if (!token) {
            token = document.createElement('input');
            token.type = 'hidden';
            token.name = '_pms_draft_id';
            form.append(token);
        }
        const id = draft?.id && !completed().has(draft.id) ? draft.id : newId();
        token.value = id;
        const state = { key, id, token, baseline, version, dirty: false };
        states.set(form, state);
        if (draft?.id === id && draft.fields && typeof draft.fields === 'object') {
            restore(form, draft.fields);
            state.dirty = true;
        }
        return state;
    }

    function save(form, changed = false) {
        if (restoring) return;
        const state = initialize(form);
        if (!state) return;
        if (completed().has(state.id)) {
            if (!changed) return;
            state.id = newId();
            state.token.value = state.id;
        }
        state.dirty ||= changed;
        if (!state.dirty) return;
        try {
            storage.setItem(state.key, JSON.stringify({ id: state.id, version: state.version, fields: snapshot(form) }));
        } catch (_) { /* Storage full – form remains usable. */ }
    }

    for (const form of document.forms) initialize(form);
    document.addEventListener('pms:draft-completed', (event) => {
        const state = states.get(event.target);
        const draftId = event.detail?.draftId;
        if (!state || state.id !== draftId) return;
        state.dirty = false;
        try {
            storage.setItem(completedKey, JSON.stringify([...new Set([...completed(), draftId])].slice(-200)));
            storage.removeItem(state.key);
        } catch (_) { /* Successful saving must not depend on browser storage. */ }
    });
    document.addEventListener('pms:draft-context', (event) => {
        const state = initialize(event.target);
        const draft = state && read(state.key);
        if (draft?.fields && !completed().has(draft.id)) restore(event.target, draft.fields);
    }, true);
    for (const eventName of ['input', 'change']) {
        document.addEventListener(eventName, (event) => {
            const form = event.target.form;
            if (form && controls(form).includes(event.target)) save(form, true);
        });
    }
    // Save row additions/removals even when the remaining fields were not edited.
    document.addEventListener('click', (event) => {
        if (restoring) return;
        const button = event.target.closest('button');
        const form = button?.form;
        if (form && repeaters.some((kind) => button.matches(`[data-add-${kind}], [data-remove-${kind}]`))) {
            queueMicrotask(() => save(form, true));
        }
    }, true);
    document.addEventListener('submit', (event) => save(event.target), true);
    document.addEventListener('reset', (event) => {
        const state = states.get(event.target);
        if (!state || restoring) return;
        // Wait until other handlers have had a chance to cancel the reset.
        queueMicrotask(() => {
            if (event.defaultPrevented) return;
            storage.removeItem(state.key);
            state.dirty = false;
        });
    });
    window.addEventListener('pagehide', () => { for (const form of states.keys()) save(form); });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') for (const form of states.keys()) save(form);
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        for (const [form, state] of states) {
            if (state.version !== null || !completed().has(state.id)) continue;
            restore(form, state.baseline);
            state.dirty = false;
        }
    });
});
