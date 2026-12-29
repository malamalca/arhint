<?php
declare(strict_types=1);

namespace Cde;

use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Event\EventManagerInterface;
use Cake\Routing\RouteBuilder;
use Cde\Event\CdeMcpEvents;

class CdePlugin extends BasePlugin
{
    /**
     * @inheritDoc
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        Configure::write('Cde', (array)Configure::read('Cde') + [
            'url' => env('CDE_URL'),
            'account' => env('CDE_ACCOUNT'),
            'password' => env('CDE_PASSWORD'),
            'roots' => [],
            'stableSeconds' => 60,
            'maxUploadBytes' => 256 * 1024 * 1024,
            'extensions' => ['pdf', 'ifc', 'ifczip', 'dwg', 'dxf', 'bcf', 'bcfzip', 'xlsx', 'docx', 'png', 'jpg'],
        ]);
    }

    /**
     * @inheritDoc
     */
    public function events(EventManagerInterface $eventManager): EventManagerInterface
    {
        $eventManager->on(new CdeMcpEvents());

        return $eventManager;
    }

    /**
     * @inheritDoc
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin('Cde', ['path' => '/cde'], function (RouteBuilder $builder): void {
            $builder->connect('/', ['controller' => 'Documents', 'action' => 'index']);
            $builder->fallbacks();
        });
        parent::routes($routes);
    }
}
