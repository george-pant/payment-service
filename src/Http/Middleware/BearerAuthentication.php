<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Contract\TokenVerifier;
use App\Application\Security\AuthenticatedMerchand;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpUnauthorizedException;

final class BearerAuthentication implements MiddlewareInterface
{
    public function __construct(private readonly TokenVerifier $verifier)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $headers = $request->getHeader('Authorization');
        if (count($headers) === 1
            && strlen($headers[0]) <= 8192
            && preg_match('/\ABearer ([A-Za-z0-9\-._~+\/]+=*)\z/i', $headers[0], $matches)) {
            $authenticatedMerchant = $this->verifier->verify($matches[1]);
            if ($authenticatedMerchant !== null) {
                return $handler->handle($request->withAttribute(AuthenticatedMerchand::class, $authenticatedMerchant));
            }
        }

        throw new HttpUnauthorizedException($request);
    }
}
