<?php

declare(strict_types=1);

use App\Http\Error\ApiErrorHandler;
use App\Http\Middleware\BearerAuthentication;
use Psr\Container\ContainerInterface;
use Slim\App;

return static function (App $app, ContainerInterface $container): void {
    $app->addRoutingMiddleware();
    $app->add(BearerAuthentication::class);

    $errors = $app->addErrorMiddleware(false, true, false);
    $errors->setDefaultErrorHandler($container->get(ApiErrorHandler::class));
};
