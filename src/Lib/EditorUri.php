<?php
declare(strict_types=1);

namespace App\Lib;

use HTMLPurifier_AttrDef_URI;

/** Allow web images, links and, in emails, supported merge fields. */
final class EditorUri extends HTMLPurifier_AttrDef_URI
{
    /**
     * @param bool $image Is the attribute an image source?
     * @param bool $email Is this a marketing email?
     */
    public function __construct(bool $image, private bool $email)
    {
        parent::__construct($image);
        $this->required = $image;
    }

    /**
     * @param string $uri Raw attribute.
     * @param \HTMLPurifier_Config $config Purifier configuration.
     * @param \HTMLPurifier_Context $context Current token context.
     * @return string|false
     */
    public function validate($uri, $config, $context): string|false
    {
        if ($this->email && !$this->embedsResource && $uri === '{{unsubscribe_url}}') {
            return $uri;
        }

        $url = parent::validate($uri, $config, $context);
        if (!is_string($url)) {
            return false;
        }
        $web = preg_match('~^https?://[^/?#]+~i', $url);
        if (!$web && ($this->embedsResource || !preg_match('~^(mailto:|tel:|#)~i', $url))) {
            return false;
        }

        if (!$this->email) {
            return $url;
        }

        // HTML Purifier percent-encodes braces. Only restore known merge fields.
        return strtr($url, [
            '%7B%7Bemail%7D%7D' => '{{email}}',
            '%7B%7Bname%7D%7D' => '{{name}}',
            '%7B%7Bsubject%7D%7D' => '{{subject}}',
        ]);
    }
}
