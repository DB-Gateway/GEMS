import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const script = readFileSync(new URL('../../public/js/admin-confirmation.js', import.meta.url), 'utf8');
const appScript = readFileSync(new URL('../../public/js/app.js', import.meta.url), 'utf8');
const draftScript = readFileSync(new URL('../../public/js/form-drafts.js', import.meta.url), 'utf8');
const accountsScript = readFileSync(new URL('../../public/js/accounts.js', import.meta.url), 'utf8');
const dialog = readFileSync(new URL('../../resources/views/admin/users/partials/password-confirmation.blade.php', import.meta.url), 'utf8');
const accountFields = `<div class="form-field"><input name="name" value="Dealer One" required></div>
    <div class="form-field"><input name="username" value="dealer_one" autocomplete="off" required></div>
    <select name="role" data-user-role><option value="dealer">Dealer</option><option value="admin">Admin</option></select>
    <div data-dealer-field><select name="dealer_id" data-user-dealer><option value="1">Branch One</option></select></div>`;
const form = (action = 'create-user', contents = accountFields, method = '') => `<form method="post" action="/admin/users${action === 'create-user' ? '' : '/7'}"
    data-admin-confirm="${action}" data-admin-confirm-name="Dealer One" data-admin-confirm-username="dealer_one"
    data-admin-confirm-title="Confirm this action" data-admin-confirm-label="Save" data-admin-confirm-loading="Saving...">
    <input type="hidden" name="_token" value="csrf-token"><input type="hidden" name="_account_context" value="edit:7">
    ${method ? `<input type="hidden" name="_method" value="${method}">` : ''}${contents}
    <button type="submit">Save</button><a class="button button-light" href="/admin/users">Cancel</a></form>`;
const jsonResponse = (status, result) => ({ ok: status >= 200 && status < 300, status, headers: new Map([['content-type', 'application/json']]), json: async () => result });
const success = () => jsonResponse(200, { success: true, redirect: '/admin/users' });
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

async function page({ html = form(), respond = success, saved = {} } = {}) {
    const dom = new JSDOM(`<script id="formDraftConfig" type="application/json">{"scope":"admin-1","completed":[]}</script>${html}${dialog}`, {
        url: 'http://localhost/admin/users/create', runScripts: 'outside-only',
    });
    await new Promise((resolve) => dom.window.addEventListener('load', resolve, { once: true }));
    for (const [key, value] of Object.entries(saved)) dom.window.sessionStorage.setItem(key, value);
    dom.calls = [];
    dom.redirects = [];
    dom.window.HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    dom.window.HTMLDialogElement.prototype.close = function () {
        this.removeAttribute('open');
        this.dispatchEvent(new dom.window.Event('close'));
    };
    dom.window.fetch = async (url, options) => {
        dom.calls.push({ url, ...options, body: Object.fromEntries(options.body.entries()) });
        return respond(dom.calls.length, options);
    };
    const proxy = new Proxy(dom.window, {
        get(target, key) {
            if (key === 'addEventListener') return target.addEventListener.bind(target);
            if (key === 'location') return { href: target.location.href, origin: target.location.origin, assign: (url) => dom.redirects.push(url) };
            return Reflect.get(target, key);
        },
    });
    dom.window.eval(appScript);
    new dom.window.Function('window', script)(proxy);
    dom.window.eval(accountsScript);
    dom.window.eval(draftScript);
    dom.window.document.dispatchEvent(new dom.window.Event('DOMContentLoaded'));
    dom.find = (selector) => dom.window.document.querySelector(selector);
    dom.action = () => dom.find('[data-admin-confirm]');
    dom.open = () => dom.action().requestSubmit(dom.action().querySelector('[type="submit"]'));
    dom.authorize = (value) => {
        const field = dom.find('#admin-confirm-password');
        field.value = value;
        field.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
        dom.find('[data-admin-confirm-dialog-form]').requestSubmit(dom.find('[data-admin-confirm-submit]'));
    };
    return dom;
}

test('cancel and Escape clear the administrator password and do not submit or lock the account form', async () => {
    const dom = await page();
    dom.open();
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, true);
    assert.match(dom.find('[data-admin-confirm-description]').textContent, /Dealer One \(dealer_one\)/);
    dom.find('#admin-confirm-password').value = 'unused-secret';
    dom.find('[data-admin-confirm-cancel]').click();
    assert.equal(dom.calls.length, 0);
    assert.equal(dom.find('#admin-confirm-password').value, '');
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, false);
    assert.equal(dom.action().querySelector('[type="submit"]').disabled, false);
    assert.notEqual(dom.action().dataset.submitting, 'true');
    dom.open();
    assert.equal(dom.find('#admin-confirm-password').value, '');
    dom.find('#admin-confirm-password').value = 'escape-secret';
    dom.find('[data-admin-confirm-dialog]').dispatchEvent(new dom.window.Event('cancel', { cancelable: true }));
    assert.equal(dom.find('#admin-confirm-password').value, '');
    assert.equal(dom.calls.length, 0);
    dom.window.close();
});

test('an incorrect administrator password keeps the action pending, clears credentials, and accepts a fresh retry', async () => {
    const dom = await page({ respond: (number) => number === 1
        ? jsonResponse(422, { errors: { admin_password: ['The password is incorrect.'] } }) : success() });
    dom.open();
    dom.authorize('wrong-secret');
    await settle();
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, true);
    assert.equal(dom.find('#admin-confirm-password').value, '');
    assert.equal(dom.find('#admin-confirm-password').getAttribute('aria-invalid'), 'true');
    assert.equal(dom.find('[data-admin-confirm-submit]').disabled, false);
    assert.match(dom.find('[data-admin-confirm-error]').textContent, /incorrect/);
    assert.equal(dom.find('[name="username"]').value, 'dealer_one');
    assert.equal(dom.calls[0].body.admin_password, 'wrong-secret');
    assert.equal(dom.action().querySelector('[name="admin_password"]'), null);
    assert.doesNotMatch(JSON.stringify(Object.fromEntries(Object.entries(dom.window.sessionStorage))), /wrong-secret/);
    dom.authorize('correct-secret');
    await settle();
    assert.deepEqual(dom.redirects, ['http://localhost/admin/users']);
    assert.equal(dom.calls[1].body.admin_password, 'correct-secret');
    assert.equal(dom.find('#admin-confirm-password').value, '');
    dom.window.close();
});

test('create, edit and delete submit original values, CSRF, method override, and draft identity only after confirmation', async (context) => {
    for (const [action, method] of [['create-user', ''], ['edit-user', 'PUT'], ['delete-user', 'DELETE']]) {
        await context.test(action, async () => {
            const dom = await page({ html: form(action, action === 'delete-user' ? '' : accountFields, method) });
            if (action !== 'delete-user') {
                dom.find('[name="username"]').value = 'saved_username';
                dom.find('[name="username"]').dispatchEvent(new dom.window.Event('input', { bubbles: true }));
            }
            dom.open();
            assert.equal(dom.calls.length, 0);
            if (action === 'delete-user') assert.match(dom.find('[data-admin-confirm-description]').textContent, /history will be preserved/);
            dom.authorize(`secret-${action}`);
            assert.equal(dom.find('#admin-confirm-password').value, '');
            await settle();
            assert.equal(dom.calls.length, 1);
            assert.equal(dom.calls[0].method, 'POST');
            assert.equal(dom.calls[0].body._token, 'csrf-token');
            assert.equal(dom.calls[0].body._method, method || undefined);
            assert.equal(dom.calls[0].body.admin_password, `secret-${action}`);
            if (action !== 'delete-user') {
                assert.equal(dom.calls[0].body.username, 'saved_username');
                assert.equal(dom.calls[0].body._pms_draft_id, dom.action().querySelector('[name="_pms_draft_id"]').value);
            }
            assert.equal(dom.calls[0].headers.Accept, 'application/json');
            assert.equal(dom.calls[0].credentials, 'same-origin');
            assert.deepEqual(dom.redirects, ['http://localhost/admin/users']);
            assert.doesNotMatch(JSON.stringify(Object.fromEntries(Object.entries(dom.window.sessionStorage))), /secret-/);
            dom.window.close();
        });
    }
});

test('duplicate username errors preserve edits and focus the username instead of a stale account value', async () => {
    const dom = await page({ respond: () => jsonResponse(422, { errors: { username: ['This username is already assigned to an account.'] } }) });
    dom.find('[name="name"]').value = 'Edited Name';
    dom.find('[name="username"]').value = 'duplicate_username';
    dom.open();
    dom.authorize('administrator-secret');
    await settle();
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, false);
    assert.equal(dom.find('[name="name"]').value, 'Edited Name');
    assert.equal(dom.find('[name="username"]').value, 'duplicate_username');
    assert.equal(dom.find('[name="username"]').getAttribute('aria-invalid'), 'true');
    assert.equal(dom.window.document.activeElement, dom.find('[name="username"]'));
    assert.match(dom.find('[data-admin-form-error]').textContent, /already assigned/);
    assert.match(dom.find('[data-admin-field-error]').textContent, /already assigned/);
    assert.deepEqual(dom.redirects, []);
    dom.find('[name="username"]').value = 'unique_username';
    dom.open();
    assert.equal(dom.find('#admin-confirm-password').value, '');
    assert.equal(dom.action().querySelector('[type="submit"]').disabled, false);
    dom.window.close();
});

test('repeated submissions and cancellation cannot send or replace an in-flight action', async () => {
    let finish;
    const dom = await page({ respond: () => new Promise((resolve) => { finish = resolve; }) });
    dom.open();
    dom.authorize('single-request-secret');
    const submit = () => dom.find('[data-admin-confirm-dialog-form]').dispatchEvent(new dom.window.Event('submit', { cancelable: true, bubbles: true }));
    submit();
    dom.open();
    dom.find('[data-admin-confirm-cancel]').click();
    dom.find('[data-admin-confirm-dialog]').dispatchEvent(new dom.window.Event('cancel', { cancelable: true }));
    assert.equal(dom.calls.length, 1);
    assert.equal(dom.find('[data-admin-confirm-submit]').disabled, true);
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, true);
    finish(success());
    await settle();
    assert.deepEqual(dom.redirects, ['http://localhost/admin/users']);
    dom.window.close();
});

test('manual password changes submit both target password fields without remembering either credential', async () => {
    const fields = `<input name="password" type="password" value="new-user-secret" required>
        <input name="password_confirmation" type="password" value="new-user-secret" required>
        <input name="require_password_change" type="checkbox" value="1" checked>`;
    const dom = await page({ html: form('password-user', fields, 'PATCH') });
    dom.open();
    dom.authorize('admin-secret');
    await settle();
    assert.equal(dom.calls[0].body.password, 'new-user-secret');
    assert.equal(dom.calls[0].body.password_confirmation, 'new-user-secret');
    assert.equal(dom.calls[0].body.admin_password, 'admin-secret');
    assert.equal(dom.calls[0].body.require_password_change, '1');
    assert.doesNotMatch(JSON.stringify(Object.fromEntries(Object.entries(dom.window.sessionStorage))), /secret/);
    assert.equal(dom.find('#admin-confirm-password').value, '');
    dom.window.close();
});

test('preset password reset requires confirmation and leaves preset selection to the server', async () => {
    const html = form('preset-password-user', '', 'PATCH')
        .replace('action="/admin/users/7"', 'action="/admin/users/7/password/preset"')
        .replace('data-admin-confirm="preset-password-user"', 'data-admin-confirm="preset-password-user" data-admin-confirm-description="Reset to the saved role preset and require a new password at sign-in." data-no-draft');
    const dom = await page({ html });
    dom.open();
    assert.equal(dom.calls.length, 0);
    assert.match(dom.find('[data-admin-confirm-dialog] [data-admin-confirm-description]').textContent, /saved role preset/);
    dom.authorize('admin-secret');
    await settle();
    assert.equal(dom.calls.length, 1);
    assert.equal(dom.calls[0].url, 'http://localhost/admin/users/7/password/preset');
    assert.equal(dom.calls[0].body._method, 'PATCH');
    assert.equal(dom.calls[0].body._token, 'csrf-token');
    assert.equal(dom.calls[0].body.admin_password, 'admin-secret');
    for (const name of ['password', 'password_confirmation', 'role', 'require_password_change', '_pms_draft_id']) {
        assert.equal(dom.calls[0].body[name], undefined);
    }
    assert.equal(dom.find('#admin-confirm-password').value, '');
    assert.doesNotMatch(JSON.stringify(Object.fromEntries(Object.entries(dom.window.sessionStorage))), /admin-secret/);
    dom.window.close();
});

test('dynamic forms and existing current_password workflows use the same modal without leaking to admin_password', async () => {
    const dom = await page({ html: '' });
    dom.window.document.body.insertAdjacentHTML('afterbegin', form('remove-attachment', '', 'DELETE').replace('data-admin-confirm="remove-attachment"', 'data-admin-confirm="remove-attachment" data-admin-confirm-password-field="current_password" data-admin-confirm-description="Remove this attachment."'));
    dom.open();
    assert.equal(dom.find('[data-admin-confirm-dialog] [data-admin-confirm-description]').textContent, 'Remove this attachment.');
    dom.authorize('current-secret');
    await settle();
    assert.equal(dom.calls[0].body.current_password, 'current-secret');
    assert.equal(dom.calls[0].body.admin_password, undefined);
    assert.deepEqual(dom.redirects, ['http://localhost/admin/users']);
    dom.window.close();
});

test('the initiating submit button value is preserved for actions with multiple submit choices', async () => {
    const dom = await page({ html: form().replace('<button type="submit">Save</button>', '<button type="submit" name="mode" value="create">Save</button>') });
    dom.open();
    dom.authorize('choice-secret');
    await settle();
    assert.equal(dom.calls[0].body.mode, 'create');
    assert.equal(dom.calls.length, 1);
    dom.window.close();
});

test('page navigation clears revealed confirmation passwords and returning from browser cache requires a fresh action', async () => {
    const dom = await page();
    dom.open();
    const password = dom.find('#admin-confirm-password');
    password.value = 'discard-on-navigation';
    password.type = 'text';
    dom.window.dispatchEvent(new dom.window.PageTransitionEvent('pagehide'));
    assert.equal(password.value, '');
    assert.equal(password.type, 'password');
    dom.window.dispatchEvent(new dom.window.PageTransitionEvent('pageshow', { persisted: true }));
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, false);
    dom.open();
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, true);
    assert.equal(password.value, '');
    assert.equal(dom.calls.length, 0);
    dom.window.close();
});

test('regular HTML redirects finish the action and network failures permit a fresh password retry', async () => {
    const dom = await page({ respond: (number) => {
        if (number === 1) throw new Error('Connection failed');
        return { ok: true, status: 200, redirected: true, url: 'http://localhost/admin/users', headers: new Map([['content-type', 'text/html']]) };
    } });
    dom.open();
    dom.authorize('failed-secret');
    await settle();
    assert.match(dom.find('[data-admin-confirm-error]').textContent, /Connection failed/);
    assert.equal(dom.find('#admin-confirm-password').value, '');
    assert.equal(dom.find('[data-admin-confirm-dialog]').open, true);
    dom.authorize('retry-secret');
    await settle();
    assert.deepEqual(dom.redirects, ['http://localhost/admin/users']);
    dom.window.close();
});

test('only a successful save acknowledges the submitted draft and clears it before page navigation', async () => {
    const dom = await page({ respond: (number) => number === 1
        ? jsonResponse(422, { errors: { admin_password: ['The password is incorrect.'] } }) : success() });
    const completed = [];
    dom.action().addEventListener('pms:draft-completed', (event) => completed.push(event.detail.draftId));
    dom.find('[name="username"]').value = 'new_username';
    dom.find('[name="username"]').dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    const draftId = dom.action().querySelector('[name="_pms_draft_id"]').value;
    dom.open();
    dom.authorize('wrong');
    await settle();
    assert.deepEqual(completed, []);
    dom.authorize('correct');
    await settle();
    assert.deepEqual(completed, [draftId]);
    dom.window.dispatchEvent(new dom.window.PageTransitionEvent('pagehide'));
    const storage = Object.fromEntries(Object.entries(dom.window.sessionStorage));
    assert.ok(JSON.parse(storage['pms:drafts:v1:admin-1:completed']).includes(draftId));
    assert.equal(Object.keys(storage).filter((key) => !key.endsWith(':completed')).length, 0);
    dom.window.close();
});

test('restored account drafts are visible and can be replaced with the actual saved model values', async () => {
    const contents = `${accountFields}<div data-account-draft-notice hidden><button type="button" data-account-discard-draft>Use saved information</button></div>`;
    const savedValues = { name: 'Saved Name', username: 'saved_username', role: 'admin', dealer_id: null };
    const html = form('edit-user', contents, 'PUT').replace('data-admin-confirm="edit-user"', `data-admin-confirm="edit-user" data-draft-version="version-1" data-account-saved-values='${JSON.stringify(savedValues)}'`);
    const first = await page({ html });
    first.find('[name="username"]').value = 'unfinished_username';
    first.find('[name="username"]').dispatchEvent(new first.window.Event('input', { bubbles: true }));
    const saved = Object.fromEntries(Object.entries(first.window.sessionStorage));
    first.window.close();
    const restored = await page({ html, saved });
    assert.equal(restored.find('[name="username"]').value, 'unfinished_username');
    assert.equal(restored.find('[data-account-draft-notice]').hidden, false);
    restored.find('[data-account-discard-draft]').click();
    await settle();
    assert.equal(restored.find('[name="username"]').value, 'saved_username');
    assert.equal(restored.find('[name="name"]').value, 'Saved Name');
    assert.equal(restored.find('[data-user-role]').value, 'admin');
    assert.equal(restored.find('[data-user-dealer]').required, false);
    assert.equal(restored.find('[data-dealer-field]').hidden, true);
    assert.equal(restored.find('[data-account-draft-notice]').hidden, true);
    restored.window.dispatchEvent(new restored.window.PageTransitionEvent('pagehide'));
    assert.equal(Object.keys(restored.window.sessionStorage).filter((key) => !key.endsWith(':completed')).length, 0);
    restored.window.close();
});

test('HTML validation and login redirects preserve drafts while an acknowledged HTML save can complete them', async (context) => {
    for (const type of ['validation', 'login', 'confirmed']) {
        await context.test(type, async () => {
            const dom = await page({ respond: (_, options) => ({
                ok: true, status: 200, redirected: true,
                url: `http://localhost/${type === 'login' ? 'login' : 'admin/users'}`,
                headers: new Map([['content-type', 'text/html']]),
                text: async () => type === 'validation' ? '<div class="alert alert-error">The username is already taken.</div>'
                    : `<script id="formDraftConfig" type="application/json">${JSON.stringify({ completed: [options.body.get('_pms_draft_id')] })}</script>`,
            }) });
            const completed = [];
            dom.action().addEventListener('pms:draft-completed', (event) => completed.push(event.detail.draftId));
            dom.open();
            dom.authorize('html-secret');
            await settle();
            assert.equal(completed.length, type === 'confirmed' ? 1 : 0);
            if (type === 'validation') {
                assert.match(dom.find('[data-admin-confirm-error]').textContent, /already taken/);
                assert.deepEqual(dom.redirects, []);
                assert.equal(dom.find('[data-admin-confirm-dialog]').open, true);
            } else assert.equal(dom.redirects.length, 1);
            assert.equal(dom.find('#admin-confirm-password').value, '');
            dom.window.close();
        });
    }
});
