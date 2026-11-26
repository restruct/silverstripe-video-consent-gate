// "No CMP" consent adapter: consent is never known in advance, so every video waits for its click-to-play
// placeholder. Also the shape every adapter follows: the default export takes { category } and returns
// { hasConsent(): boolean, onConsent(callback): void }.

export default function createAdapter() {
    return {
        hasConsent: () => false,
        onConsent: () => {},
    };
}
