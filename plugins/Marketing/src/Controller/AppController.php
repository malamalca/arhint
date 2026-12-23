<?php
declare(strict_types=1);

namespace Marketing\Controller;

use App\Controller\AppController as BaseController;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;

/**
 * Marketing is for admins. Records are scoped to the user's company.
 *
 * @property \Authorization\Controller\Component\AuthorizationComponent $Authorization
 */
class AppController extends BaseController
{
    /**
     * @param \Cake\Event\EventInterface $event Event object
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        if ($this->hasCurrentUser()) {
            if (!$this->getCurrentUser()->hasRole('admin')) {
                throw new ForbiddenException(__d('marketing', 'No Access'));
            }
            $this->Authorization->skipAuthorization();
        }
    }

    /**
     * @return string
     */
    protected function ownerId(): string
    {
        return (string)$this->getCurrentUser()->get('company_id');
    }
}
