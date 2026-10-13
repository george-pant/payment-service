<?php

declare(strict_types=1);

namespace App\Http\Error;

use App\Application\Exception\GatewayUnavailable;
use App\Application\Exception\IdempotencyConflict;
use App\Application\Exception\InvalidPaymentInput;
use App\Application\Exception\MerchantUnavailable;
use League\OpenAPIValidation\PSR15\Exception\InvalidServerRequestMessage;
use League\OpenAPIValidation\PSR7\Exception\Validation\InvalidHeaders;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Interfaces\ErrorHandlerInterface;
use Throwable;

final class ApiErrorHandler implements ErrorHandlerInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): ResponseInterface {
        $contentType = strtolower(trim(explode(';', ($request->getHeader('Content-Type')[0] ?? ''), 2)[0]));
        $status = match (true) {
            // Only request-validation failures are client errors; invalid responses stay 500.
            $exception instanceof InvalidServerRequestMessage
                && $exception->getPrevious() instanceof InvalidHeaders
                && $contentType !== '' && $contentType !== 'application/json' => 415,
            $exception instanceof InvalidServerRequestMessage => 400,
            $exception instanceof InvalidPaymentInput => 400,
            $exception instanceof HttpException => (int) $exception->getCode(),
            $exception instanceof IdempotencyConflict => 409,
            $exception instanceof MerchantUnavailable => 403,
            $exception instanceof GatewayUnavailable => 503,
            default => 500,
        };
        if ($status < 400 || $status > 599) {
            $status = 500;
        }
        $message = match ($status) {
            400 => 'Invalid request',
            401 => 'Unauthorized',
            415 => 'Unsupported media type',
            403 => 'Forbidden',
            404 => 'Not found',
            405 => 'Method not allowed',
            409 => 'Conflict',
            503 => 'Service unavailable',
            default => 'Internal server error',
        };

        if ($logErrors) {
            if ($status >= 500) {
                $this->logger->error('API request failed', [
                    'status' => $status,
                    'exception' => $exception,
                    ...($exception instanceof GatewayUnavailable ? ($exception->failureDetails ?? []) : []),
                ]);
            } elseif ($exception instanceof InvalidServerRequestMessage) {
                $this->logger->warning('API validation failed', ['status' => $status]);
            }
        }

        $response = $this->responses->createResponse($status);
        $response->getBody()->write(json_encode(['error' => $message], JSON_THROW_ON_ERROR));
        $response = $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
        if ($status === 401) {
            $response = $response->withHeader('WWW-Authenticate', 'Bearer');
        }
        if ($exception instanceof HttpMethodNotAllowedException) {
            $response = $response->withHeader('Allow', implode(', ', $exception->getAllowedMethods()));
        }
        return $response;
    }
}
