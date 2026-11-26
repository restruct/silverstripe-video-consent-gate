# Video consent gate for Silverstripe

YouTube and Vimeo embeds that make **no request to YouTube or Vimeo before the visitor consents**.

A plain YouTube or Vimeo iframe contacts the provider the moment the page loads: the player, its scripts, the
poster image, and (for YouTube) cookies or local storage, whether or not the visitor accepted them in your cookie
banner. Under the GDPR and the ePrivacy rules that is processing without consent. This module replaces such embeds
with:

- a **click-to-play placeholder**, rendered server-side: the video's own poster (served from *your* domain), a
  centred play button and a short note that the video plays via YouTube/Vimeo, which may set cookies;
- an inert [`<lite-youtube>`](https://github.com/justinribeiro/lite-youtube) /
  [`<lite-vimeo>`](https://github.com/slightlyoff/lite-vimeo) element, whose library is only imported after
  consent: either consent given in your consent banner (through a consent adapter), or the click on the
  placeholder, which counts as consent for the videos **on that page only** (nothing is stored);
- once playing, privacy-friendlier players: `youtube-nocookie.com` with `modestbranding=2&rel=0`, Vimeo with
  `dnt=1`, unlisted Vimeo videos (with their `h=` hash) supported.

Requirements: PHP 8.1+, `silverstripe/framework` ^5.4 or ^6. No CMS dependency; no front-end build step.

## Install

```sh
composer require restruct/silverstripe-video-consent-gate
```

Then flush (`?flush=1`, or `vendor/bin/sake db:build --flush` on SS6, `vendor/bin/sake dev/build flush=1` on SS5).

## Use

In a template, from a YouTube or Vimeo URL (watch, share, embed, nocookie, shorts, playlist, vimeo.com page or
player URL):

```ss
$VideoGate($VideoURL, $Title)
```

From PHP:

```php
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use Restruct\Silverstripe\VideoConsentGate\View\VideoGate;

# From a URL; null when the URL is not a YouTube/Vimeo video
$html = VideoGate::forUrl('https://youtu.be/dQw4w9WgXcQ', ['title' => 'Intro', 'width' => 640, 'height' => 480]);

# From provider + id
$html = VideoGate::create()->render(VideoRef::vimeo('76979871', 'ab12cd34ef'));
```

`width`/`height` only set the aspect ratio (16:9 when left out). Rendering adds the gate script (an ES module) and
the stylesheet through `Requirements`; switch that off to bundle them yourself:

```yaml
Restruct\Silverstripe\VideoConsentGate\View\VideoGate:
  include_requirements: false
```

Content loaded later (AJAX) can be activated with `initVideoConsentGate(root)`, exported by
`client/dist/js/video-consent-gate.js`.

## Consent adapters

The gate asks a consent adapter whether consent is already given, and to call back when it is given later.

| `consent_adapter` | Behaviour |
|---|---|
| `none` (default)  | No consent platform: every video waits for its click-to-play placeholder. |
| `consent-studio`  | [consent.studio](https://consent.studio): loads the players once the configured category (default `marketing`) is granted, now or later in the banner. |
| `custom`          | Your own ES module, see below. |

```yaml
Restruct\Silverstripe\VideoConsentGate\View\VideoGate:
  consent_adapter: consent-studio
  # consent.studio categories: functional, analytics, marketing
  consent_category: marketing
```

The consent.studio adapter reads `window.consentStudio.api.consentState.has<Category>()` and listens on `window`
for `consent-studio__updated__granted__<category>` and `consent-studio__updated`. Because the banner is often
injected asynchronously (for instance by a tag manager), it polls for `window.consentStudio` every 250 ms for up to
15 s, then also hooks `consentStudio.lifecycle.deferUntilIntegrations()`. Sources: the consent.studio
[JavaScript API](https://learn.consent.studio/en/help/articles/11114257-javascript-api) and
[window events](https://learn.consent.studio/en/help/articles/10316000-javascript-window-events-overview) articles.

An unknown adapter name, or `custom` without a module, falls back to `none`: a configuration mistake never loads
players without consent.

### Writing an adapter

An adapter is an ES module whose default export takes `{ category }` and returns two functions:

```js
// app/client/js/my-cmp-adapter.js
export default function createAdapter({ category }) {
    return {
        // true when consent for the category is already known to be given
        hasConsent: () => !!window.MyCmp?.hasConsent(category),
        // call fn (once is enough) when consent is given later
        onConsent: (fn) => window.addEventListener('my-cmp:granted', fn),
    };
}
```

```yaml
Restruct\Silverstripe\VideoConsentGate\View\VideoGate:
  consent_adapter: custom
  adapter_module: 'app: client/js/my-cmp-adapter.js'
```

`client/dist/js/adapters/none.js` and `consent-studio.js` are the reference implementations.

## Output filter for raw iframes

YouTube/Vimeo iframes that editors paste into content (or that oEmbed inserted) bypass the gate. Two ways to gate
them, both leaving the stored content unchanged:

**Whole responses** (the usual choice): an HTTP middleware, registered by the module and **off by default**.

```yaml
Restruct\Silverstripe\VideoConsentGate\Filter\IframeFilterMiddleware:
  enabled: true
  # request paths it never touches (the CMS admin URL is added automatically)
  excluded_url_prefixes: [admin, dev]
```

It only rewrites `text/html` responses of front-end requests; JSON, XML, files, the CMS and dev tools pass through
untouched, and so does any HTML without a YouTube/Vimeo iframe, byte for byte. Each `<iframe>` whose `src` is a
YouTube (incl. nocookie, playlists) or Vimeo (incl. unlisted hash) embed becomes the gate, keeping its `title` and
its `width`/`height` aspect ratio; a paragraph that holds nothing but the iframe is replaced along with it. Every
other iframe, and anything inside `<script>`, `<style>`, `<textarea>`, `<noscript>` or `<template>`, is left
alone. Because the middleware runs after the page was rendered, it adds the gate stylesheet before `</head>` and
the script before `</body>` itself, unless the page already loads the gate script. Running it twice changes
nothing more.

**One field**: `$Content.VideoGated` in a template (an extension on `DBHTMLText`), or
`IframeRewriter::create()->rewrite($html)` from PHP.

The module does not replace the `HTMLText` field class, so it does not clash with modules that do.

## fromholdio/silverstripe-embedfield bridge

With [fromholdio/silverstripe-embedfield](https://github.com/fromholdio/silverstripe-embedfield) installed, its
`EmbedObject` gains `$VideoGate`: the stored video (`SourceURL`, else `URL`) through the gate, with its stored
`Title` and the aspect ratio from `Width`/`Height`. It returns nothing for non-video embeds, so a theme override of
`Fromholdio/EmbedField/Model/EmbedObject_video.ss` can be:

```ss
<% if $VideoGate %>$VideoGate<% else %>$EmbedHTML<% end_if %>
```

The stored `ThumbnailURL` is deliberately not used as the poster: it points at the provider's image host, so
showing it would contact the provider before consent. The poster endpoint fetches the same image server-side.

The bridge class has a file-level `class_exists` guard and its config an `Only: classexists` condition, so the
module works (and flushes) without embedfield installed.

## Poster endpoint

The placeholder's poster comes from `/videoposter/youtube/<id>` and `/videoposter/vimeo/<id>[?h=<hash>]` on your own
domain. The server fetches the image once, on first view, and caches it; the visitor's browser never contacts the
provider for it. YouTube: `i.ytimg.com` `maxresdefault`, falling back to `hqdefault` (not every video has the
former). Vimeo: the oEmbed API on `vimeo.com`, then its `thumbnail_url` on `*.vimeocdn.com`. Playlists have no
single poster and show a neutral placeholder. When no poster can be fetched, a neutral placeholder image is served
with a short cache lifetime.

| Config (`Restruct\Silverstripe\VideoConsentGate\Control\PosterController`) | Default |
|---|---|
| `url_segment` | `videoposter` |
| `max_age` (browser cache of a poster, s) | 604800 (7 days) |
| `failure_max_age` (browser cache of the placeholder, s) | 600 |
| `cache_ttl` (server cache of a poster, s) | 2592000 (30 days) |
| `failure_ttl` (server cache of a failed fetch, s) | 3600 |

| Config (`Restruct\Silverstripe\VideoConsentGate\Poster\PosterFetcher`) | Default |
|---|---|
| `max_bytes` | 2097152 (2 MB) |
| `connect_timeout` / `timeout` (s) | 3 / 5 |
| `allowed_mime_types` | `image/jpeg`, `image/png`, `image/webp` |

The cache is `Psr\SimpleCache\CacheInterface.VideoConsentGatePoster` (via `CacheFactory`), so it can be pointed
at any PSR-16 cache through the Injector. Nothing is stored in assets.

To move the endpoint, set `url_segment` and add a Director rule for it (the shipped rule for `videoposter` is in
the YAML block `videoconsentgate-routes`):

```yaml
---
Name: app-videoposter
After: '#videoconsentgate-routes'
---
Restruct\Silverstripe\VideoConsentGate\Control\PosterController:
  url_segment: 'media/poster'
SilverStripe\Control\Director:
  rules:
    'media/poster': 'Restruct\Silverstripe\VideoConsentGate\Control\PosterController'
```

### Security notes

The endpoint makes server-side requests on behalf of anonymous visitors, so it is built as an SSRF-sensitive
endpoint:

- **No URL comes from the request.** Only a provider name and an id do, validated against strict patterns
  (YouTube: 11 characters `[A-Za-z0-9_-]`; Vimeo: up to 12 digits, optional hash up to 32 alphanumerics) before
  anything is built. Anything else is a 404 without an upstream request.
- **Fixed hosts.** Upstream URLs are built on `i.ytimg.com` and `vimeo.com`. The only URL taken from a response,
  Vimeo's `thumbnail_url`, must be `https` on `*.vimeocdn.com`, without port or credentials.
- **DNS rebinding.** The host is resolved at request time and every returned address must be public: loopback,
  private, carrier-grade NAT, link-local (including the cloud metadata address), unique-local, multicast, reserved
  and documentation ranges are refused, as are IPv6 forms that embed such an IPv4 address. The request is then
  pinned to the checked address with `CURLOPT_RESOLVE`, so a second lookup cannot send it elsewhere. This pinning
  needs ext-curl (Guzzle's default handler when it is loaded); without it the address check still runs, but a
  rebinding window between check and connect remains.
- **No redirects** (a redirect could lead off the fixed hosts), connect and total timeouts, a size cap enforced
  while reading the body.
- **Images only.** The response must declare `image/jpeg`, `image/png` or `image/webp` *and* its bytes must sniff
  as one of those. SVG is never accepted. Responses carry `X-Content-Type-Options: nosniff` and a
  `Content-Security-Policy: default-src 'none'; sandbox`.
- **Bounded upstream load.** Failures are cached too (1 hour by default), so an invalid or removed video does not
  hit upstream on every view. The endpoint can still be used to make your server fetch posters for arbitrary valid
  ids; if that matters, rate-limit `/videoposter/` at the web server or CDN.

## Styling

`client/dist/css/video-consent-gate.css` is plain CSS built on custom properties (`--vcg-bg`, `--vcg-radius`,
`--vcg-button-bg`, `--vcg-note-bg`, ...): override them in your own stylesheet, or switch `include_requirements`
off and style `.vcg`, `.vcg__placeholder`, `.vcg__poster`, `.vcg__play`, `.vcg__note` yourself. Keep the
`data-vcg*` attributes in the markup if you override the template
(`templates/Restruct/Silverstripe/VideoConsentGate/View/VideoGate.ss`): the gate script relies on them.

## Translations

`lang/en.yml` and `lang/nl.yml`. Keys under `Restruct\Silverstripe\VideoConsentGate\View\VideoGate`: `PLAY`,
`PLAY_SHORT`, `NOTE` (with a `{provider}` placeholder).

## Known behaviour

- **iOS Safari needs a second tap.** It will not autoplay an embedded player with sound from a tap outside the
  player, so after the placeholder tap the player appears and needs one more tap. Building the iframe directly with
  autoplay was tried and did not avoid it.
- Consent withdrawn later in the banner does not unload players already loaded on the current page; the next page
  view is gated again.
- Without JavaScript the placeholder stays and the video does not play.
- Once consented, the players behave as their libraries do (lite-youtube fetches its own poster from `i.ytimg.com`,
  lite-vimeo uses Vimeo's oEmbed and CDN).

## Third-party code

Vendored, unmodified apart from a header comment and the removed `sourceMappingURL` line, loaded by dynamic
`import()` only after consent:

| Package | Version | Licence | Path |
|---|---|---|---|
| [@justinribeiro/lite-youtube](https://www.npmjs.com/package/@justinribeiro/lite-youtube) | 1.9.0 | MIT | `client/dist/vendor/lite-youtube/` |
| [@slightlyoff/lite-vimeo](https://www.npmjs.com/package/@slightlyoff/lite-vimeo) | 0.1.4 | MIT | `client/dist/vendor/lite-vimeo/` |

Both match the npm tarballs' published `sha512` integrity. lite-vimeo is patched at runtime by the gate script (the
unlisted-video hash for its thumbnail lookup, `dnt=1&autoplay=1` for the player), not in the vendored file.

## Licence

MIT, see [LICENSE](LICENSE). The vendored libraries keep their own MIT licences (LICENSE files next to them).
