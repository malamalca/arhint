<?php
declare(strict_types=1);

namespace Marketing\Controller;

use App\Controller\AppController as BaseController;
use Cake\Database\Expression\QueryExpression;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Marketing\Lib\Tracking;
use Marketing\Model\Entity\MarketingSubscriber;

/**
 * Public links of e-mails: tracked clicks and unsubscribe (also the one-click POST of RFC 8058).
 *
 * Links carry a signature over the message and link ids or the destination of a test.
 *
 * @property \Authentication\Controller\Component\AuthenticationComponent $Authentication
 */
class TrackController extends BaseController
{
    /**
     * @param \Cake\Event\EventInterface $event Event.
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['click', 'unsubscribe']);
        $this->Authorization->skipAuthorization();
        $this->FormProtection->setConfig('unlockedActions', ['unsubscribe']);
    }

    /**
     * Records the click and redirects to the link.
     *
     * @param string $messageId Message.
     * @param string $linkId Link.
     * @param string $sig Signature.
     * @return \Cake\Http\Response
     */
    public function click(string $messageId, string $linkId, string $sig): Response
    {
        if (!Tracking::verify($sig, 'c', $messageId, $linkId)) {
            throw new NotFoundException();
        }
        if ($messageId === Tracking::TEST_MESSAGE) {
            $url = Tracking::testDestination($linkId) ?? throw new NotFoundException();

            return $this->getResponse()->withLocation($url)->withStatus(302);
        }

        $Links = $this->fetchTable('Marketing.MarketingLinks');
        /** @var \Marketing\Model\Entity\MarketingLink|null $link */
        $link = $Links->find()->where(['id' => $linkId])->first();
        if ($link === null) {
            throw new NotFoundException();
        }

        $Messages = $this->fetchTable('Marketing.MarketingMessages');
        /** @var \Marketing\Model\Entity\MarketingMessage|null $message */
        $message = $Messages->find()->where(['id' => $messageId, 'campaign_id' => $link->campaign_id])->first();
        if ($message !== null) {
            $Clicks = $this->fetchTable('Marketing.MarketingClicks');
            $first = !$Clicks->exists(['link_id' => $link->id, 'message_id' => $message->id]);
            $Clicks->save($Clicks->newEntity([
                'campaign_id' => $link->campaign_id,
                'link_id' => $link->id,
                'message_id' => $message->id,
                'ip' => mb_substr((string)$this->getRequest()->clientIp(), 0, 45),
                'user_agent' => mb_substr($this->getRequest()->getHeaderLine('User-Agent'), 0, 500),
            ]));
            $Links->updateAll(
                new QueryExpression('clicks = clicks + 1' . ($first ? ', unique_clicks = unique_clicks + 1' : '')),
                ['id' => $link->id],
            );
            $Messages->updateAll(new QueryExpression('clicks = clicks + 1'), ['id' => $message->id]);
        }

        return $this->getResponse()->withLocation($link->url)->withStatus(302);
    }

    /**
     * GET asks to confirm; POST unsubscribes (the confirm button and mail clients' one-click).
     *
     * @param string $messageId Message.
     * @param string $sig Signature.
     * @return \Cake\Http\Response|null
     */
    public function unsubscribe(string $messageId, string $sig): ?Response
    {
        $this->viewBuilder()->setLayout('Marketing.public');
        if (!Tracking::verify($sig, 'u', $messageId)) {
            throw new NotFoundException();
        }
        // A test has no message record and nobody to unsubscribe.
        if ($messageId === Tracking::TEST_MESSAGE) {
            if ($this->getRequest()->getData('List-Unsubscribe') === 'One-Click') {
                return $this->getResponse()->withStringBody('OK');
            }
            $this->set(['test' => true, 'done' => false, 'email' => '']);

            return null;
        }
        /** @var \Marketing\Model\Entity\MarketingMessage|null $message */
        $message = $this->fetchTable('Marketing.MarketingMessages')->find()
            ->contain(['Subscribers'])
            ->where(['MarketingMessages.id' => $messageId])
            ->first();
        if ($message === null) {
            throw new NotFoundException();
        }

        $done = false;
        if ($this->getRequest()->is('post')) {
            $subscriber = $message->subscriber;
            if (
                $subscriber && $subscriber->email === $message->email &&
                $subscriber->status === MarketingSubscriber::SUBSCRIBED
            ) {
                $subscriber->patch([
                    'status' => MarketingSubscriber::UNSUBSCRIBED,
                    'status_changed' => DateTime::now(),
                    'status_reason' => $this->getRequest()->getData('List-Unsubscribe') === 'One-Click'
                        ? 'one-click' : 'link',
                ]);
                $this->fetchTable('Marketing.MarketingSubscribers')->saveOrFail($subscriber);
            }
            $done = true;
            // Mail clients that unsubscribe in one click only need a success status.
            if ($this->getRequest()->getData('List-Unsubscribe') === 'One-Click') {
                return $this->getResponse()->withStringBody('OK');
            }
        }

        $email = $message->email;
        $test = false;
        $this->set(compact('test', 'done', 'email'));

        return null;
    }
}
