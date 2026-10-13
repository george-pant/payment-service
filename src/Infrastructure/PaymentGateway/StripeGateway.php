<?php

declare(strict_types=1);

namespace App\Infrastructure\PaymentGateway;

use App\Application\Contract\PaymentGatewayInterface;
use App\Application\Exception\GatewayUnavailable;
use App\Application\Exception\InvalidPaymentInput;
use App\Application\Payment\ChargeRequest;
use App\Application\Payment\ChargeResult;
use App\Domain\Merchant\Merchant;
use App\Domain\Payment\PaymentStatus;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

final class StripeGateway implements PaymentGatewayInterface
{
    public function __construct(
        private readonly StripeClient $client,
        private readonly string $apiKey,
    ) {
    }

    public function validate(ChargeRequest $request): void
    {
        if ($request->token === null) {
            throw new InvalidPaymentInput('Stripe accepts a payment token only.');
        }
    }

    public function charge(ChargeRequest $request, Merchant $merchant, string $providerIdempotencyKey, string $providerRequestRef): ChargeResult
    {
        $this->validate($request);
        if (!str_starts_with($this->apiKey, 'sk_test_')) {
            // This assignment adapter intentionally accepts sandbox keys only.
            throw new GatewayUnavailable(['provider' => 'stripe', 'code' => 'invalid_configuration', 'description' => 'A Stripe sandbox API key is required.']);
        }
        $operation = 'charge';
        try {
            $options = [
                'api_key' => $this->apiKey,
                'stripe_version' => '2024-06-20',
            ];
            $providerKey = $providerIdempotencyKey;
            $intent = $this->client->paymentIntents->create([
                'amount' => $request->amount,
                'currency' => strtolower($request->currency),
                'payment_method' => $request->token,
                'payment_method_types' => ['card'],
                'confirm' => true,
                'error_on_requires_action' => true,
                'metadata' => ['merchant_id' => $merchant->uuid],
                ...($request->description === null ? [] : ['description' => $request->description]),
            ], $options + ['idempotency_key' => $providerKey]);
            return match ($intent->status) {
                'succeeded' => new ChargeResult(PaymentStatus::Succeeded, $intent->id),
                'requires_payment_method', 'canceled' => new ChargeResult(
                    PaymentStatus::Failed,
                    $intent->id,
                    'payment_declined',
                    array_filter([
                        'provider' => 'stripe', 'operation' => $operation,
                        'code' => $intent->last_payment_error?->code ?? $intent->status,
                        'decline_code' => $intent->last_payment_error?->decline_code,
                        'description' => $intent->last_payment_error?->message ?? 'PaymentIntent status: ' . $intent->status,
                    ], static fn ($value): bool => $value !== null),
                ),
                default => new ChargeResult(
                    PaymentStatus::Unknown,
                    $intent->id,
                    'provider_outcome_unknown',
                    ['provider' => 'stripe', 'operation' => $operation, 'code' => $intent->status, 'description' => 'Payment outcome requires reconciliation.'],
                ),
            };
        } catch (CardException $exception) {
            $intent = $exception->getError()?->payment_intent;
            $reference = is_object($intent) && isset($intent->id) ? $intent->id : null;
            if (is_object($intent) && $intent->status === 'succeeded') {
                return new ChargeResult(PaymentStatus::Succeeded, $reference);
            }
            if (is_object($intent) && in_array($intent->status, ['processing', 'requires_capture'], true)) {
                return new ChargeResult(PaymentStatus::Unknown, $reference, 'provider_outcome_unknown', $this->failureDetails($exception, $operation));
            }
            return new ChargeResult(PaymentStatus::Failed, $reference, 'payment_declined', $this->failureDetails($exception, $operation));
        } catch (AuthenticationException $exception) {
            throw new GatewayUnavailable($this->failureDetails($exception, $operation));
        } catch (InvalidRequestException $exception) {
            return new ChargeResult(PaymentStatus::Failed, failureReason: 'invalid_provider_request', failureDetails: $this->failureDetails($exception, $operation));
        } catch (ApiConnectionException $exception) {
            return new ChargeResult(PaymentStatus::Unknown, failureReason: 'provider_outcome_unknown', failureDetails: $this->failureDetails($exception, $operation));
        } catch (ApiErrorException $exception) {
            return new ChargeResult(PaymentStatus::Unknown, failureReason: 'provider_outcome_unknown', failureDetails: $this->failureDetails($exception, $operation));
        }
    }

    private function failureDetails(ApiErrorException $exception, string $operation): array
    {
        return array_filter([
            'provider' => 'stripe',
            'operation' => $operation,
            'code' => $exception->getStripeCode(),
            'decline_code' => $exception->getError()?->decline_code,
            'description' => $exception->getMessage(),
            'request_id' => $exception->getRequestId(),
            'http_status' => $exception->getHttpStatus(),
        ], static fn ($value): bool => $value !== null);
    }

}
