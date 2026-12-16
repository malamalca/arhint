<?php
declare(strict_types=1);

namespace Payrolls\Controller;

use App\AppPluginsEnum;
use App\Controller\AppController as BaseController;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;

/**
 * Payroll is for admins with access to accounting. Records are scoped to the user's company.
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
            $user = $this->getCurrentUser();
            if (!$user->hasAccess(AppPluginsEnum::Expenses) || !$user->hasRole('admin')) {
                throw new ForbiddenException(__d('payrolls', 'No Access'));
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
