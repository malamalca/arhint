<?php
declare(strict_types=1);

namespace Marketing\Lib;

use Marketing\Model\Entity\MarketingCampaign;
use Marketing\Model\Entity\MarketingTemplate;

/**
 * Builds the HTML and text of a campaign e-mail for one recipient.
 *
 * The content of the campaign goes into {{content}} of the template. Placeholders: {{name}}, {{email}},
 * {{subject}}, {{unsubscribe_url}}. A template without {{unsubscribe_url}} gets a footer with the link,
 * since bulk senders must offer a visible way to unsubscribe.
 */
class CampaignRenderer
{
    /**
     * Placeholder of the unsubscribe link; kept out of click tracking.
     */
    public const UNSUBSCRIBE = '{{unsubscribe_url}}';

    /**
     * @param \Marketing\Model\Entity\MarketingCampaign $campaign Campaign.
     * @param \Marketing\Model\Entity\MarketingTemplate|null $template Template.
     */
    public function __construct(
        private MarketingCampaign $campaign,
        private ?MarketingTemplate $template = null,
    ) {
        if ($campaign->template_body !== null) {
            $this->template = new MarketingTemplate([
                'body' => $campaign->template_body,
                'styles' => $campaign->template_styles,
            ]);
        }
    }

    /**
     * Body of the e-mail before the recipient is known: template and content merged.
     *
     * @return string
     */
    public function body(): string
    {
        $content = (string)$this->campaign->content;
        $body = trim((string)$this->template?->body);
        $html = $body === '' ? $content : str_replace('{{content}}', $content, $body);

        if (!str_contains($html, self::UNSUBSCRIBE)) {
            $html .= sprintf(
                '<p style="font-size:12px;color:#777777;text-align:center;margin-top:24px">'
                . '<a href="%s" style="color:#777777">%s</a></p>',
                self::UNSUBSCRIBE,
                h(__d('marketing', 'Unsubscribe')),
            );
        }

        return $html;
    }

    /**
     * Distinct URLs of the links that can be tracked, in the order of the body.
     *
     * @return array<string>
     */
    public function trackableUrls(): array
    {
        $urls = [];
        $this->replaceLinks($this->body(), function (string $url) use (&$urls): ?string {
            $urls[$url] = $url;

            return null;
        });

        return array_values($urls);
    }

    /**
     * HTML document and text of the e-mail for one recipient.
     *
     * @param array{name?: string|null, email: string} $recipient Recipient.
     * @param string $unsubscribeUrl URL to unsubscribe.
     * @param callable(string): ?string|null $trackUrl Tracked URL of a link URL; null: links stay as they are.
     * @return array{html: string, text: string}
     */
    public function render(array $recipient, string $unsubscribeUrl, ?callable $trackUrl = null): array
    {
        $body = $this->body();
        if ($trackUrl !== null) {
            $body = $this->replaceLinks($body, $trackUrl);
        }

        $values = [
            '{{name}}' => h((string)($recipient['name'] ?? '')),
            '{{email}}' => h($recipient['email']),
            '{{subject}}' => h($this->subject($recipient)),
            self::UNSUBSCRIBE => h($unsubscribeUrl),
        ];
        $body = strtr($body, $values);

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . h($this->subject($recipient)) . '</title>'
            . (trim((string)$this->template?->styles) !== ''
                ? '<style>' . str_replace('</style', '', (string)$this->template?->styles) . '</style>'
                : '')
            . '</head><body>' . $body . '</body></html>';

        return ['html' => $html, 'text' => self::toText($body)];
    }

    /**
     * Subject for one recipient; {{name}} and {{email}} are replaced.
     *
     * @param array{name?: string|null, email: string} $recipient Recipient.
     * @return string
     */
    public function subject(array $recipient): string
    {
        return trim(strtr($this->campaign->subject, [
            '{{name}}' => (string)($recipient['name'] ?? ''),
            '{{email}}' => $recipient['email'],
        ]));
    }

    /**
     * Calls $replace for the URL of every trackable link and puts its result, if any, in the href.
     *
     * Trackable are http(s) links without placeholders; mailto:, tel:, anchors and the unsubscribe link are not.
     *
     * @param string $html HTML.
     * @param callable(string): ?string $replace New URL of a URL; null keeps it.
     * @return string
     */
    public function replaceLinks(string $html, callable $replace): string
    {
        return (string)preg_replace_callback(
            '/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is',
            function (array $m) use ($replace): string {
                $url = html_entity_decode(trim($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('#^https?://#i', $url) || str_contains($url, '{{')) {
                    return $m[0];
                }
                $new = $replace($url);

                return $new === null ? $m[0] : $m[1] . $m[2] . h($new) . $m[2];
            },
            $html,
        );
    }

    /**
     * Plain text of HTML: paragraphs and line breaks kept, links as "text (URL)".
     *
     * @param string $html HTML.
     * @return string
     */
    public static function toText(string $html): string
    {
        $text = (string)preg_replace('#<(style|script|head)\b.*?</\1>#is', '', $html);
        $text = (string)preg_replace_callback(
            '/<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
            function (array $m): string {
                $label = trim(strip_tags($m[3]));
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return $label === '' || $label === $url ? $url : $label . ' (' . $url . ')';
            },
            $text,
        );
        $text = (string)preg_replace('#<br\s*/?>#i', "\n", $text);
        $text = (string)preg_replace('#</(p|div|h[1-6]|tr|table|ul|ol)>#i', "\n\n", $text);
        $text = (string)preg_replace('#<li\b[^>]*>#i', '- ', $text);
        $text = (string)preg_replace('#</li>#i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string)preg_replace('/[ \t]+/', ' ', $text);
        // Spacer cells of templates hold only a no-break space (C2 A0 in UTF-8).
        $text = (string)preg_replace('/(?: |\xC2\xA0)*(?:\n|\z)(?: |\xC2\xA0)*/', "\n", $text);
        $text = (string)preg_replace('/\A(?: |\xC2\xA0)+/', '', $text);
        $text = (string)preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }
}
