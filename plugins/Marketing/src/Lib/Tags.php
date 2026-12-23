<?php
declare(strict_types=1);

namespace Marketing\Lib;

/**
 * Convert tag names from forms, MCP and CSV to canonical names.
 */
class Tags
{
    /**
     * Tags as a sorted list without duplicates.
     *
     * @param array<string>|string|null $tags Tags in any form.
     * @return array<string>
     */
    public static function toList(array|string|null $tags): array
    {
        if ($tags === null) {
            return [];
        }
        $parts = is_array($tags) ? $tags : preg_split('/[,;]+/', $tags);
        $list = [];
        foreach ((array)$parts as $tag) {
            $tag = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', (string)$tag)));
            if ($tag !== '') {
                $list[$tag] = $tag;
            }
        }
        sort($list);

        return $list;
    }
}
