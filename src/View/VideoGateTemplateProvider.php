<?php

namespace Restruct\Silverstripe\VideoConsentGate\View;

use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\View\TemplateGlobalProvider;

/**
 * $VideoGate($URL, $Title) in any template: the consent gate for a YouTube/Vimeo URL, or nothing.
 */
class VideoGateTemplateProvider implements TemplateGlobalProvider
{
    public static function get_template_global_variables(): array
    {
        return [
            'VideoGate' => 'videoGate',
        ];
    }

    public static function videoGate(mixed $url = null, mixed $title = null): ?DBHTMLText
    {
        return VideoGate::forUrl(self::plain($url), ['title' => self::plain($title)]);
    }

    /**
     * Template arguments arrive as plain values or as DBField objects, depending on where they came from
     * (a literal, a record field) and on the framework version: take the raw value either way.
     */
    private static function plain(mixed $value): string
    {
        if (is_object($value) && method_exists($value, 'getValue')) {
            $value = $value->getValue();
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        return '';
    }
}
