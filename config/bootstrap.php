<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

use Slim\Factory\AppFactory;

$container = require __DIR__ . '/container-bootstrap.php';

AppFactory::setContainer($container);
$app = AppFactory::create();

(require __DIR__ . '/routes/index.php')($app, $container);
(require __DIR__ . '/middleware.php')($app, $container);

return $app;
