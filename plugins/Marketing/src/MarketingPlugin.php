<?php
declare(strict_types=1);

namespace Marketing;

use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManagerInterface;
use Cake\Routing\RouteBuilder;
use Marketing\Event\MarketingEvents;
use Marketing\Event\MarketingMcpEvents;

/**
 * Marketing: e-mail campaigns to subscribers selected by tags, sent in batches within the limits of the provider.
 */
class MarketingPlugin extends BasePlugin
{
    /**
     * @param \Cake\Core\PluginApplicationInterface $app Application.
     * @return void
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        Configure::write('Marketing', (array)Configure::read('Marketing') + [
            // Limits of CakePHP e-mail (EmailTransport "default") when no provider is chosen.
            'default' => ['perSecond' => 1, 'perHour' => null, 'perDay' => 1000],
            // One run of `bin/cake marketing send` sends for at most this long; it is started every minute.
            'maxSeconds' => 50,
            // Retries of a message after a temporary error (429, 5xx, timeout), with a growing pause.
            'maxAttempts' => 5,
            // Base URL of tracking and unsubscribe links when the command runs without a request (CLI).
            'baseUrl' => null,
            'clickWindowSeconds' => 5,
            'clickMinMessages' => 2,
            'clickAfterSendSeconds' => 30,
        ]);
    }

    /**
     * @param \Cake\Routing\RouteBuilder $routes The route builder to update.
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin(
            'Marketing',
            ['path' => '/marketing'],
            function (RouteBuilder $builder): void {
                $builder->connect('/', ['controller' => 'Campaigns', 'action' => 'index']);

                // Public links in e-mails and provider notifications.
                $builder->connect('/t/c/{message}/{link}/{sig}', ['controller' => 'Track', 'action' => 'click'])
                    ->setPass(['message', 'link', 'sig']);
                $builder->connect('/t/u/{message}/{sig}', ['controller' => 'Track', 'action' => 'unsubscribe'])
                    ->setPass(['message', 'sig']);
                $builder->connect('/hooks/{provider}/{token}', ['controller' => 'Webhooks', 'action' => 'receive'])
                    ->setPass(['provider', 'token']);

                $builder->fallbacks();
            },
        );
        parent::routes($routes);
    }

    /**
     * @param \Cake\Event\EventManagerInterface $eventManager Event manager.
     * @return \Cake\Event\EventManagerInterface
     */
    public function events(EventManagerInterface $eventManager): EventManagerInterface
    {
        $eventManager->on(new MarketingEvents());
        $eventManager->on(new MarketingMcpEvents());

        return $eventManager;
    }
}
