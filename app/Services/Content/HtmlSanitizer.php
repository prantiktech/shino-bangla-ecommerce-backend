<?php

namespace App\Services\Content;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonySanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Cleans rich text written in the back office - product descriptions, pages -
 * before it is stored.
 *
 * The storefront renders this HTML as-is, so anything a staff account can
 * write reaches every shopper's browser. Formatting, links, images and tables
 * survive; scripts, event handlers, iframes, styles and `javascript:` links
 * do not.
 */
class HtmlSanitizer
{
    protected SymfonySanitizer $sanitizer;

    public function __construct()
    {
        $this->sanitizer = new SymfonySanitizer(
            (new HtmlSanitizerConfig)
                ->allowSafeElements()
                ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
                // https only in production. A development machine serves its
                // uploads over plain http (localhost), so allow that there.
                ->allowMediaSchemes(app()->isProduction() ? ['https'] : ['https', 'http'])
                ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
                ->withMaxInputLength(200_000),
        );
    }

    public function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        return $this->sanitizer->sanitize($html);
    }
}
