<?php
declare(strict_types=1);

namespace Marketing\Event;

use App\Controller\AppController;
use App\View\AppView;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;
use Cake\Log\Log;
use Marketing\Lib\SendLock;
use Throwable;

/**
 * Sidebar of the marketing (admins) and sending from the hourly heartbeat.
 */
class MarketingEvents implements EventListenerInterface
{
    /**
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'App.Sidebar.beforeRender' => 'modifySidebar',
            'View.beforeRender' => 'setTitle',
            'App.HeartBeat.hourlyRun' => 'hourlyRun',
        ];
    }

    /**
     * Sends what the minute timer has left; never breaks the heartbeat and prints nothing.
     *
     * @param \Cake\Event\Event $event Event.
     * @return void
     */
    public function hourlyRun(Event $event): void
    {
        try {
            SendLock::run();
        } catch (Throwable $e) {
            Log::error('Marketing send failed: ' . $e->getMessage());
        }
    }

    /**
     * @param \Cake\Event\Event $event Event.
     * @return void
     */
    public function setTitle(Event $event): void
    {
        $view = $event->getSubject();
        if ($view instanceof AppView && $view->getRequest()->getParam('plugin') === 'Marketing') {
            $view->set('admin_title', __d('marketing', 'Marketing'));
        }
    }

    /**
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
        if (!$controller->getCurrentUser()->hasRole('admin')) {
            return;
        }

        $request = $controller->getRequest();
        $active = $request->getParam('plugin') === 'Marketing';
        $item = fn(string $title, string $name) => [
            'title' => $title,
            'visible' => true,
            'url' => ['plugin' => 'Marketing', 'controller' => $name, 'action' => 'index'],
            'active' => $active && $request->getParam('controller') === $name,
        ];
        $sidebar->append([
            'title' => __d('marketing', 'Marketing'),
            'visible' => true,
            'active' => $active,
            'url' => ['plugin' => 'Marketing', 'controller' => 'Dashboard', 'action' => 'index'],
            'items' => [
                'dashboard' => $item(__d('marketing', 'Dashboard'), 'Dashboard'),
                'campaigns' => $item(__d('marketing', 'Campaigns'), 'Campaigns'),
                'subscribers' => $item(__d('marketing', 'Subscribers'), 'Subscribers'),
                'tags' => $item(__d('marketing', 'Tags'), 'Tags'),
                'templates' => $item(__d('marketing', 'Templates'), 'Templates'),
                'providers' => $item(__d('marketing', 'Providers'), 'Providers'),
            ],
        ]);

        $event->setResult(['sidebar' => $sidebar]);
    }
}
