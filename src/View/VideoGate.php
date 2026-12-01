<?php

namespace Restruct\Silverstripe\VideoConsentGate\View;

use Restruct\Silverstripe\VideoConsentGate\Control\PosterController;
use Restruct\Silverstripe\VideoConsentGate\Model\VideoRef;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\View\Requirements;

/**
 * Renders the consent gate for one video: a click-to-play placeholder (self-hosted poster, play button, a note
 * naming the provider) and the inert <lite-youtube>/<lite-vimeo> element the gate script activates after consent.
 *
 * PHP:      VideoGate::forUrl('https://youtu.be/...', ['title' => '...'])
 *           VideoGate::create()->render(VideoRef::vimeo('76979871', 'ab12cd34ef'))
 * Template: $VideoGate($VideoURL, $Title)   (see VideoGateTemplateProvider)
 */
class VideoGate
{
    use Injectable;
    use Configurable;

    /**
     * Consent adapter for the gate script: 'none' (click-to-play only), 'consent-studio', or 'custom' together
     * with adapter_module. An unknown value falls back to 'none', so a typo never loads players without consent.
     */
    private static string $consent_adapter = 'none';

    /**
     * Consent category the adapter checks (consent.studio: functional, analytics or marketing)
     */
    private static string $consent_category = 'marketing';

    /**
     * Module resource of a custom adapter (ES module), e.g. 'app: client/js/my-cmp-adapter.js'.
     * Used when consent_adapter is 'custom'.
     */
    private static string $adapter_module = '';

    /**
     * Built-in adapters, by name, as files next to the gate script (client/dist/js/adapters/<name>.js)
     */
    private static array $builtin_adapters = ['none', 'consent-studio'];

    /**
     * Add the gate script and stylesheet through Requirements. Switch off to bundle them yourself.
     */
    private static bool $include_requirements = true;

    /**
     * Put a module script tag and the stylesheet URL (data-vcg-css) in the gate markup itself, so gate HTML served
     * from a cache (where this class does not run and Requirements adds nothing) still gets its assets: the script
     * loads the stylesheet when the page has none. Browsers run a module once per URL, so the extra tags are
     * harmless when Requirements loads the script too. Only with include_requirements on, and not for gates
     * rendered with 'requirements' => false (the caller handles the assets).
     */
    private static bool $template_asset_fallback = true;

    private static string $script = 'restruct/silverstripe-video-consent-gate:client/dist/js/video-consent-gate.js';

    private static string $stylesheet = 'restruct/silverstripe-video-consent-gate:client/dist/css/video-consent-gate.css';

    /**
     * lite-youtube "params" (player URL parameters once playing)
     */
    private static string $youtube_params = 'modestbranding=2&rel=0';

    /**
     * lite-youtube poster quality, used by the element itself after consent
     */
    private static string $youtube_poster_quality = 'maxresdefault';

    private static string $template = 'Restruct\\Silverstripe\\VideoConsentGate\\View\\VideoGate';

    /**
     * Gate for a YouTube/Vimeo URL; null when the URL is not one this module recognises.
     *
     * @param array{title?: string, width?: int|string, height?: int|string, poster?: string} $options
     */
    public static function forUrl(?string $url, array $options = []): ?DBHTMLText
    {
        $ref = VideoRef::fromUrl((string) $url);

        return $ref ? static::create()->render($ref, $options) : null;
    }

    /**
     * @param array{title?: string, width?: int|string, height?: int|string, poster?: string, requirements?: bool} $options
     *   title: shown to screen readers and by the player; width/height: aspect ratio; poster: own image URL
     *   instead of the poster endpoint (must be same-site to keep the no-request-before-consent promise);
     *   requirements: false to skip adding the script/stylesheet (the caller adds them)
     */
    public function render(VideoRef $ref, array $options = []): DBHTMLText
    {
        $title = static::cleanTitle((string) ($options['title'] ?? ''));
        $provider = $ref->providerLabel();

        $poster = $options['poster'] ?? null;
        if ($poster === null && !$ref->isPlaylist()) {
            $poster = PosterController::posterLink($ref->provider, (string) $ref->id, $ref->hash);
        }

        $adapter = $this->adapterConfig();
        # ArrayData moved from SilverStripe\View (5) to SilverStripe\Model (6)
        $arrayData = class_exists('SilverStripe\\Model\\ArrayData') ? 'SilverStripe\\Model\\ArrayData' : 'SilverStripe\\View\\ArrayData';
        $data = $arrayData::create([
            'Provider' => $ref->provider,
            'IsVimeo' => $ref->provider === VideoRef::VIMEO,
            'VideoID' => $ref->id,
            'VideoHash' => $ref->hash,
            'Start' => $ref->start,
            'PlaylistID' => $ref->playlistId,
            'Title' => $title,
            'PosterURL' => $poster ?: null,
            'RatioStyle' => $this->ratioStyle($options['width'] ?? null, $options['height'] ?? null),
            'YouTubeParams' => static::config()->get('youtube_params'),
            'PosterQuality' => static::config()->get('youtube_poster_quality'),
            'Adapter' => $adapter['adapter'],
            'AdapterCategory' => $adapter['category'] ?? null,
            'AdapterURL' => $adapter['url'] ?? null,
            'PlayLabel' => _t(self::class . '.PLAY', 'Play video'),
            'PlayShort' => _t(self::class . '.PLAY_SHORT', 'Play'),
            'Note' => _t(
                self::class . '.NOTE',
                'This video is played via {provider}. {provider} may set cookies.',
                ['provider' => $provider]
            ),
        ] + $this->assetFallback($options));

        if (($options['requirements'] ?? true) && static::config()->get('include_requirements')) {
            $this->includeRequirements();
        }

        return $data->renderWith(static::config()->get('template'));
    }

    /**
     * Placeholder for a YouTube/Vimeo embed the lite players cannot show (a channel live stream, a Vimeo event, a
     * URL this module does not parse): the same placeholder and note, with a link to the provider instead of a
     * player. Nothing is loaded before the visitor follows the link. Without a usable provider link (srcdoc,
     * look-alike host) the placeholder only shows the note.
     *
     * @param string $provider VideoRef::YOUTUBE or VideoRef::VIMEO
     * @param array{title?: string, width?: int|string, height?: int|string} $options
     */
    public function renderExternal(?string $url, string $provider, array $options = []): DBHTMLText
    {
        # Only a rebuilt link on a provider host; otherwise the placeholder has no link at all
        $url = $url === null ? null : VideoRef::providerLinkUrl($url);
        $label = $provider === VideoRef::VIMEO ? 'Vimeo' : 'YouTube';
        $arrayData = class_exists('SilverStripe\\Model\\ArrayData') ? 'SilverStripe\\Model\\ArrayData' : 'SilverStripe\\View\\ArrayData';
        $data = $arrayData::create([
            'Provider' => $provider,
            'URL' => $url,
            'Title' => static::cleanTitle((string) ($options['title'] ?? '')),
            'RatioStyle' => $this->ratioStyle($options['width'] ?? null, $options['height'] ?? null),
            'WatchLabel' => _t(self::class . '.WATCH_ON', 'Watch on {provider}', ['provider' => $label]),
            'NewWindow' => _t(self::class . '.NEW_WINDOW', 'opens in a new window'),
            'Note' => _t(
                self::class . '.NOTE',
                'This video is played via {provider}. {provider} may set cookies.',
                ['provider' => $label]
            ),
        # Only the stylesheet URL, no script tag: nothing in a link-out placeholder may load anything (src=), and
        # the gate script ignores it. A gate script elsewhere on the page, or the middleware, adds the stylesheet.
        ] + array_intersect_key($this->assetFallback($options), ['FallbackStylesheetURL' => true]));
        if (($options['requirements'] ?? true) && static::config()->get('include_requirements')) {
            # Only the stylesheet is needed; the gate script ignores link-out placeholders
            Requirements::css(static::config()->get('stylesheet'));
        }

        return $data->renderWith(static::config()->get('template') . 'External');
    }

    /**
     * A title safe to hand to the player libraries: valid UTF-8 (Windows-1252 assumed for anything else), no
     * control characters, and no double quotes or angle brackets. The libraries read the attribute back decoded
     * and build HTML from it; the gate script patches that, and this is the second layer. A double quote becomes
     * a single quote, < and > are dropped.
     */
    public static function cleanTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            $title = mb_convert_encoding($title, 'UTF-8', 'Windows-1252');
        }
        $title = str_replace(['"', '<', '>'], ["'", '', ''], $title);
        $title = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $title);
        $title = (string) preg_replace('/\s+/u', ' ', $title);

        return trim($title);
    }

    /**
     * Adapter settings handed to the gate script (as data attributes on each gate)
     *
     * @return array{adapter: string, category?: string, url?: string}
     */
    public function adapterConfig(): array
    {
        $name = (string) static::config()->get('consent_adapter');
        $category = (string) static::config()->get('consent_category');
        # Goes into an attribute and into a JS event name: keep it to a plain identifier
        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $category)) {
            $category = 'marketing';
        }

        if ($name === 'custom') {
            $module = (string) static::config()->get('adapter_module');
            $url = $module !== '' ? ModuleResourceLoader::resourceURL($module) : null;
            if ($url) {
                return ['adapter' => 'custom', 'category' => $category, 'url' => $url];
            }

            return ['adapter' => 'none'];
        }

        if ($name === 'none' || !in_array($name, (array) static::config()->get('builtin_adapters'), true)) {
            return ['adapter' => 'none'];
        }

        return ['adapter' => $name, 'category' => $category];
    }

    /**
     * Template fallback for gate HTML served from a cache: the gate script URL (a module script tag in the gate)
     * and the stylesheet URL (data-vcg-css, which the script loads when the page does not link it). The same URLs
     * Requirements uses, so the browser fetches and runs each once. Empty when the fallback is off.
     *
     * @return array{FallbackScriptURL?: string, FallbackStylesheetURL?: string}
     */
    protected function assetFallback(array $options): array
    {
        if (!($options['requirements'] ?? true)
            || !static::config()->get('include_requirements')
            || !static::config()->get('template_asset_fallback')
        ) {
            return [];
        }
        $script = (string) ModuleResourceLoader::resourceURL((string) static::config()->get('script'));
        $stylesheet = (string) ModuleResourceLoader::resourceURL((string) static::config()->get('stylesheet'));
        if ($script === '' || $stylesheet === '') {
            return [];
        }

        return ['FallbackScriptURL' => $script, 'FallbackStylesheetURL' => $stylesheet];
    }

    public function includeRequirements(): void
    {
        Requirements::css(static::config()->get('stylesheet'));
        Requirements::javascript(static::config()->get('script'), ['type' => 'module']);
    }

    /**
     * Inline aspect ratio, only when it is not the default 16:9
     */
    protected function ratioStyle(mixed $width, mixed $height): ?string
    {
        $w = is_numeric($width) ? (int) $width : 0;
        $h = is_numeric($height) ? (int) $height : 0;
        if ($w <= 0 || $h <= 0 || $w > 10000 || $h > 10000 || abs($w / $h - 16 / 9) < 0.01) {
            return null;
        }

        return "--vcg-ratio: {$w} / {$h}";
    }
}
