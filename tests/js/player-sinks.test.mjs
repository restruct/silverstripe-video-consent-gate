// Node test (node --test tests/js): the players must build their iframe with DOM APIs, never by parsing a string
// that contains the video title. getAttribute() returns the decoded title, so a title with a quote would
// otherwise break out of the title="..." attribute (DOM XSS). Minimal DOM stubs, no jsdom needed.

import { test } from 'node:test';
import assert from 'node:assert/strict';

// --- minimal DOM ----------------------------------------------------------------------------------------------
const initFake = (el, tag) => {
    el.localName = tag;
    el.attrs = new Map();
    el.children = [];
    el.htmlInserted = [];
    el.classList = { add() {}, remove() {}, contains: () => false };
};

class FakeElement {
    constructor(tag = 'div') {
        this.localName = tag;
        this.attrs = new Map();
        this.children = [];
        this.htmlInserted = [];
        this.classList = { add() {}, remove() {}, contains: () => false };
    }
    getAttribute(name) { return this.attrs.has(name.toLowerCase()) ? this.attrs.get(name.toLowerCase()) : null; }
    hasAttribute(name) { return this.attrs.has(name.toLowerCase()); }
    setAttribute(name, value) { this.attrs.set(name.toLowerCase(), String(value)); }
    append(child) { this.children.push(child); }
    appendChild(child) { this.children.push(child); return child; }
    insertAdjacentHTML(pos, html) { this.htmlInserted.push(html); }
    set innerHTML(html) { this.htmlInserted.push(html); }
    addEventListener() {}
    dispatchEvent() { return true; }
    querySelector() { return null; }
    querySelectorAll() { return []; }
}

const defined = new Map();
globalThis.HTMLElement = FakeElement;
globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
globalThis.customElements = {
    define: (name, cls) => defined.set(name, cls),
    get: (name) => defined.get(name),
    whenDefined: async () => {},
};
globalThis.document = {
    createElement: (tag) => new FakeElement(tag),
    querySelectorAll: () => [],
    head: new FakeElement('head'),
};
globalThis.window = globalThis;

const EVIL = 'x" onload="alert(1)" data-x="<img src=x onerror=alert(2)>';

// An element that has been "upgraded" without running the constructor (which needs a real shadow DOM)
const instance = (cls, attrs) => {
    const el = Object.create(cls.prototype);
    initFake(el, cls === defined.get('lite-vimeo') ? 'lite-vimeo' : 'lite-youtube');
    for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
    el.domRefFrame = new FakeElement('div');
    el.shadowRoot = new FakeElement('shadow');
    return el;
};

await import('../../client/dist/vendor/lite-youtube/lite-youtube.js');
await import('../../client/dist/vendor/lite-vimeo/lite-vimeo.js');
// Captured before any patch: the vendored behaviour the patch replaces
const unpatchedYouTubeAddIframe = defined.get('lite-youtube').prototype.addIframe;
const gate = await import('../../client/dist/js/video-consent-gate.js');

test('control: the vendored lite-youtube parses a string holding the title (the hole being closed)', () => {
    const el = instance(defined.get('lite-youtube'), { videoid: 'dQw4w9WgXcQ', videotitle: EVIL });
    el.attemptShortAutoPlay = () => {};

    unpatchedYouTubeAddIframe.call(el);

    assert.equal(el.domRefFrame.htmlInserted.length, 1);
    assert.match(el.domRefFrame.htmlInserted[0], /title="x" onload="alert\(1\)"/);
});

test('gate exports the player patches', () => {
    assert.equal(typeof gate.patchLiteYouTube, 'function');
    assert.equal(typeof gate.patchLiteVimeo, 'function');
});

test('lite-youtube iframe is built with DOM APIs and keeps a hostile title inert', () => {
    gate.patchLiteYouTube();
    const el = instance(defined.get('lite-youtube'), {
        videoid: 'dQw4w9WgXcQ', videotitle: EVIL, nocookie: '', params: 'modestbranding=2&rel=0', videostartat: '42',
    });

    el.addIframe();

    assert.deepEqual(el.domRefFrame.htmlInserted, [], 'no HTML string parsed');
    assert.equal(el.domRefFrame.children.length, 1);
    const iframe = el.domRefFrame.children[0];
    assert.equal(iframe.localName, 'iframe');
    assert.equal(iframe.getAttribute('title'), EVIL, 'title kept as data');
    assert.equal(iframe.getAttribute('onload'), null);
    const src = new URL(iframe.getAttribute('src'));
    assert.equal(src.origin, 'https://www.youtube-nocookie.com');
    assert.equal(src.pathname, '/embed/dQw4w9WgXcQ');
    assert.equal(src.searchParams.get('autoplay'), '1');
    assert.equal(src.searchParams.get('start'), '42');
    assert.equal(src.searchParams.get('rel'), '0');
});

test('lite-youtube playlist iframe', () => {
    gate.patchLiteYouTube();
    const el = instance(defined.get('lite-youtube'), { playlistid: 'PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG', nocookie: '' });

    el.addIframe();

    const src = new URL(el.domRefFrame.children[0].getAttribute('src'));
    assert.equal(src.pathname, '/embed/');
    assert.equal(src.searchParams.get('listType'), 'playlist');
    assert.equal(src.searchParams.get('list'), 'PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG');
});

test('lite-youtube noscript copy is never built', () => {
    gate.patchLiteYouTube();
    const el = instance(defined.get('lite-youtube'), { videoid: 'dQw4w9WgXcQ', videotitle: EVIL });
    el.prepend = () => assert.fail('noscript injected');

    el.injectSearchNoScript();
});

test('lite-vimeo iframe is built with DOM APIs, dnt=1, autoplay, hash and start', () => {
    gate.patchLiteVimeo();
    const el = instance(defined.get('lite-vimeo'), { videoid: '76979871', videohash: 'ab12cd34ef', videotitle: EVIL, start: '63s' });

    el.addIframe();

    assert.deepEqual(el.domRefFrame.htmlInserted, []);
    const iframe = el.domRefFrame.children[0];
    assert.equal(iframe.getAttribute('title'), EVIL);
    const src = new URL(iframe.getAttribute('src'));
    assert.equal(src.origin + src.pathname, 'https://player.vimeo.com/video/76979871');
    assert.equal(src.searchParams.get('dnt'), '1');
    assert.equal(src.searchParams.get('autoplay'), '1');
    assert.equal(src.searchParams.get('h'), 'ab12cd34ef');
    assert.equal(src.hash, '#t=63s');
});
