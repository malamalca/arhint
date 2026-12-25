<?php
declare(strict_types=1);

namespace Documents\Model\Entity;

use App\Lib\HtmlSanitizer;

/** Clean edited descriptions before both the unsaved PDF preview and persistence. */
trait RichTextDescriptionTrait
{
    /**
     * @param string|null $value Description.
     * @return string|null
     */
    protected function _setDescript(?string $value): ?string
    {
        return $value === null ? null : str_replace("\r\n", "\n", HtmlSanitizer::clean($value));
    }
}
