<?php

declare(strict_types=1);

use App\Http\Controller\PaymentController;
use League\OpenAPIValidation\PSR15\ValidationMiddleware;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Middleware\BodyParsingMiddleware;
use Slim\Routing\RouteCollectorProxy;

return static function (App $app, ContainerInterface $container): void {
    $app->group('/api/v1', function (RouteCollectorProxy $api): void {
        $api->post('/payments', [PaymentController::class, 'charge']);
    })
        ->add($container->get(BodyParsingMiddleware::class))
        ->add(ValidationMiddleware::class);
};
