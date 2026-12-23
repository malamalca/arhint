<?php
declare(strict_types=1);

use App\Application;
use Cake\Routing\Router;

// Standalone sync endpoints also need plugin listeners protecting source-managed events.
$app = new Application(__DIR__);
$app->bootstrap();
$app->pluginBootstrap();
$routes = Router::createRouteBuilder('/');
$app->pluginRoutes($routes);
$app->routes($routes);
