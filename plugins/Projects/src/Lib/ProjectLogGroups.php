<?php
declare(strict_types=1);

namespace Projects\Lib;

use App\Model\Entity\Log;

/**
 * Entries of the project log for display: notes of the users one by one, entries written by the application (assigned
 * documents, changes of procedures) joined per day.
 */
class ProjectLogGroups
{
    /** Texts of the entries written by the application, as passed to the translation function. */
    private const AUTOMATIC = [
        'A new {0} has been assigned to this project. Document: {1}. Issue date: {2}.',
        'Authority case added: {0}',
        'Authority case updated: {0}. Changes: {1}',
        'Authority case deleted: {0}',
        'Procedure event updated: {0}. Changes: {1}',
        'Procedure event deleted: {0}. Event: {1}',
        'Ready for submission to UE',
        'Submission readiness revoked',
    ];

    /**
     * @param iterable<\App\Model\Entity\Log> $logs Entries, the newest first.
     * @return array<int, array{automatic: bool, logs: array<int, \App\Model\Entity\Log>}>
     */
    public static function group(iterable $logs): array
    {
        $entries = [];
        $automatic = [];
        foreach ($logs as $index => $log) {
            $day = $log->created ? $log->created->format('Y-m-d') : '';
            $isAutomatic = self::isAutomatic($log);
            // The entries of a day stand where the newest of them does.
            $key = $isAutomatic ? 'day ' . $day : 'log ' . $index;
            $entries[$key][] = $log;
            $automatic[$key] = $isAutomatic;
        }

        $groups = [];
        foreach ($entries as $key => $group) {
            $groups[] = ['automatic' => $automatic[$key], 'logs' => $group];
        }

        return $groups;
    }

    /**
     * Whether the application wrote the entry. Entries carry no mark, so they are known by the missing author, by the
     * link to the procedure or by their text.
     *
     * @param \App\Model\Entity\Log $log Entry.
     * @return bool
     */
    public static function isAutomatic(Log $log): bool
    {
        $html = (string)$log->descript;
        if (empty($log->user_id) || str_contains($html, '/projects-authorities/view/')) {
            return true;
        }

        return preg_match(self::pattern(), self::plain($html)) === 1;
    }

    /**
     * @return string Expression that matches the text of any automatic entry, translated or not.
     */
    private static function pattern(): string
    {
        $texts = [];
        foreach (self::AUTOMATIC as $text) {
            foreach ([$text, __d('projects', $text)] as $variant) {
                $quoted = preg_quote(self::plain($variant), '/');
                $texts[] = (string)preg_replace('/\\\\\{\d\\\\\}/', '.*', $quoted);
            }
        }

        return '/^(?:' . implode('|', array_unique($texts)) . ')$/us';
    }

    /**
     * @param string $html Html.
     * @return string Text on one line.
     */
    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}
