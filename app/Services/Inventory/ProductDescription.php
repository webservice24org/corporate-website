<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use MicroWeb\TiptapEditor\Services\EditorHtmlSanitizer;

final class ProductDescription
{
    /**
     * Older descriptions were plain text. Preserve their literal text and line
     * breaks without a data migration; sanitize HTML from the rich editor.
     */
    public function html(?string $description): string
    {
        if ($description === null || trim($description) === '') {
            return '';
        }

        if (! preg_match('/<\/?[a-z][a-z0-9:-]*(?:\s|\/?>)/i', $description)) {
            $description = '<p>'.nl2br(htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false).'</p>';
        }

        return app(EditorHtmlSanitizer::class)->sanitize($description);
    }

    /** Restricted to text formatting: no media, tables or embedded content. */
    public function shortHtml(?string $description): string
    {
        $html = $this->html($description);

        return strip_tags($html, '<p><div><br><strong><b><em><i><u><s><strike><sub><sup><ul><ol><li><blockquote><hr><a><span><code><pre>');
    }

    /** Plain, decoded summary text for catalog cards and metadata. */
    public function shortText(?string $description): string
    {
        return $this->textFromHtml($this->shortHtml($description));
    }

    public function textFromHtml(string $html): string
    {
        $html = preg_replace('~<br\s*/?>|</(?:p|div|li|blockquote|pre)>~i', "\n", $html) ?? $html;

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
