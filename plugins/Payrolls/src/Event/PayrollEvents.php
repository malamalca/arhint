<?php
declare(strict_types=1);

namespace Payrolls\Event;

use App\AppPluginsEnum;
use App\Controller\AppController;
use App\View\AppView;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;

/**
 * Sidebar entry of the payroll (admins with access to accounting).
 */
class PayrollEvents implements EventListenerInterface
{
    /**
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'App.Sidebar.beforeRender' => 'modifySidebar',
            'View.beforeRender' => 'addScripts',
        ];
    }

    /**
     * Page title of the plugin; the form for a new payroll opens in a popup from every page.
     *
     * @param \Cake\Event\Event $event Event.
     * @return void
     */
    public function addScripts(Event $event): void
    {
        $view = $event->getSubject();
        if (!$view instanceof AppView) {
            return;
        }
        if ($view->getRequest()->getParam('plugin') === 'Payrolls') {
            $view->set('admin_title', __d('payrolls', 'Payrolls'));
        }
        if ($view->getRequest()->is('ajax') || !$view->hasCurrentUser()) {
            return;
        }
        $user = $view->getCurrentUser();
        if (!$user->hasAccess(AppPluginsEnum::Expenses) || !$user->hasRole('admin')) {
            return;
        }

        $url = $view->Url->build(['plugin' => 'Payrolls', 'controller' => 'PayrollRuns', 'action' => 'add']);
        $view->append('script');
        echo $view->Html->scriptBlock(sprintf(
            '$(function() { $(%s).each(function() { $(this).modalPopup({title: %s}); }); });',
            json_encode('a[href="' . $url . '"]'),
            json_encode(__d('payrolls', 'New payroll')),
        ));
        $view->end();
    }

    /**
     * Adds the payroll to the sidebar.
     *
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject<int|string, mixed> $sidebar Sidebar.
     * @return void
     */
    public function modifySidebar(Event $event, ArrayObject $sidebar): void
    {
        $controller = $event->getSubject();
        if (!$controller instanceof AppController || !$controller->hasCurrentUser()) {
            return;
        }
        $user = $controller->getCurrentUser();
        if (!$user->hasAccess(AppPluginsEnum::Expenses) || !$user->hasRole('admin')) {
            return;
        }

        $request = $controller->getRequest();
        $active = $request->getParam('plugin') === 'Payrolls';
        $sidebar->append([
            'title' => __d('payrolls', 'Payrolls'),
            'visible' => true,
            'active' => $active,
            'url' => ['plugin' => 'Payrolls', 'controller' => 'PayrollRuns', 'action' => 'index'],
            'items' => [
                'runs' => [
                    'title' => __d('payrolls', 'Payroll Runs'),
                    'visible' => true,
                    'url' => ['plugin' => 'Payrolls', 'controller' => 'PayrollRuns', 'action' => 'index'],
                    'active' => $active && $request->getParam('controller') === 'PayrollRuns',
                ],
                'employees' => [
                    'title' => __d('payrolls', 'Employees'),
                    'visible' => true,
                    'url' => ['plugin' => 'Payrolls', 'controller' => 'PayrollEmployees', 'action' => 'index'],
                    'active' => $active && $request->getParam('controller') === 'PayrollEmployees',
                ],
            ],
        ]);

        $event->setResult(['sidebar' => $sidebar]);
    }
}
