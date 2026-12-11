import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setupUserDirectory } from '../../resources/js/user-directory.js';

function setup(hash = '') {
    const scrolls = [];
    const focuses = [];
    const submissions = [];
    const submitter = {};
    const form = { querySelector: () => submitter, requestSubmit: (button) => submissions.push(button) };
    let onClick;
    let selectedText = '';
    const root = {
        defaultView: { location: { hash }, getSelection: () => selectedText },
        querySelector: () => ({ scrollIntoView: (options) => scrolls.push(options), focus: (options) => focuses.push(options) }),
        querySelectorAll: () => [{ addEventListener: (_event, handler) => { onClick = handler; }, querySelector: () => form }],
    };
    setupUserDirectory(root);
    return {
        scrolls, focuses, submissions, submitter,
        selectText(value) { selectedText = value; },
        click(options = {}) { onClick({ button: 0, target: { closest: () => null }, ...options }); },
    };
}

test('pagination and filter arrivals immediately reveal and focus the results', () => {
    const page = setup('#user-results');
    assert.deepEqual(page.scrolls, [{ behavior: 'instant', block: 'start' }]);
    assert.deepEqual(page.focuses, [{ preventScroll: true }]);
    assert.equal(setup().scrolls.length, 0);
});

test('row clicks use the existing read form and leave interactive controls and selection alone', () => {
    const page = setup();
    page.click();
    assert.deepEqual(page.submissions, [page.submitter]);
    page.click({ target: { closest: () => ({}) } });
    page.click({ ctrlKey: true });
    page.click({ button: 1 });
    page.selectText('Selected username');
    page.click();
    assert.equal(page.submissions.length, 1);
});
