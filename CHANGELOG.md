# Changelog

All notable changes to this module. The format follows [Keep a Changelog](https://keepachangelog.com/), versions
follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.0] - 2026-12-01

New config (`IframeFilterMiddleware.add_missing_assets`, `VideoGate.template_asset_fallback`), and
the middleware now acts by default on pages with cached gate markup.

### Fixed

- Gate markup served from a cache (core's embed shortcode cache, `<% cached %>` blocks, static or full-page caches)
  showed an unstyled placeholder with a dead play button: `VideoGate` did not run in that request, so
  `Requirements` added no script or stylesheet. Two safety nets, both on by default (README, "Cached gate markup"):
  - `IframeFilterMiddleware` adds the stylesheet and/or script to a front-end HTML document that contains a gate
    but does not load them, whether or not its iframe rewriting is enabled. New config `add_missing_assets`
    (default `true`), separate from `enabled` (iframe rewriting, still off by default).
  - The gate markup carries a module script tag and the stylesheet URL (`data-vcg-css`); the gate script adds the
    stylesheet when the page has none. New config `VideoGate.template_asset_fallback` (default `true`). Link-out
    placeholders carry only `data-vcg-css`.

### Changed

- The middleware adds the stylesheet and the script each only when that one is missing (it used to skip both when
  the page loaded the script), and to a page with only link-out placeholders only the stylesheet.
- The middleware leaves HEAD requests and body-less or redirect responses (1xx, 204, 3xx) alone.

## [0.1.0] - 2026-11-26

### Added

- Poster endpoint (`/videoposter/youtube|vimeo/<id>`): server-side fetch from fixed hosts, strict ids, no redirects,
  timeouts, size cap, mime check, DNS-rebinding guard (public addresses only, connection pinned), PSR-16 cache,
  neutral placeholder on failure.
- Gate markup and `$VideoGate(url, title)` template helper / `VideoGate` PHP API: click-to-play placeholder with
  self-hosted poster, youtube-nocookie and Vimeo `dnt=1`, unlisted Vimeo hash.
- Gate script (ES module) with consent adapters `none` (default), `consent-studio`, and custom modules.
- Opt-in response middleware rewriting raw YouTube/Vimeo iframes in front-end HTML into the gate, plus
  `$Field.VideoGated` for per-field use.
- Bridge for fromholdio/silverstripe-embedfield's `EmbedObject` (`$VideoGate`).
- English and Dutch strings; overridable plain CSS.
- Vendored @justinribeiro/lite-youtube 1.9.0 and @slightlyoff/lite-vimeo 0.1.4 (MIT), patched at runtime to build
  the player iframe with DOM APIs (no attribute injection through video titles).
- Poster links are signed (`s=`, HMAC-SHA256); unsigned or wrongly signed requests get the placeholder. Secret:
  config, `SS_VIDEO_CONSENT_GATE_SECRET`, else a random secret stored in the database (`VideoConsentGate_Secret`).
- Iframe filter: single-pass, browser-like tokenizer (comments, raw-text elements, unquoted values, `/` between
  attributes), browser-style URL repair, fails closed for any iframe mentioning YouTube/Vimeo.
- Poster fetch over raw ext-curl: connection pinned to the checked address, https only, no proxy, no redirects,
  timeouts, size cap while reading; fails closed without ext-curl.
- Posters cached in a plain filesystem cache under `TEMP_PATH/video-consent-gate`.
- Start times (`t=`, `start=`, `#t=`) are kept; YouTube/Vimeo iframes the players cannot show become a link-out
  placeholder.
- Titles are cleaned for attributes and converted to UTF-8.
