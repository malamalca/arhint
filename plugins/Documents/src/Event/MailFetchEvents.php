<?php
declare(strict_types=1);

namespace Documents\Event;

use Cake\Core\Configure;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;
use Cake\Log\Log;
use Documents\Lib\MailFetch;
use Throwable;

/**
 * Imports the mailbox in `Documents.mailFetch` from the hourly heartbeat (`bin/cake hourly`).
 */
class MailFetchEvents implements EventListenerInterface
{
    /**
     * @return array<string, string>
     */
    public function implementedEvents(): array
    {
        return [
            'App.HeartBeat.hourlyRun' => 'hourlyRun',
        ];
    }

    /**
     * Import unread messages unless the feature is off or the previous run is still going.
     *
     * Never breaks the heartbeat and prints nothing (cron mails the output); errors go to logs/error.log.
     *
     * @param \Cake\Event\Event $event Event; `io` is the console of the heartbeat.
     * @return void
     */
    public function hourlyRun(Event $event): void
    {
        if (empty(Configure::read('Documents.mailFetch.enabled'))) {
            return;
        }

        // The heartbeat runs from cron, which mails whatever a command prints; the log goes to logs/ only.
        $event->getData('io')?->setLoggers(false);

        $lock = fopen(TMP . 'documents_mail_fetch.lock', 'c');
        if ($lock === false) {
            return;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return;
        }

        try {
            $result = MailFetch::fromConfig()->run();
            if ($result['imported'] || $result['failed']) {
                Log::info(sprintf(
                    'Mail fetch: %d imported, %d failed.',
                    count($result['imported']),
                    count($result['failed']),
                ));
            }
        } catch (Throwable $e) {
            Log::error('Mail fetch failed: ' . get_class($e) . ': ' . $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
