<?php
declare(strict_types=1);

namespace Crm\Controller;

use App\AppPluginsEnum;
use App\Controller\AppController as BaseController;
use Cake\Event\EventInterface;
use Cake\Http\Exception\UnauthorizedException;

/**
 * @property \Authorization\Controller\Component\AuthorizationComponent $Authorization
 * @method \App\View\AppView createView(?string $viewClass = null)
 */
class AppController extends BaseController
{
    /**
     * beforeFilterCallback
     *
     * @param \Cake\Event\EventInterface $event Event object
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        if ($this->hasCurrentUser() && $this->getRequest()->getParam('action') === 'delete') {
            $this->getRequest()->allowMethod(['post', 'delete']);
        }

        if ($this->hasCurrentUser() && !$this->getCurrentUser()->hasAccess(AppPluginsEnum::Crm)) {
            throw new UnauthorizedException(__d('crm', 'No Access'));
        }
    }
}
