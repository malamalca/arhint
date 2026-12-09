<?php
declare(strict_types=1);

namespace Documents;

use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManagerInterface;
use Cake\Log\Engine\FileLog;
use Cake\Log\Log;
use Cake\Routing\RouteBuilder;
use Cake\Utility\Hash;
use Documents\Event\DocumentsAIToolsEvents;
use Documents\Event\DocumentsEvents;
use Documents\Event\DocumentsMcpEvents;
use Documents\Event\MailFetchEvents;

class DocumentsPlugin extends BasePlugin
{
    /**
     * Load all the plugin configuration and bootstrap logic.
     *
     * The host application is provided as an argument. This allows you to load
     * additional plugin dependencies, or attach events.
     *
     * @param \Cake\Core\PluginApplicationInterface $app The host application
     * @return void
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        Configure::load('Documents.config', 'default', true);

        $defaults = require CONFIG . 'app_local.php';
        if (isset($defaults['Documents'])) {
            Configure::write(
                'Documents',
                Hash::merge((array)Configure::read('Documents'), (array)$defaults['Documents']),
            );
        }

        // dedicated FURS log, independent of how the host application configures its error log
        if (!in_array('furs', Log::configured(), true)) {
            Log::setConfig('furs', [
                'className' => FileLog::class,
                'path' => LOGS,
                'file' => 'furs',
                'scopes' => ['furs'],
                'levels' => ['notice', 'info', 'debug', 'warning', 'error', 'critical', 'alert', 'emergency'],
            ]);
        }
    }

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
            'Documents',
            ['path' => '/documents'],
            function (RouteBuilder $builder): void {
                // REST API (HTTP Basic authentication)
                $builder->prefix('Api', function (RouteBuilder $api): void {
                    $api->connect('/invoices', ['controller' => 'Invoices', 'action' => 'create', '_method' => 'POST']);
                });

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
        $eventManager->on(new DocumentsEvents());
        $eventManager->on(new DocumentsAIToolsEvents());
        $eventManager->on(new DocumentsMcpEvents());
        $eventManager->on(new MailFetchEvents());

        return $eventManager;
    }
}
