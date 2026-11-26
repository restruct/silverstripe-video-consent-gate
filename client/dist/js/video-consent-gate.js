// Consent gate for YouTube/Vimeo embeds (restruct/silverstripe-video-consent-gate). Plain ES module, no build step.
//
// <lite-youtube>/<lite-vimeo> are custom elements: as long as their library is not imported they stay inert and
// make no request to YouTube/Vimeo (no poster, no oEmbed, no iframe). So the gate is the dynamic import of the
// libraries itself:
// - consent already given (per the configured consent adapter) -> load straight away;
// - otherwise every video shows its server-rendered click-to-play placeholder; a click there is consent for the
//   videos on THIS page only (nothing is stored), and the click is passed on to the player;
// - consent given later (e.g. in a cookie banner) also loads them.
//
// iOS Safari will not autoplay an embedded player with sound from a tap outside the player, so after the
// placeholder tap iOS needs a second tap on the player itself. Building the iframe directly with autoplay was
// tried and did not avoid that, so the lite player is kept.
//
// Markup and data attributes: templates/Restruct/Silverstripe/VideoConsentGate/View/VideoGate.ss

const GATE = '[data-vcg]';

// Libraries, relative to this file; pinned versions, see README
const LIBS = {
    'lite-youtube': new URL('../vendor/lite-youtube/lite-youtube.js', import.meta.url).href,
    'lite-vimeo': new URL('../vendor/lite-vimeo/lite-vimeo.js', import.meta.url).href,
};

// Built-in adapters, relative to this file. Anything else must come as a URL from the server (data-vcg-adapter-url).
const ADAPTERS = {
    none: new URL('./adapters/none.js', import.meta.url).href,
    'consent-studio': new URL('./adapters/consent-studio.js', import.meta.url).href,
};

// lite-vimeo 0.1.4 does not know unlisted videos in its thumbnail lookup, and only autoplays when autoload is set.
// After the placeholder click the visitor asked to play, so autoplay; keep dnt=1 and pass the hash (h=).
const patchLiteVimeo = () => {
    const LiteVimeo = customElements.get('lite-vimeo');
    if (!LiteVimeo || LiteVimeo.prototype.vcgPatched) return;
    LiteVimeo.prototype.vcgPatched = true;

    LiteVimeo.prototype.initImagePlaceholder = async function () {
        LiteVimeo.addPrefetch('preconnect', 'https://i.vimeocdn.com/');
        let vimeoUrl = `https://vimeo.com/${this.videoId}`;
        if (this.videoHash) vimeoUrl += `/${this.videoHash}`;
        const apiUrl = `https://vimeo.com/api/oembed.json?url=${encodeURIComponent(vimeoUrl)}`;
        try {
            const apiResponse = await (await fetch(apiUrl)).json();
            const tnLarge = apiResponse.thumbnail_url;
            const imgId = (tnLarge.substr(tnLarge.lastIndexOf('/') + 1)).split('_')[0];
            const base = `https://i.vimeocdn.com/video/${imgId}`;
            this.domRefImg.webp.srcset = `${base}.webp?mw=1100&mh=619&q=70`;
            this.domRefImg.jpeg.srcset = `${base}.jpg?mw=1100&mh=619&q=70`;
            this.domRefImg.fallback.src = `${base}.jpg?mw=1100&mh=619&q=70`;
            this.domRefImg.fallback.setAttribute('aria-label', `${this.videoPlay}: ${this.videoTitle}`);
            this.domRefImg.fallback.setAttribute('alt', `${this.videoPlay}: ${this.videoTitle}`);
        } catch (e) {
            // No thumbnail: the player still works
        }
    };

    LiteVimeo.prototype.addIframe = function () {
        if (this.iframeLoaded) return;
        const srcUrl = new URL(`https://player.vimeo.com/video/${this.videoId}`);
        srcUrl.searchParams.set('dnt', '1');
        srcUrl.searchParams.set('autoplay', '1');
        if (this.videoHash) srcUrl.searchParams.set('h', this.videoHash);
        if (this.videoStartAt) srcUrl.hash = `t=${this.videoStartAt}`;
        const iframe = document.createElement('iframe');
        iframe.setAttribute('frameborder', '0');
        iframe.setAttribute('allow', 'accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture');
        iframe.setAttribute('allowfullscreen', '');
        iframe.src = srcUrl.href;
        this.domRefFrame.append(iframe);
        this.domRefFrame.classList.add('lvo-activated');
        this.iframeLoaded = true;
    };

    // Elements upgraded before the patch ran their original lookup (without the hash): redo theirs
    document.querySelectorAll('lite-vimeo[videohash]').forEach((el) => el.initImagePlaceholder());
};

const loadLibrary = (tag) => import(LIBS[tag]).then(() => {
    if (tag === 'lite-vimeo') patchLiteVimeo();
});

// Settings come from the first gate on the page (they are page-wide config, repeated on each gate)
const readConfig = (gate) => ({
    adapter: gate.dataset.vcgAdapter || 'none',
    category: gate.dataset.vcgCategory || 'marketing',
    adapterUrl: gate.dataset.vcgAdapterUrl || '',
});

// Resolves to an adapter: { hasConsent(): boolean, onConsent(callback): void }. Any failure means "no CMP":
// click-to-play keeps working and nothing loads without a click.
const loadAdapter = async (config) => {
    const fallback = { hasConsent: () => false, onConsent: () => {} };
    const url = config.adapter === 'custom' ? config.adapterUrl : ADAPTERS[config.adapter];
    if (!url) return fallback;
    try {
        const module = await import(url);
        const adapter = module.default({ category: config.category });
        if (adapter && typeof adapter.hasConsent === 'function' && typeof adapter.onConsent === 'function') {
            return adapter;
        }
    } catch (e) {
        // Fall through to click-to-play only
    }
    return fallback;
};

/**
 * Activates every gate under root. Safe to call again for content added later (each gate is handled once).
 *
 * @param {ParentNode} root
 * @returns {Promise<void>}
 */
export async function initVideoConsentGate(root = document) {
    const gates = [...root.querySelectorAll(GATE)].filter((gate) => !gate.vcgInit);
    if (!gates.length) return;
    gates.forEach((gate) => { gate.vcgInit = true; });

    let loaded = false;
    const loadAll = (clicked = null) => {
        if (loaded) return;
        loaded = true;
        const players = [];
        // Consent covers every video on the page, not just this batch
        document.querySelectorAll(GATE).forEach((gate) => {
            gate.querySelector('[data-vcg-placeholder]')?.remove();
            const player = gate.querySelector('lite-youtube, lite-vimeo');
            if (player) {
                player.hidden = false;
                players.push(player);
            }
        });
        [...new Set(players.map((el) => el.localName))].forEach((tag) => loadLibrary(tag));
        // The click on a placeholder meant "play": pass it on once the element is defined
        if (clicked) {
            customElements.whenDefined(clicked.localName).then(() => setTimeout(() => clicked.click(), 50));
        }
    };

    gates.forEach((gate) => {
        const player = gate.querySelector('lite-youtube, lite-vimeo');
        gate.querySelector('[data-vcg-play]')?.addEventListener('click', () => {
            loadAll(player);
        });
    });

    const adapter = await loadAdapter(readConfig(gates[0]));
    let consent = false;
    try {
        consent = adapter.hasConsent();
    } catch (e) {
        consent = false;
    }
    if (consent) {
        loadAll();
        return;
    }
    adapter.onConsent(() => loadAll());
}

// Module scripts run after the document is parsed, so the gates are there
initVideoConsentGate();
