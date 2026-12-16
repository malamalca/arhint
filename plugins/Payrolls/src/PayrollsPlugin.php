<?php
declare(strict_types=1);

namespace Payrolls;

use Cake\Core\BasePlugin;
use Cake\Event\EventManagerInterface;
use Cake\Routing\RouteBuilder;
use Payrolls\Event\PayrollEvents;
use Payrolls\Event\PayrollMcpEvents;

/**
 * Payroll: monthly pay calculation under Slovenian law, payslips and booking to Expenses.
 */
class PayrollsPlugin extends BasePlugin
{
    /**
     * @param \Cake\Routing\RouteBuilder $routes The route builder to update.
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin(
            'Payrolls',
            ['path' => '/payrolls'],
            function (RouteBuilder $builder): void {
                $builder->connect('/', ['controller' => 'PayrollRuns', 'action' => 'index']);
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
        $eventManager->on(new PayrollEvents());
        $eventManager->on(new PayrollMcpEvents());

        return $eventManager;
    }
}
