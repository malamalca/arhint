<?php
declare(strict_types=1);

namespace App\Test\TestCase\Lib;

use App\Lib\HtmlSanitizer;
use Documents\Model\Entity\Document;
use Documents\Model\Entity\Invoice;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    /**
     * @return void
     */
    public function testDescriptions(): void
    {
        $html = '<h2>Čas</h2><p></p><p>m<sup>2</sup> H<sub>2</sub>O</p><!-- pagebreak -->';
        foreach ([new Document(), new Invoice()] as $document) {
            $document->descript = $html . '<script>bad()</script>';
            $this->assertSame($html, $document->descript);
            $document->descript = null;
            $this->assertNull($document->descript);
        }
    }

    /**
     * @return void
     */
    public function testRemoveActiveContentAndUntrustedResources(): void
    {
        $html = '<p onclick="bad()" style="text-align:right;position:fixed;background-image:url(bad)">OK</p>'
            . '<a href="java&#x73;cript:bad">link</a><script>bad()</script><iframe src="bad"></iframe>'
            . '<img src="file:///bad"><img src="data:image/png;base64,abc"><img src="//example.org/a.png">';
        foreach ([true, false] as $email) {
            $clean = HtmlSanitizer::clean($html, $email);
            $this->assertSame('<p style="text-align:right;">OK</p><a>link</a>', $clean);
        }
    }

    /**
     * @return void
     */
    public function testEmailImageAlignment(): void
    {
        $image = '<img src="https://example.org/a.png" alt="a" width="120" height="60"'
            . ' style="display:block;margin:8px auto;" />';
        $this->assertSame($image, HtmlSanitizer::clean($image, email: true));
        $this->assertStringNotContainsString('display:', HtmlSanitizer::clean($image));
        $this->assertStringNotContainsString('display:', HtmlSanitizer::clean('<p style="display:none">A</p>', true));
    }

    /**
     * @return void
     */
    public function testEmailPlaceholdersAndLayout(): void
    {
        $html = '<div class="wrap"><table style="width:100%;max-width:640px;margin:0 auto;" cellpadding="4"'
            . ' cellspacing="2"><tbody><tr><td colspan="2" style="padding:10px;vertical-align:bottom;">'
            . '{{content}}</td></tr></tbody></table><a href="{{unsubscribe_url}}">Odjava</a>'
            . '<a href="https://example.com/a?name={{name}}&amp;email={{email}}">Profile</a></div>';
        $this->assertSame($html, HtmlSanitizer::clean($html, email: true));
        $this->assertStringNotContainsString('class=', HtmlSanitizer::clean($html));
        $this->assertStringNotContainsString('{{unsubscribe_url}}', HtmlSanitizer::clean($html));
    }
}
