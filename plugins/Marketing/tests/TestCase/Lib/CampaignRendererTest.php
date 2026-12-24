<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use Marketing\Lib\CampaignRenderer;
use Marketing\Lib\Tags;
use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingTemplate;
use Marketing\Model\Table\MarketingSubscribersTable;

/**
 * Template, placeholders, link tracking and text of campaign e-mails.
 */
class CampaignRendererTest extends TestCase
{
    /**
     * @return \Marketing\Model\Entity\MarketingCampaign
     */
    private function campaign(): MarketingCampaign
    {
        return new MarketingCampaign([
            'subject' => 'Hi {{name}}',
            'content' => '<p>Dear {{name}} &lt;{{email}}&gt;</p>'
                . '<p><a href="https://example.com/?a=1&amp;b=2">One</a> <a href=\'https://example.com/two\'>Two</a>'
                . ' <a href="mailto:x@example.com">Mail</a> <a href="#top">Top</a></p>',
        ]);
    }

    /**
     * @return void
     */
    public function testInvalidImageReferencesAndRecipientText(): void
    {
        $campaign = $this->campaign();
        $campaign->content = '{{cid:brief.pdf}} {{cid:cover.png;width=2001}} {{name}}';
        $files = [
            'brief.pdf' => ['id' => 'pdf', 'mimetype' => 'application/pdf'],
            'cover.png' => ['id' => 'png', 'mimetype' => 'image/png'],
        ];
        $renderer = new CampaignRenderer($campaign, null, $files);
        $this->assertStringContainsString('brief.pdf', $renderer->warning());
        $this->assertStringContainsString('cover.png', $renderer->warning());
        $html = $renderer->render(['email' => 'a@example.com', 'name' => '{{cid:cover.png}}'], '#')['html'];
        $this->assertStringNotContainsString('<img', $html);
        $this->assertSame($files, $renderer->attachments());
    }

    /**
     * @return void
     */
    public function testTemplateAndPlaceholders(): void
    {
        $template = new MarketingTemplate([
            'body' => '<div>{{content}}<a href="{{unsubscribe_url}}">Odjava</a></div>',
            'styles' => 'p { color: red; }',
        ]);
        $renderer = new CampaignRenderer($this->campaign(), $template);
        $out = $renderer->render(['email' => 'ana@example.com', 'name' => 'Ana <b>'], 'https://x.test/u/1');

        $this->assertStringContainsString('<title>Hi Ana &lt;b&gt;</title>', $out['html']);
        $this->assertStringContainsString('<style>p { color: red; }</style>', $out['html']);
        $this->assertStringContainsString('Dear Ana &lt;b&gt; &lt;ana@example.com&gt;', $out['html']);
        $this->assertStringContainsString('<a href="https://x.test/u/1">Odjava</a></div>', $out['html']);
        // The template has its own unsubscribe link, so no footer is added.
        $this->assertSame(1, substr_count($out['html'], 'https://x.test/u/1'));
        $this->assertSame('Hi Ana <b>', $renderer->subject(['email' => 'ana@example.com', 'name' => 'Ana <b>']));
    }

    /**
     * @return void
     */
    public function testFooterWithoutUnsubscribePlaceholder(): void
    {
        $out = (new CampaignRenderer($this->campaign()))->render(['email' => 'a@example.com'], 'https://x.test/u/1');
        $this->assertStringContainsString('<a href="https://x.test/u/1" style="color:#777777">', $out['html']);
    }

    /**
     * @return void
     */
    public function testTrackedLinks(): void
    {
        $renderer = new CampaignRenderer($this->campaign());
        $this->assertSame(['https://example.com/?a=1&b=2', 'https://example.com/two'], $renderer->trackableUrls());

        $out = $renderer->render(
            ['email' => 'a@example.com'],
            'https://x.test/u/1',
            fn(string $url) => $url === 'https://example.com/two' ? null : 'https://x.test/c/' . md5($url) . '?q=1&r=2',
        );
        $this->assertStringContainsString('href="https://x.test/c/' . md5('https://example.com/?a=1&b=2') . '?q=1&amp;r=2"', $out['html']);
        $this->assertStringContainsString("href='https://example.com/two'", $out['html']);
        $this->assertStringContainsString('href="mailto:x@example.com"', $out['html']);
        $this->assertStringContainsString('href="#top"', $out['html']);
        // The unsubscribe link is never tracked.
        $this->assertStringContainsString('href="https://x.test/u/1"', $out['html']);
    }

    /**
     * @return void
     */
    public function testText(): void
    {
        $text = CampaignRenderer::toText(
            '<style>p{}</style><h1>Title</h1><p>Line&nbsp;one<br>two</p><ul><li>a</li><li>b</li></ul>'
            . '<p><a href="https://example.com/?a=1&amp;b=2">Link</a> <a href="https://e.com">https://e.com</a></p>',
        );
        $this->assertSame(
            "Title\n\nLine\u{a0}one\ntwo\n\n- a\n- b\n\nLink (https://example.com/?a=1&b=2) https://e.com",
            $text,
        );

        // Templates from a form have CRLF line ends and spacer cells with a no-break space.
        $html = "<table>\n<tr>\n<td>&nbsp;</td>\n</tr>\n</table>\n<p>A</p>\n<table>\n<tr>\n<td> &nbsp; </td>\n</tr>\n"
            . "</table>\n\n<p>B&nbsp;</p>\n<p>&nbsp;</p>";
        $this->assertSame("A\n\nB", CampaignRenderer::toText($html));
        $this->assertSame("A\n\nB", CampaignRenderer::toText(str_replace("\n", "\r\n", $html)));
    }

    /**
     * @return void
     */
    public function testTagsAndCsv(): void
    {
        $this->assertSame(['a b', 'news', 'vip'], Tags::toList(' VIP; news,,a   b , news'));
        $this->assertSame([], Tags::toList(' , '));

        $rows = MarketingSubscribersTable::parseCsv("\xEF\xBB\xBFemail;name;tags\nana@example.com;Ana;news,vip\n\n"
            . "\"bojan@example.com\";;\nnot-an-email;x;y\n");
        $this->assertSame([
            ['email' => 'ana@example.com', 'name' => 'Ana', 'tags' => 'news,vip'],
            ['email' => 'bojan@example.com', 'name' => null, 'tags' => ''],
        ], $rows);
    }
}
