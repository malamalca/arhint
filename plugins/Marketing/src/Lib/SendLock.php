<?php
declare(strict_types=1);

namespace Marketing\Lib;

use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use RuntimeException;
use Throwable;

/**
 * One sending run at a time: the minute timer and the hourly heartbeat must not send the same messages twice.
 */
class SendLock
{
    /**
     * Runs CampaignSender under a file lock; null when another run holds it.
     *
     * @param int|null $maxSeconds Longest run.
     * @param callable(string): void|null $log Progress.
     * @return array{sent: int, failed: int, retried: int, skipped: int, finished: int}|null
     */
    public static function run(?int $maxSeconds = null, ?callable $log = null): ?array
    {
        $file = Configure::read('Marketing.lockFile', TMP . 'marketing_send.lock');
        if (!is_dir(dirname($file))) {
            throw new RuntimeException('Missing directory for the marketing send lock.');
        }
        $handle = fopen($file, 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the marketing send lock.');
        }
        $locked = false;
        try {
            $locked = flock($handle, LOCK_EX | LOCK_NB, $busy);
            if (!$locked) {
                if ($busy) {
                    return null;
                }
                throw new RuntimeException('Cannot acquire the marketing send lock.');
            }

            $totals = (new CampaignSender())->run($maxSeconds, $log);
            try {
                /** @var \Marketing\Model\Table\MarketingClicksTable $clicks */
                $clicks = TableRegistry::getTableLocator()->get('Marketing.MarketingClicks');
                $clicks->analyzeCampaigns(limit: 5);
            } catch (Throwable $e) {
                Log::error('Marketing click analysis failed: ' . $e->getMessage());
            }

            return $totals;
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }
}
