<?php
declare(strict_types=1);

namespace Tasks;

use Cake\Core\BasePlugin;
use Cake\Event\EventManagerInterface;
use Cake\Routing\RouteBuilder;
use Tasks\Event\TasksEvents;
use Tasks\Event\TasksMcpEvents;

class TasksPlugin extends BasePlugin
{
    /**
     * Add routes for the plugin.
     *
     * If your plugin has many routes and you would like to isolate them into a separate file,
     * you can create `$plugin/config/routes.php` and delete this method.
     *
     * @param \Cake\Routing\RouteBuilder $routes The route builder to update.
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin(
            'Tasks',
            ['path' => '/tasks'],
            function (RouteBuilder $builder): void {
                // Add custom routes here
                $builder->fallbacks();
            },
        );
        parent::routes($routes);
    }

    /**
     * Register custom event listeners here
     *
     * @param \Cake\Event\EventManagerInterface $eventManager
     * @return \Cake\Event\EventManagerInterface
     * @link https://book.cakephp.org/5/en/core-libraries/events.html#registering-listeners
     */
    public function events(EventManagerInterface $eventManager): EventManagerInterface
    {
        $eventManager->on(new TasksEvents());
        $eventManager->on(new TasksMcpEvents());

        return $eventManager;
    }
}
