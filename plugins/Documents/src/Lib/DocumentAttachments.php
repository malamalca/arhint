<?php
declare(strict_types=1);

namespace Documents\Lib;

final class DocumentAttachments
{
    /** Preserve each attachment, including names that collide on case-insensitive systems. */
    public static function uniqueName(array $attachments, string $name): string
    {
        $used = array_fill_keys(array_map('mb_strtolower', array_keys($attachments)), true);
        $dot = strrpos($name, '.');
        $stem = $dot ? substr($name, 0, $dot) : $name;
        $extension = $dot ? substr($name, $dot) : '';
        $candidate = $name;
        $suffix = 2;
        while (isset($used[mb_strtolower($candidate)])) {
            $candidate = $stem . ' (' . $suffix++ . ')' . $extension;
        }

        return $candidate;
    }
}
