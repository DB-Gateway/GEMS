import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const script = readFileSync(new URL('../../public/js/form-drafts.js', import.meta.url), 'utf8');
const appScript = readFileSync(new URL('../../public/js/app.js', import.meta.url), 'utf8');
const assignmentView = readFileSync(new URL('../../resources/views/requests/partials/assignment-panel.blade.php', import.meta.url), 'utf8');
const assignmentScript = Array.from(assignmentView.matchAll(/<script>([\s\S]*?)<\/script>/g)).map((match) => match[1]).join('\n');
const fields = `<input name="name"><textarea name="description"></textarea>
    <select name="priority"><option value="regular">Regular</option><option value="urgent">Urgent</option></select>
    <input type="checkbox" name="enabled" checked><input type="password" name="password">
    <input type="hidden" name="_token" value="fresh-csrf"><input type="hidden" name="submission_token" value="fresh-submission">
    <input type="file" name="attachments[]"><input name="locked" readonly value="server-value">`;
const form = (action = '/requests', contents = fields) => `<form method="post" action="${action}">${contents}</form>`;
const cache = (page) => Object.fromEntries(Object.entries(page.window.sessionStorage));
const drafts = (page) => Object.entries(cache(page)).filter(([key]) => !key.endsWith(':completed')).map(([, value]) => JSON.parse(value));

async function page({ html = form(), saved = {}, scope = 'dealer-1', completed = [], blocked = false, app = false, assignment = false, onReload = null } = {}) {
    const dom = new JSDOM(`<script id="formDraftConfig" type="application/json">${JSON.stringify({ scope, completed })}</script>${html}`, {
        url: 'http://localhost/requests/create', runScripts: 'outside-only',
    });
    await new Promise((resolve) => dom.window.addEventListener('load', resolve, { once: true }));
    for (const [key, value] of Object.entries(saved)) dom.window.sessionStorage.setItem(key, value);
    if (blocked) Object.defineProperty(dom.window, 'sessionStorage', { get() { throw new Error('Storage disabled'); } });
    if (app) dom.window.eval(appScript);
    if (assignment) dom.window.eval(assignmentScript);
    if (onReload) {
        const draftWindow = new Proxy(dom.window, {
            get(target, key) {
                if (key === 'addEventListener') return target.addEventListener.bind(target);
                return key === 'location' ? { href: target.location.href, reload: onReload } : Reflect.get(target, key);
            },
        });
        new dom.window.Function('window', script)(draftWindow);
    } else {
        dom.window.eval(script);
    }
    dom.window.document.dispatchEvent(new dom.window.Event('DOMContentLoaded'));
    dom.find = (selector) => dom.window.document.querySelector(selector);
    dom.edit = (selector, value, event = 'input') => {
        const field = dom.find(selector);
        if (field.type === 'checkbox') field.checked = value;
        else field.value = value;
        field.dispatchEvent(new dom.window.Event(event, { bubbles: true }));
    };
    return dom;
}

test('refresh restores typed text, newlines, selects and unchecked checkboxes without notices', async () => {
    const first = await page();
    first.edit('[name="name"]', 'Dealer Representative');
    first.edit('textarea', 'First line\nSecond line');
    first.edit('select', 'urgent', 'change');
    first.edit('[name="enabled"]', false, 'change');
    const second = await page({ saved: cache(first) });
    assert.equal(second.find('[name="name"]').value, 'Dealer Representative');
    assert.equal(second.find('textarea').value, 'First line\nSecond line');
    assert.equal(second.find('select').value, 'urgent');
    assert.equal(second.find('[name="enabled"]').checked, false);
    assert.equal(second.find('[role="status"]'), null);
    assert.equal(second.find('.form-draft-notice'), null);
});

test('passwords, file inputs, tokens and readonly fields are never stored', async () => {
    const first = await page();
    first.edit('[name="password"]', 'private');
    first.edit('[name="name"]', 'Draft');
    const data = drafts(first)[0].fields;
    for (const name of ['password', 'attachments[]', '_token', 'submission_token', 'locked']) assert.equal(data[name], undefined);
    const second = await page({ saved: cache(first) });
    assert.equal(second.find('[name="password"]').value, '');
    assert.equal(second.find('[name="_token"]').value, 'fresh-csrf');
});

test('drafts are isolated by account and request endpoint', async () => {
    const first = await page({ html: form('/requests/1/schedule') });
    first.edit('[name="name"]', 'Request one');
    const otherUser = await page({ html: form('/requests/1/schedule'), saved: cache(first), scope: 'dealer-2' });
    const otherRequest = await page({ html: form('/requests/2/schedule'), saved: cache(first) });
    assert.equal(otherUser.find('[name="name"]').value, '');
    assert.equal(otherRequest.find('[name="name"]').value, '');
});

test('cancelled submit or validation round-trip retains the draft', async () => {
    const first = await page();
    first.edit('[name="name"]', 'Unfinished');
    first.find('form').addEventListener('submit', (event) => event.preventDefault());
    first.find('form').dispatchEvent(new first.window.Event('submit', { bubbles: true, cancelable: true }));
    const second = await page({ saved: cache(first) });
    assert.equal(second.find('[name="name"]').value, 'Unfinished');
});

test('confirmed success clears only the submitted form and back navigation cannot resurrect it', async () => {
    const first = await page({ html: form('/requests/1') + form('/requests/2') });
    first.edit('form:first-of-type [name="name"]', 'First');
    first.edit('form:last-of-type [name="name"]', 'Second');
    const id = first.find('[name="_pms_draft_id"]').value;
    const savedPage = await page({ html: form('/requests/1') + form('/requests/2'), saved: cache(first), completed: [id] });
    assert.equal(savedPage.find('form:first-of-type [name="name"]').value, '');
    assert.equal(savedPage.find('form:last-of-type [name="name"]').value, 'Second');
    for (const key of Object.keys(first.window.sessionStorage)) first.window.sessionStorage.removeItem(key);
    for (const [key, value] of Object.entries(cache(savedPage))) first.window.sessionStorage.setItem(key, value);
    first.window.dispatchEvent(new first.window.PageTransitionEvent('pageshow', { persisted: true }));
    first.window.dispatchEvent(new first.window.PageTransitionEvent('pagehide'));
    assert.equal(first.find('[name="name"]').value, '');
    assert.equal(drafts(first).length, 1);
});

test('AJAX confirmation clears only its saved draft and navigation cannot recreate it', async () => {
    const dom = await page({ html: form('/admin/users') + form('/profile') });
    dom.edit('form:first-of-type [name="name"]', 'Created Account');
    dom.edit('form:last-of-type [name="name"]', 'Unfinished Profile');
    const target = dom.find('form');
    const draftId = target.querySelector('[name="_pms_draft_id"]').value;
    target.dispatchEvent(new dom.window.CustomEvent('pms:draft-completed', {
        bubbles: true, detail: { draftId: 'another-draft' },
    }));
    assert.equal(drafts(dom).length, 2);
    target.dispatchEvent(new dom.window.CustomEvent('pms:draft-completed', {
        bubbles: true, detail: { draftId },
    }));
    dom.window.dispatchEvent(new dom.window.PageTransitionEvent('pagehide'));
    assert.equal(drafts(dom).length, 1);
    const refreshed = await page({ html: form('/admin/users') + form('/profile'), saved: cache(dom) });
    assert.equal(refreshed.find('form:first-of-type [name="name"]').value, '');
    assert.equal(refreshed.find('form:last-of-type [name="name"]').value, 'Unfinished Profile');
});

test('cached request actions cannot reuse a previously entered administrator password', async () => {
    const dom = await page({ html: '<input id="adminPasswordInput" type="password">'
        + form('/requests/1', '<input type="hidden" name="current_password" data-admin-password-field>'), app: true });
    const modalPassword = dom.find('#adminPasswordInput');
    const actionPassword = dom.find('[data-admin-password-field]');
    for (const eventName of ['pagehide', 'pageshow']) {
        modalPassword.value = actionPassword.value = 'PreviouslyConfirmedPassword!';
        dom.window.dispatchEvent(new dom.window.PageTransitionEvent(eventName, { persisted: true }));
        assert.equal(modalPassword.value, '');
        assert.equal(actionPassword.value, '');
    }
});

const accountForm = (version, username = 'original_user') => `<form method="post" action="/admin/users/7"${version === null ? '' : ` data-draft-version="${version}"`}>
    <input type="hidden" name="_method" value="PUT"><input name="name" value="Original Name"><input name="username" value="${username}"></form>`;

test('account drafts preserve unfinished edits while the saved account version is unchanged', async () => {
    const first = await page({ html: accountForm('version-1') });
    first.edit('[name="username"]', 'unfinished_user');
    const second = await page({ html: accountForm('version-1'), saved: cache(first) });
    assert.equal(second.find('[name="username"]').value, 'unfinished_user');
});

test('an updated account uses its saved username instead of an older browser draft', async () => {
    const first = await page({ html: accountForm('version-1') });
    first.edit('[name="name"]', 'Unfinished Name');
    const second = await page({ html: accountForm('version-2', 'saved_user'), saved: cache(first) });
    assert.equal(second.find('[name="username"]').value, 'saved_user');
    assert.equal(second.find('[name="name"]').value, 'Original Name');
    second.window.dispatchEvent(new second.window.PageTransitionEvent('pagehide'));
    assert.equal(drafts(second).length, 0);
    second.edit('[name="name"]', 'New Unfinished Name');
    const third = await page({ html: accountForm('version-2', 'saved_user'), saved: cache(second) });
    assert.equal(third.find('[name="name"]').value, 'New Unfinished Name');
    assert.equal(third.find('[name="username"]').value, 'saved_user');
});

test('legacy account drafts cannot replace current saved account information', async () => {
    const first = await page({ html: accountForm(null) });
    first.edit('[name="username"]', 'outdated_user');
    const second = await page({ html: accountForm('current-version', 'saved_user'), saved: cache(first) });
    assert.equal(second.find('[name="username"]').value, 'saved_user');
    assert.equal(drafts(second).length, 0);
});

test('back navigation reloads a versioned account form to fetch its current information', async () => {
    let reloads = 0;
    const first = await page({ html: accountForm('version-1'), onReload: () => reloads++ });
    first.edit('[name="username"]', 'unfinished_user');
    first.window.dispatchEvent(new first.window.PageTransitionEvent('pageshow', { persisted: false }));
    assert.equal(reloads, 0);
    first.window.dispatchEvent(new first.window.PageTransitionEvent('pageshow', { persisted: true }));
    assert.equal(reloads, 1);
    const second = await page({ html: accountForm('version-1'), saved: cache(first) });
    assert.equal(second.find('[name="username"]').value, 'unfinished_user');
});

test('cached account information reloads even when browser draft storage is disabled', async () => {
    let reloads = 0;
    const dom = await page({ html: accountForm('version-1'), blocked: true, onReload: () => reloads++ });
    dom.window.dispatchEvent(new dom.window.PageTransitionEvent('pageshow', { persisted: true }));
    assert.equal(reloads, 1);
});

test('discard button is removed and native reset removes drafts without recreating them on navigation', async () => {
    const first = await page();
    first.edit('[name="name"]', 'No discard button');
    assert.equal(first.find('.form-draft-notice'), null);
    first.edit('[name="name"]', 'Reset me');
    first.find('form').reset();
    await Promise.resolve();
    first.window.dispatchEvent(new first.window.PageTransitionEvent('pagehide'));
    assert.equal(drafts(first).length, 0);
});

test('intentional empty values survive refresh', async () => {
    const html = form('/profile', '<input name="name" value="Server Name">');
    const first = await page({ html });
    first.edit('[name="name"]', '');
    const second = await page({ html, saved: cache(first) });
    assert.equal(second.find('[name="name"]').value, '');
});

test('unavailable storage and malformed drafts do not prevent editing', async () => {
    const first = await page({ blocked: true });
    first.edit('[name="name"]', 'Still editable');
    assert.equal(first.find('[name="name"]').value, 'Still editable');
    const initial = await page();
    initial.edit('[name="name"]', 'Text');
    const saved = cache(initial);
    saved[Object.keys(saved).find((key) => !key.endsWith(':completed'))] = '{broken';
    const second = await page({ saved });
    second.edit('[name="name"]', 'Replacement draft');
    assert.equal(drafts(second)[0].fields.name[0].value, 'Replacement draft');
});

test('GET filters, destructive forms and forms with only passwords are skipped', async () => {
    const dom = await page({ html: '<form method="get"><input name="search"></form>'
        + form('/delete', '<input type="hidden" name="_method" value="DELETE"><input name="reason">')
        + form('/password', '<input type="password" name="password">') });
    assert.equal(dom.find('.form-draft-notice'), null);
});

test('representative rows are restored and removal persists using real PMS handlers', async () => {
    const html = form('/requests/1/inspection', `<div data-representative-group data-input-name="representatives[]" data-max-representatives="3">
        <div data-representative-list><div data-representative-row><input name="representatives[]"><button type="button" data-remove-representative>Remove</button></div></div>
        <button type="button" data-add-representative>Add</button></div>`);
    const first = await page({ html, app: true });
    first.edit('[name="representatives[]"]', 'Alice');
    first.find('[data-add-representative]').click();
    await Promise.resolve();
    first.edit('[data-representative-row]:last-child input', 'Bob');
    const second = await page({ html, app: true, saved: cache(first) });
    assert.equal(second.window.document.querySelectorAll('[data-representative-row]').length, 2);
    assert.equal(second.find('[data-representative-row]:last-child input').value, 'Bob');
    second.find('[data-representative-row]:first-child button').click();
    await Promise.resolve();
    const third = await page({ html, app: true, saved: cache(second) });
    assert.equal(third.window.document.querySelectorAll('[data-representative-row]').length, 1);
    assert.equal(third.find('input').value, 'Bob');
});

test('reused priority modal restores the draft for each request when opened', async () => {
    const dom = await page({ html: form('', '<input name="remarks">') });
    const target = dom.find('form');
    function open(id) {
        target.action = `/requests/${id}/priority`;
        dom.find('[name="remarks"]').value = 'Saved server remarks';
        target.dispatchEvent(new dom.window.Event('pms:draft-context'));
    }
    open(1);
    dom.edit('[name="remarks"]', 'Draft one');
    open(2);
    dom.edit('[name="remarks"]', 'Draft two');
    open(1);
    assert.equal(dom.find('[name="remarks"]').value, 'Draft one');
    open(1);
    assert.equal(dom.find('[name="remarks"]').value, 'Draft one');
});

test('in-house personnel, equipment and scheduled date restore with existing handlers', async () => {
    const groups = ['personnel', 'equipment'].map((kind) => `<div data-in-house-${kind}-group>
        <div data-in-house-${kind}-list><div data-in-house-${kind}-row><input name="in_house_${kind}[]"><button type="button" data-remove-in-house-${kind}>Remove</button></div></div>
        <button type="button" data-add-in-house-${kind}>Add</button></div>`).join('');
    const html = `<form method="post" action="/requests/1/in-house/schedule/inspection" data-schedule-range-form>${groups}
        <input type="hidden" name="schedule_start_date" data-schedule-start>
        <input type="date" name="schedule_end_date" data-schedule-end></form>`;
    const first = await page({ html, assignment: true });
    first.edit('[name="in_house_personnel[]"]', 'Alice');
    first.edit('[name="in_house_equipment[]"]', 'Ladder');
    first.find('[data-add-in-house-personnel]').click();
    first.find('[data-add-in-house-equipment]').click();
    await Promise.resolve();
    first.edit('[data-in-house-personnel-row]:last-child input', 'Bob');
    first.edit('[data-in-house-equipment-row]:last-child input', 'Drill');
    first.edit('[name="schedule_end_date"]', '2099-10-05');
    const second = await page({ html, assignment: true, saved: cache(first) });
    assert.equal(second.find('[data-in-house-personnel-row]:last-child input').value, 'Bob');
    assert.equal(second.find('[data-in-house-equipment-row]:last-child input').value, 'Drill');
    assert.equal(second.find('[name="schedule_end_date"]').value, '2099-10-05');
    assert.equal(second.find('[name="schedule_start_date"]').value, '2099-10-05');
    second.find('[data-in-house-equipment-row]:first-child button').click();
    await Promise.resolve();
    const third = await page({ html, assignment: true, saved: cache(second) });
    assert.equal(third.window.document.querySelectorAll('[data-in-house-equipment-row]').length, 1);
    assert.equal(third.find('[name="in_house_equipment[]"]').value, 'Drill');
});
