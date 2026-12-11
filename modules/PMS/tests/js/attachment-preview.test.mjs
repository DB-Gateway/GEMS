import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/attachment-preview.js', import.meta.url), 'utf8');

class Element {
    constructor(tag = 'span') {
        this.tagName = tag;
        this.dataset = {};
        this.listeners = {};
        this.children = [];
        this.attributes = {};
        this.classList = { add() {}, remove() {} };
    }
    addEventListener(name, handler) { this.listeners[name] = handler; }
    dispatchEvent(event) { this.listeners[event.type]?.(event); }
    setAttribute(name, value) { this.attributes[name] = value; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = nodes; this.textContent = ''; }
    replaceWith(node) { this.replacement = node; }
    closest() { return this; }
    matches() { return this.dataset.attachmentImage !== undefined; }
    focus() { this.focused = true; }
    submit() { this.submitted = true; }
    requestSubmit() { this.confirmationRequested = true; }
    showModal() { this.open = true; }
    close() { this.open = false; this.listeners.close(); }
}
class ImageElement extends Element {}

function setup({ status = 200, mime = 'image/png', redirected = false, thumbnails = [], inputs = [], fetchImpl, confirmRemoval = false } = {}) {
    const dialog = new Element('dialog');
    const body = new Element('div');
    const title = new Element('h2');
    const download = new Element('a');
    const close = new Element('button');
    const remove = new Element('button');
    dialog.querySelector = (selector) => selector === '[data-attachment-body]' ? body : selector === '[data-attachment-remove]' ? remove : download;
    dialog.querySelectorAll = () => [close];
    const listeners = {};
    const requests = [];
    const revoked = [];
    const document = {
        body: new Element('body'),
        addEventListener(name, handler) { listeners[name] = handler; },
        getElementById(id) { return id === 'attachmentPreviewDialog' ? dialog : title; },
        querySelectorAll(selector) { return selector === 'img[data-attachment-image]' ? thumbnails : inputs; },
        createElement(tag) { return tag === 'img' ? new ImageElement(tag) : new Element(tag); },
    };
    const response = { ok: status === 200, redirected, headers: { get: () => mime }, blob: async () => ({}) };
    const alerts = [];
    vm.runInNewContext(source, {
        document, HTMLImageElement: ImageElement, AbortController,
        window: { confirm: () => confirmRemoval, alert: (msg) => alerts.push(msg) },
        Event,
        DataTransfer: class {
            constructor() { this.files = []; this.items = { add: (file) => this.files.push(file) }; }
        },
        setTimeout, clearTimeout,
        URL: { createObjectURL: () => 'blob:preview', revokeObjectURL: (url) => revoked.push(url) },
        fetch: async (url, options) => { requests.push({ url, options }); return fetchImpl ? fetchImpl(options) : response; },
    });
    listeners.DOMContentLoaded();
    async function open(kind = 'image', url = '/attachments/1', name = 'photo.png') {
        const trigger = new Element('a');
        trigger.dataset = { attachmentKind: kind, attachmentUrl: url, attachmentName: name, attachmentDownload: '/attachments/1?download=1' };
        let prevented = false;
        listeners.click({ target: trigger, preventDefault() { prevented = true; } });
        await new Promise(setImmediate);
        assert.equal(prevented, true);
        return trigger;
    }
    return { dialog, body, title, download, remove, close, requests, revoked, listeners, open, document, alerts };
}

test('images open in a modal and closing releases the image and restores focus', async () => {
    const app = setup();
    const trigger = await app.open('image', '/attachments/1', '<photo>.png');
    assert.equal(app.dialog.open, true);
    assert.equal(app.title.textContent, '<photo>.png');
    assert.equal(app.body.children[0].tagName, 'img');
    assert.equal(app.body.children[0].src, 'blob:preview');
    assert.equal(app.download.hidden, false);
    app.close.listeners.click();
    assert.equal(app.dialog.open, false);
    assert.equal(trigger.focused, true);
    assert.deepEqual(app.revoked, ['blob:preview']);
    assert.equal(app.body.children.length, 0);
});

test('PDFs use an embedded viewer and expose a download', async () => {
    const app = setup({ mime: 'application/pdf' });
    await app.open('pdf');
    assert.equal(app.body.children[0].tagName, 'iframe');
    assert.equal(app.download.hidden, false);
});

test('missing images, HTML login responses and redirected sessions show an unavailable icon', async () => {
    for (const options of [{ status: 404 }, { mime: 'text/html' }, { redirected: true }]) {
        const app = setup(options);
        await app.open();
        assert.match(app.body.children[0].innerHTML, /<svg/);
        assert.equal(app.body.children[0].children[0].textContent, 'Image unavailable');
        assert.equal(app.download.hidden, true);
        assert.equal(app.body.attributes['aria-busy'], 'false');
    }
});

test('a corrupt image that downloads successfully still displays the unavailable icon', async () => {
    const app = setup();
    await app.open();
    app.body.children[0].listeners.error();
    assert.equal(app.body.children[0].children[0].textContent, 'Image unavailable');
});

test('office files check availability, while local office uploads require no HTTP request', async () => {
    const app = setup();
    await app.open('file');
    assert.equal(app.requests[0].options.method, 'HEAD');
    assert.match(app.body.textContent, /Download the file/);
    assert.equal(app.download.hidden, false);
    const local = setup();
    await local.open('file', 'blob:local-file');
    assert.equal(local.requests.length, 0);
    assert.equal(local.download.hidden, false);
});

test('an old request cannot replace a newly selected attachment', async () => {
    let resolveFirst;
    let count = 0;
    const response = { ok: true, headers: { get: () => 'image/png' }, blob: async () => ({}) };
    const app = setup({ fetchImpl: () => ++count === 1 ? new Promise((resolve) => { resolveFirst = resolve; }) : response });
    await app.open();
    await app.open('image', '/attachments/2', 'second.png');
    resolveFirst(response);
    await new Promise(setImmediate);
    assert.equal(app.title.textContent, 'second.png');
    assert.equal(app.body.children[0].alt, 'second.png');
    app.dialog.close();
});

test('cached failures and dynamically loaded thumbnail errors get an accessible lost-image icon', () => {
    const cached = new ImageElement('img');
    Object.assign(cached, { complete: true, naturalWidth: 0, alt: 'missing.png', dataset: { attachmentImage: '' } });
    const app = setup({ thumbnails: [cached] });
    assert.equal(cached.replacement.attributes['aria-label'], 'Image unavailable: missing.png');
    const dynamic = new ImageElement('img');
    dynamic.dataset.attachmentImage = '';
    dynamic.className = 'chip-img';
    app.listeners.error({ target: dynamic });
    assert.match(dynamic.replacement.className, /chip-img/);
    assert.match(dynamic.replacement.innerHTML, /<svg/);
});

test('upload fields get clickable previews, clear stale URLs, accumulate files, and respect file limits with prompt', () => {
    const input = new Element('input');
    const field = new Element('div');
    field.querySelector = () => null;
    input.closest = () => field;
    input.dataset.maxFiles = '5';
    input.files = [{ name: 'new.png', type: 'image/png', size: 1024 }];
    const app = setup({ inputs: [input] });
    const grid = field.children[0];
    const card = grid.children[0].children[0];
    assert.equal(card.tagName, 'button');
    assert.equal(card.type, 'button');
    assert.equal(card.dataset.attachmentKind, 'image');
    assert.equal(card.children[0].dataset.attachmentImage, '');
    input.files = [{ name: 'report.pdf', type: 'application/pdf', size: 2048 }];
    input.listeners.change();
    assert.deepEqual(app.revoked, ['blob:preview']);
    assert.equal(grid.children.length, 2);
    assert.equal(grid.children[1].children[0].dataset.attachmentKind, 'pdf');
    input.files = [
        { name: 'file3.png', type: 'image/png', size: 100 },
        { name: 'file4.png', type: 'image/png', size: 100 },
        { name: 'file5.png', type: 'image/png', size: 100 },
        { name: 'file6.png', type: 'image/png', size: 100 },
    ];
    input.listeners.change();
    assert.equal(app.alerts.length, 1);
    assert.equal(app.alerts[0], 'You can only upload a maximum of 5 files.');
    assert.equal(grid.children.length, 5);
    assert.equal(input.files.length, 5);
});

test('removing a selected upload preserves the other files and clears the final selection', () => {
    const input = new Element('input');
    const field = new Element('div');
    field.querySelector = () => null;
    input.closest = () => field;
    input.files = [
        { name: 'first.png', type: 'image/png', size: 12 },
        { name: 'second.png', type: 'image/png', size: 12 },
    ];
    const app = setup({ inputs: [input] });
    const grid = field.children[0];
    grid.children[0].children[1].listeners.click();
    assert.equal(input.files.length, 1);
    assert.equal(input.files[0].name, 'second.png');
    assert.equal(grid.children.length, 1);
    assert.equal(app.revoked.length, 2);
    grid.children[0].children[1].listeners.click();
    assert.equal(input.files.length, 0);
    assert.equal(grid.children.length, 0);
    assert.equal(input.focused, true);
});

test('saved photo removal requires confirmation and submits a CSRF protected delete', () => {
    for (const confirmed of [false, true]) {
        const app = setup({ confirmRemoval: confirmed });
        const button = new Element('button');
        button.dataset = { attachmentRemoveUrl: '/attachments/12', attachmentName: 'photo.png', token: 'csrf-test' };
        app.listeners.click({ target: button, preventDefault() {} });
        assert.equal(app.document.body.children.length, confirmed ? 1 : 0);
        if (confirmed) {
            const form = app.document.body.children[0];
            assert.equal(form.method, 'POST');
            assert.equal(form.action, '/attachments/12');
            assert.deepEqual(form.children.map((field) => [field.name, field.value]), [['_method', 'DELETE'], ['_token', 'csrf-test']]);
            assert.equal(form.submitted, true);
            assert.equal(button.disabled, true);
        }
    }
});

test('administrator attachment removal delegates to password confirmation without deleting immediately', () => {
    const app = setup({ confirmRemoval: false });
    const removal = new Element('button');
    removal.dataset = {
        attachmentRemoveUrl: '/attachments/1', attachmentName: 'protected.pdf', token: 'csrf-token',
        adminConfirmRemoval: '',
    };
    app.listeners.click({ target: removal, preventDefault() {}, stopPropagation() {} });
    const form = app.document.body.children[0];
    assert.equal(form.action, '/attachments/1');
    assert.equal(form.dataset.adminConfirm, 'remove-attachment');
    assert.match(form.dataset.adminConfirmDescription, /protected\.pdf/);
    assert.equal(form.confirmationRequested, true);
    assert.equal(form.submitted, undefined);
    assert.equal(removal.disabled, undefined);
    assert.equal(form.children.find(field => field.name === '_method').value, 'DELETE');
    assert.equal(form.children.find(field => field.name === '_token').value, 'csrf-token');
});

test('accumulated file size exceeding 10 MB triggers alert prompt and rejects exceeding files', () => {
    const input = new Element('input');
    const field = new Element('div');
    field.querySelector = () => null;
    input.closest = () => field;
    input.dataset.maxFiles = '5';
    input.dataset.maxTotalMb = '10';
    // 6 MB first file
    input.files = [{ name: 'first-6mb.pdf', type: 'application/pdf', size: 6 * 1024 * 1024 }];
    const app = setup({ inputs: [input] });
    const grid = field.children[0];
    assert.equal(grid.children.length, 1);
    assert.equal(app.alerts.length, 0);

    // Try adding a 5 MB second file (total 11 MB > 10 MB)
    input.files = [{ name: 'second-5mb.pdf', type: 'application/pdf', size: 5 * 1024 * 1024 }];
    input.listeners.change();
    assert.equal(app.alerts.length, 1);
    assert.equal(app.alerts[0], 'The total file size cannot exceed 10 MB.');
    // Second file was rejected; only the 6 MB first file remains
    assert.equal(grid.children.length, 1);
    assert.equal(input.files.length, 1);
    assert.equal(input.files[0].name, 'first-6mb.pdf');

    // Adding a 3 MB file (total 6 + 3 = 9 MB <= 10 MB) succeeds without alert
    input.files = [{ name: 'third-3mb.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 }];
    input.listeners.change();
    assert.equal(app.alerts.length, 1); // alert count unchanged
    assert.equal(grid.children.length, 2);
    assert.equal(input.files.length, 2);
});

test('exceeding both file count and 10 MB total size triggers prompt', () => {
    const input = new Element('input');
    const field = new Element('div');
    field.querySelector = () => null;
    input.closest = () => field;
    input.dataset.maxFiles = '5';
    input.dataset.maxTotalMb = '10';
    input.files = [];
    const app = setup({ inputs: [input] });
    const grid = field.children[0];

    // Try uploading 6 files of 3 MB each (18 MB total, count 6 > 5)
    input.files = [
        { name: 'f1.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 },
        { name: 'f2.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 },
        { name: 'f3.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 },
        { name: 'f4.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 },
        { name: 'f5.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 },
        { name: 'f6.pdf', type: 'application/pdf', size: 3 * 1024 * 1024 },
    ];
    input.listeners.change();
    assert.equal(app.alerts.length, 1);
    assert.equal(app.alerts[0], 'You can only upload a maximum of 5 files, and the total file size cannot exceed 10 MB.');
    // Only f1, f2, f3 fit within 10 MB (9 MB); f4, f5, f6 rejected
    assert.equal(grid.children.length, 3);
    assert.equal(input.files.length, 3);
});

