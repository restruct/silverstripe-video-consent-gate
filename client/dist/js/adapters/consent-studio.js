// consent.studio adapter. The category is configured in PHP (VideoGate.consent_category, default marketing);
// consent.studio's categories are functional, analytics and marketing.
//
// API and event names: https://learn.consent.studio/en/help/articles/11114257-javascript-api and
// https://learn.consent.studio/en/help/articles/10316000-javascript-window-events-overview (checked 2026-11-26).
// - state: window.consentStudio.api.consentState.has<Category>(), e.g. hasMarketing();
// - events on window: consent-studio__updated__granted__<category>, and consent-studio__updated on every save;
// - the banner is often injected async (e.g. via a tag manager), so window.consentStudio may not exist yet:
//   poll for it, then let lifecycle.deferUntilIntegrations() call back once its stored consent is applied.

const POLL_MS = 250;
const POLL_MAX_MS = 15000;

export default function createAdapter({ category = 'marketing' } = {}) {
    const method = `has${category.charAt(0).toUpperCase()}${category.slice(1)}`;

    const hasConsent = () => {
        try {
            return !!window.consentStudio?.api?.consentState?.[method]?.();
        } catch (e) {
            return false;
        }
    };

    // Calls fn once consent is known to be granted (now, when the banner becomes ready, or when it changes)
    const onConsent = (fn) => {
        let done = false;
        const run = () => {
            if (done || !hasConsent()) return;
            done = true;
            fn();
        };
        run();
        if (done) return;
        window.addEventListener(`consent-studio__updated__granted__${category}`, run);
        window.addEventListener('consent-studio__updated', run);
        const poll = setInterval(() => {
            if (!window.consentStudio) return;
            clearInterval(poll);
            run();
            try {
                window.consentStudio.lifecycle?.deferUntilIntegrations?.(run);
            } catch (e) {
                // Older banner engine: the events above still cover it
            }
        }, POLL_MS);
        setTimeout(() => clearInterval(poll), POLL_MAX_MS);
    };

    return { hasConsent, onConsent };
}
