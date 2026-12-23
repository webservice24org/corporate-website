<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Inventory\ProductDescription;
use Tests\TestCase;

final class ProductDescriptionTest extends TestCase
{
    public function test_legacy_text_and_line_breaks_are_preserved_as_safe_html(): void
    {
        $html = app(ProductDescription::class)->html("First line\nPrice < 100 & more");
        $this->assertStringContainsString('First line', $html);
        $this->assertMatchesRegularExpression('/<br\s*\/?\s*>/i', $html);
        $this->assertStringContainsString('&lt;', $html);
        $this->assertStringContainsString('&amp;', $html);
    }

    public function test_html_is_sanitized_without_losing_normal_formatting(): void
    {
        $html = app(ProductDescription::class)->html(
            '<h2>Specifications</h2><p><strong>Important</strong></p><script>alert(1)</script><img src="/storage/products/editor/test.png" onerror="alert(2)">'
        );
        $this->assertStringContainsString('<h2>Specifications</h2>', $html);
        $this->assertStringContainsString('<strong>Important</strong>', $html);
        $this->assertStringNotContainsString('<script', strtolower($html));
        $this->assertStringNotContainsString('onerror=', strtolower($html));
        $this->assertSame('', app(ProductDescription::class)->html(null));
    }

    public function test_short_description_preserves_text_formatting_but_drops_media(): void
    {
        $formatter = app(ProductDescription::class);
        $html = $formatter->shortHtml('<p><strong>Safe</strong> &amp; <em>clear</em></p><img src="/storage/products/editor/a.png" onerror="alert(1)"><script>alert(2)</script><iframe src="https://example.com"></iframe>');
        $this->assertStringContainsString('<strong>Safe</strong>', $html);
        $this->assertStringContainsString('<em>clear</em>', $html);
        $this->assertStringNotContainsString('<img', strtolower($html));
        $this->assertStringNotContainsString('<script', strtolower($html));
        $this->assertStringNotContainsString('<iframe', strtolower($html));
        $this->assertStringNotContainsString('onerror=', strtolower($html));
        $this->assertStringContainsString('Safe & clear', $formatter->textFromHtml($html));
        $this->assertSame('A & B', $formatter->shortText('A & B'));
        $this->assertSame('', $formatter->shortHtml(null));
    }

    public function test_short_description_plain_excerpt_preserves_word_boundaries(): void
    {
        $this->assertSame("First\nSecond", app(ProductDescription::class)->shortText('<p>First</p><p>Second</p>'));
    }
}
