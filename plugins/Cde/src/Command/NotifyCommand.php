<?php
declare(strict_types=1);

namespace Cde\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\Mailer\Mailer;
use Cake\Routing\Router;
use Cde\Lib\Audience;
use Cde\Lib\Issue;
use Cde\Lib\Journal;
use Throwable;

/**
 * Deliver formal workflow notices from the transactional queue, one recipient per message.
 */
class NotifyCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde notify';
    }

    /**
     * Each claim expires after a worker crash. The attempt counter prevents two simultaneous claims.
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $base = rtrim((string)Configure::read('App.fullBaseUrl'), '/');
        if (!preg_match('#^https?://#i', $base) || !filter_var($base, FILTER_VALIDATE_URL)) {
            $io->error('Configure App.fullBaseUrl for CDE email links.');

            return static::CODE_ERROR;
        }
        $queue = $this->fetchTable('Cde.Notifications');
        // An expired final claim must not trigger another delivery after a worker crash.
        $queue->updateAll(['status' => 'failed'], [
            'status IN' => ['pending', 'sending'], 'available <=' => DateTime::now(), 'attempts >=' => 5,
        ]);
        $pending = $queue->find()->where([
            'attempts <' => 5,
            'status IN' => ['pending', 'sending'], 'available <=' => DateTime::now(),
        ])->orderByAsc('id')->limit(100)->all()->toList();
        $result = static::CODE_SUCCESS;
        foreach ($pending as $item) {
            $attempt = $item->attempts + 1;
            $claimed = $queue->updateAll(
                ['status' => 'sending', 'attempts' => $attempt, 'available' => DateTime::now()->addMinutes(15)],
                ['id' => $item->id, 'status' => $item->status, 'attempts' => $item->attempts],
            );
            if (!$claimed) {
                continue;
            }
            try {
                $sent = $this->deliver($item, $base);
                $update = ['status' => $sent ? 'sent' : 'skipped', 'sent' => $sent ? DateTime::now() : null];
            } catch (Throwable $e) {
                $update = [
                    'status' => $attempt >= 5 ? 'failed' : 'pending',
                    'available' => DateTime::now()->addMinutes(min(60, 2 ** min(6, $attempt))),
                ];
                $io->error(sprintf('CDE notification %d, attempt %d: %s', $item->id, $attempt, $e::class));
                $result = static::CODE_ERROR;
            }
            $queue->updateAll($update, ['id' => $item->id, 'attempts' => $attempt, 'status' => 'sending']);
        }

        return $result;
    }

    /**
     * Re-resolve the address, revision, project and permissions. Never include a NAS URL or attachment.
     */
    private function deliver(EntityInterface $item, string $base): bool
    {
        $event = $this->fetchTable('Cde.ActivityLogs')->find()->contain(['Revisions.Documents'])
            ->where(['ActivityLogs.id' => $item->activity_id])->firstOrFail();
        $revision = $event->revision;
        $recipient = (new Audience())->recipients($event, $revision, $item->user_id)[$item->user_id] ?? null;
        if (!$recipient) {
            return false;
        }
        $project = $this->fetchTable('Projects.Projects')->get($event->project_id);
        $withdrawal = Audience::withdrawal($event->action);
        $route = $withdrawal
            ? ['action' => 'index', $event->project_id, '?' => ['stage' => $event->stage, 'tab' => 'notifications']]
            : ['action' => 'review', $event->project_id, $event->revision_id];
        if ($event->annotation_id) {
            $route['?'] = ['note' => $event->annotation_id];
        }
        $url = $base . Router::url(['plugin' => 'Cde', 'controller' => 'Documents'] + $route);
        $label = Journal::labels()[$event->action];
        $text = implode("\n", [
            $project->no . ' · ' . $project->title,
            $event->stage . ' / ' . $event->path . sprintf(' · R%02d', $revision->number),
            $label . ' · ' . $event->created,
            __d('cde', 'Purpose') . ' · ' . Issue::purpose($revision),
            Issue::usage($revision),
            '',
            ($withdrawal ? __d('cde', 'Notifications') : __d('cde', 'Open revision')) . ' · ' . $url,
        ]);
        (new Mailer('default'))->setEmailFormat('text')
            ->setFrom([Configure::read('App.fromEmail.from') => Configure::read('App.fromEmail.name')])
            ->setTo($recipient->email)
            ->setSubject('SimpleCDE · ' . $event->stage . ' · ' . $label)
            ->deliver($text);

        return true;
    }
}
