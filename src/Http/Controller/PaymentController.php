<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Application\Payment\CardDetails;
use App\Application\Payment\ChargePayment;
use App\Application\Payment\ChargeRequest;
use App\Application\Security\AuthenticatedMerchand;
use App\Domain\Payment\PaymentStatus;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PaymentController
{
    public function __construct(private readonly ChargePayment $chargePayment)
    {
    }

    public function charge(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        /** @var AuthenticatedMerchand $authenticatedMerchant */
        $authenticatedMerchant = $request->getAttribute(AuthenticatedMerchand::class);

        $body = $request->getParsedBody();
        $payment = $this->chargePayment->execute(new ChargeRequest(
            merchantUuid: $authenticatedMerchant->uuid,
            amount: $body['amount'],
            currency: $body['currency'],
            card: isset($body['card_number']) ? new CardDetails(
                number: $body['card_number'],
                expirationMonth: $body['expiration_month'],
                expirationYear: $body['expiration_year'],
                cvv: $body['cvv'],
                holderName: $body['holder_name'] ?? null,
            ) : null,
            merchantRef: $body['merchant_ref'],
            description: $body['description'] ?? null,
            token: $body['token'] ?? null,
        ));

        $status = match ($payment->status) {
            PaymentStatus::Succeeded => 201,
            PaymentStatus::Failed => $payment->failureReason === 'payment_declined' ? 402 : 502,
            default => 202,
        };

        $response->getBody()->write(json_encode([
            'id' => $payment->uuid,
            'merchant_ref' => $payment->merchantRef,
            'status' => $payment->status->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'description' => $payment->description,
            'provider_reference' => $payment->providerReference,
            'failure_reason' => $payment->failureReason,
        ], JSON_THROW_ON_ERROR));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
