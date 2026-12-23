<?php
declare(strict_types=1);

namespace Marketing\Controller;

use App\Controller\AppController as BaseController;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Marketing\Lib\Feedback;

/**
 * Bounce and complaint notifications of providers; the secret token in the URL identifies the provider.
 *
 * @property \Authentication\Controller\Component\AuthenticationComponent $Authentication
 */
class WebhooksController extends BaseController
{
    /**
     * @param \Cake\Event\EventInterface $event Event.
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['receive']);
        $this->Authorization->skipAuthorization();
        $this->FormProtection->setConfig('unlockedActions', ['receive']);
    }

    /**
     * @param string $providerId Provider.
     * @param string $token Secret of the provider.
     * @return \Cake\Http\Response
     */
    public function receive(string $providerId, string $token): Response
    {
        $this->getRequest()->allowMethod(['post']);
        /** @var \Marketing\Model\Entity\MarketingProvider|null $provider */
        $provider = $this->fetchTable('Marketing.MarketingProviders')->find()
            ->where(['id' => $providerId])
            ->first();
        if ($provider === null || empty($provider->webhook_token) || !hash_equals($provider->webhook_token, $token)) {
            throw new NotFoundException();
        }

        $changed = (new Feedback($provider))->handle((string)$this->getRequest()->getBody());

        return $this->getResponse()->withType('json')->withStringBody((string)json_encode(['changed' => $changed]));
    }
}
