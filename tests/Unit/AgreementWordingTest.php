<?php
namespace Tests\Unit;
use App\Services\Storefront\AgreementWording;
use PHPUnit\Framework\TestCase;
final class AgreementWordingTest extends TestCase
{
    public function test_plain_conversion_preserves_literal_html_and_line_breaks(): void
    {
        $this->assertSame('<p>&lt;script&gt;</p><p><br></p><p>Next</p>',AgreementWording::fromPlain("<script>\n\nNext"));
    }
    public function test_sanitized_render_preserves_formatting_and_escapes_token_values(): void
    {
        $html=AgreementWording::sanitize('<p style="text-align:justify;color:#123456;background-image:url(https://x.test)">Hello <strong>{partner}</strong></p><p>[[PAGE_BREAK]]</p><p><a href="javascript:alert(1)" onclick="evil()">Link</a><img src="https://x.test"><script>evil()</script>বাংলা</p>', ['{partner}'=>'<img src=x onerror=evil()>'],true);
        $this->assertStringContainsString('<strong>&lt;img src=x onerror=evil()&gt;</strong>',$html);
        $this->assertStringContainsString('style="text-align:justify;color:#123456"',$html);
        $this->assertStringContainsString('class="agreement-page-break"',$html);
        $this->assertStringContainsString('বাংলা',$html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('background-image', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('<script', $html);
    }
}
