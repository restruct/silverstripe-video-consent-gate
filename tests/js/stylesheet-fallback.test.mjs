// Node test (node --test tests/js): gate markup served from a cache carries the gate script and a data-vcg-css
// attribute, so the script can add the stylesheet the page is missing. It must add it once, never when the page
// already links it (any query string), never without the attribute (a project that bundles its own styles), and a
// second copy of the module (the same file under another URL, e.g. an older ?m= in cached markup) must change
// nothing. Minimal DOM stubs, no jsdom needed.

import { test } from 'node:test';
import assert from 'node:assert/strict';

// --- minimal DOM ----------------------------------------------------------------------------------------------
class FakeElement {
    constructor(tag = 'div', attrs = {}) {
        this.localName = tag;
        this.attrs = new Map(Object.entries(attrs));
        this.children = [];
        this.dataset = {};
    }
    getAttribute(name) { return this.attrs.has(name) ? this.attrs.get(name) : null; }
    setAttribute(name, value) { this.attrs.set(name, String(value)); }
    append(child) { this.children.push(child); }
    addEventListener() {}
    querySelector() { return null; }
    querySelectorAll() { return []; }
}

// The page: gates (with or without data-vcg-css) in the body, links in the head
const page = { gates: [], head: new FakeElement('head') };
const links = () => page.head.children.filter((el) => el.localName === 'link');

globalThis.customElements = { get: () => undefined, define() {}, whenDefined: async () => {} };
globalThis.document = {
    baseURI: 'https://site.test/about-us/',
    head: page.head,
    createElement: (tag) => new FakeElement(tag),
    querySelector(selector) {
        if (selector === '[data-vcg-css]') return page.gates.find((g) => g.getAttribute('data-vcg-css') !== null) ?? null;
        return null;
    },
    querySelectorAll(selector) {
        if (selector === '[data-vcg]') return page.gates.filter((g) => g.getAttribute('data-vcg') !== null);
        if (selector.startsWith('link')) return links().filter((l) => l.getAttribute('rel') === 'stylesheet');
        return [];
    },
};
globalThis.window = globalThis;

const CSS = '/_resources/vendor/restruct/silverstripe-video-consent-gate/client/dist/css/video-consent-gate.css';
const reset = (gates = []) => {
    page.gates = gates;
    page.head.children = [];
};
const gate = (attrs = {}) => new FakeElement('div', attrs);

const gateModule = await import('../../client/dist/js/video-consent-gate.js');

test('gate exports the stylesheet fallback', () => {
    assert.equal(typeof gateModule.ensureStylesheet, 'function');
});

test('adds the stylesheet once when a gate asks for it and the page has none', () => {
    reset([gate({ 'data-vcg': '', 'data-vcg-css': CSS + '?m=1' }), gate({ 'data-vcg': '', 'data-vcg-css': CSS + '?m=1' })]);

    assert.equal(gateModule.ensureStylesheet(), true);
    assert.equal(gateModule.ensureStylesheet(), false);

    assert.equal(links().length, 1);
    assert.equal(links()[0].getAttribute('rel'), 'stylesheet');
    assert.equal(links()[0].getAttribute('href'), 'https://site.test' + CSS + '?m=1');
});

test('leaves a page alone that already links the stylesheet, whatever its query string', () => {
    reset([gate({ 'data-vcg': '', 'data-vcg-css': CSS + '?m=2' })]);
    page.head.append(new FakeElement('link', { rel: 'stylesheet', href: CSS + '?m=1' }));

    assert.equal(gateModule.ensureStylesheet(), false);
    assert.equal(links().length, 1);
});

test('control: another stylesheet on the page does not count', () => {
    reset([gate({ 'data-vcg': '', 'data-vcg-css': CSS })]);
    page.head.append(new FakeElement('link', { rel: 'stylesheet', href: '/themes/site/css/style.css' }));

    assert.equal(gateModule.ensureStylesheet(), true);
    assert.equal(links().length, 2);
});

test('does nothing without data-vcg-css (the project bundles its own styles)', () => {
    reset([gate({ 'data-vcg': '' })]);

    assert.equal(gateModule.ensureStylesheet(), false);
    assert.equal(links().length, 0);
});

test('link-out placeholders get the stylesheet too', () => {
    reset([gate({ 'data-vcg-external': '', 'data-vcg-css': CSS })]);

    assert.equal(gateModule.ensureStylesheet(), true);
    assert.equal(links().length, 1);
});

test('initVideoConsentGate adds the stylesheet, and a second copy of the module adds nothing more', async () => {
    reset([gate({ 'data-vcg': '', 'data-vcg-css': CSS + '?m=1' })]);

    await gateModule.initVideoConsentGate();
    assert.equal(links().length, 1);

    // The same file under another URL is a second module instance; it runs its own initVideoConsentGate() on import
    const copy = await import('../../client/dist/js/video-consent-gate.js?m=older');
    assert.notEqual(copy, gateModule);
    await copy.initVideoConsentGate();
    assert.equal(links().length, 1);
    // Each gate is still handled once: the second instance finds it already initialised
    assert.equal(page.gates[0].vcgInit, true);
});
