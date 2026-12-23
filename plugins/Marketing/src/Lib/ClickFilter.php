<?php
declare(strict_types=1);

namespace Marketing\Lib;

/**
 * Classify individual requests, never the subscriber or IP address.
 */
class ClickFilter
{
    // Rule weights, not probabilities. Only the two strongest signals exclude a click.
    private const SCORES = [
        'automated_client' => 100,
        'repeated_scan' => 90,
        'rapid_links' => 40,
        'missing_agent' => 20,
    ];

    /**
     * @param string $agent User-Agent.
     * @return string|null
     */
    public static function agentReason(string $agent): ?string
    {
        if (trim($agent) === '') {
            return 'missing_agent';
        }

        $pattern = '~\b(?:python-requests|python-urllib|curl|wget|Googlebot|bingbot|Slackbot|facebookexternalhit)/~i';

        return preg_match($pattern, $agent) ? 'automated_client' : null;
    }

    /**
     * @param string|null $reason Matched rule.
     * @return array{is_bot: bool, bot_score: int, bot_reason: string|null}
     */
    public static function fields(?string $reason): array
    {
        $score = $reason === null ? 0 : self::SCORES[$reason];

        return ['is_bot' => $score >= 90, 'bot_score' => $score, 'bot_reason' => $reason];
    }

    /**
     * Look for complete scans repeated across distinct messages with the same agent.
     * Keep only the most recent request per link so later individual visits still count.
     *
     * @param iterable<array{
     *     id:string, message_id:string, link_id:string, user_agent:?string, created:?string, sent:?string
     * }> $rows One campaign ordered by message and time.
     * @param int $linkCount Number of tracked links in the campaign.
     * @param int $seconds Maximum duration of a scan.
     * @param int $minMessages Minimum number of distinct messages per agent.
     * @param int $afterSend Maximum seconds after sending for automatic exclusion when known.
     * @return array<string, string> Click id to reason, omitting ordinary clicks.
     */
    public static function classify(
        iterable $rows,
        int $linkCount,
        int $seconds,
        int $minMessages,
        int $afterSend,
    ): array {
        $reasons = $scans = $recent = [];
        $message = null;
        foreach ($rows as $row) {
            $agent = trim((string)$row['user_agent']);
            $reason = self::agentReason($agent);
            if ($reason !== null) {
                $reasons[$row['id']] = $reason;
                continue;
            }
            if ($linkCount < 2 || !$row['created']) {
                continue;
            }
            if ($message !== $row['message_id']) {
                $recent = [];
                $message = $row['message_id'];
            }
            $time = strtotime($row['created']);
            if ($time === false) {
                continue;
            }
            $recent[$agent][$row['link_id']] = ['time' => $time, 'id' => $row['id']];
            if (count($recent[$agent]) !== $linkCount) {
                continue;
            }
            if ($time - min(array_column($recent[$agent], 'time')) <= $seconds) {
                $sent = $row['sent'] ? strtotime($row['sent']) : false;
                foreach ($recent[$agent] as $entry) {
                    if ($sent !== false && abs($time - $sent) > $afterSend) {
                        $reasons[$entry['id']] = 'rapid_links';
                    } else {
                        $scans[$agent][$message][] = $entry['id'];
                    }
                }
                unset($recent[$agent]);
            }
        }
        foreach ($scans as $messages) {
            $reason = count($messages) >= max(2, $minMessages) ? 'repeated_scan' : 'rapid_links';
            foreach ($messages as $ids) {
                foreach ($ids as $id) {
                    $reasons[$id] = $reason;
                }
            }
        }

        return $reasons;
    }
}
