<?php
declare(strict_types=1);

namespace App\Lib;

use HTMLPurifier;
use HTMLPurifier_AttrDef_Enum;
use HTMLPurifier_Config;
use LogicException;

/**
 * Shared editor allowlist. Only email templates and campaigns need CSS classes
 * and recipient placeholders. Document descriptions support page breaks.
 */
final class HtmlSanitizer
{
    public const STYLES = [
        'text-align', 'vertical-align', 'text-decoration', 'line-height', 'color', 'background-color',
        'font-family', 'font-size', 'font-weight', 'font-style', 'width', 'max-width', 'height',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'border', 'border-collapse', 'border-color', 'border-spacing',
        'border-top', 'border-right', 'border-bottom', 'border-left',
    ];

    /**
     * @var array<int, \HTMLPurifier>
     */
    private static array $purifiers = [];

    /**
     * @param string $html Editor HTML.
     * @param bool $email Allow email-specific formatting.
     * @return string
     */
    public static function clean(string $html, bool $email = false): string
    {
        if (trim($html) === '') {
            return '';
        }

        $purifier = self::$purifiers[(int)$email] ??= self::createPurifier($email);

        return trim($purifier->purify($html));
    }

    /**
     * @param bool $email Allow email-specific formatting.
     * @return \HTMLPurifier
     */
    private static function createPurifier(bool $email): HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.AllowedElements', 'main,article,section,div,span,p,br,hr,strong,b,em,i,u,sub,sup,h1,h2,h3,'
            . 'blockquote,ul,ol,li,table,thead,tbody,tfoot,tr,th,td,a,img');
        $config->set('HTML.AllowedAttributes', ($email ? '*.class,' : '')
            . '*.style,ol.start,a.href,a.title,img.src,img.alt,img.width,'
            . 'img.height,table.width,table.border,table.cellpadding,table.cellspacing,th.colspan,th.rowspan,'
            . 'td.colspan,td.rowspan,td.align,td.valign,th.align,th.valign');
        $config->set('CSS.AllowedProperties', $email ? [...self::STYLES, 'float'] : self::STYLES);
        if (!$email) {
            $config->set('HTML.AllowedComments', ['pagebreak']);
        }
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $config->set('HTML.MaxImgLength', 2000);
        $config->set('AutoFormat.RemoveEmpty', false);
        $config->set('Cache.DefinitionImpl', null);

        $definition = $config->getHTMLDefinition(true)
            ?? throw new LogicException('The raw HTML definition is unavailable.');
        foreach (['main', 'article', 'section'] as $tag) {
            $definition->addElement($tag, 'Block', 'Flow', 'Common');
        }
        $definition->addAttribute('a', 'href', new EditorUri(false, $email));
        $definition->addAttribute('img', 'src', new EditorUri(true, $email));
        if ($email) {
            // Center images with block layout and automatic margins. Keep other display modes disabled.
            $css = $config->getCSSDefinition()
                ?? throw new LogicException('The CSS definition is unavailable.');
            $css->info['display'] = new HTMLPurifier_AttrDef_Enum(['block']);
        }

        return new HTMLPurifier($config);
    }
}
