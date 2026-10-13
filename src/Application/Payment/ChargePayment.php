<?php

declare(strict_types=1);

namespace App\Application\Payment;

use App\Application\Contract\MerchantNotifier;
use App\Application\Contract\PaymentGatewayResolverInterface;
use App\Application\Exception\GatewayUnavailable;
use App\Application\Exception\IdempotencyConflict;
use App\Application\Exception\MerchantUnavailable;
use App\Domain\Merchant\Merchant;
use App\Domain\Merchant\MerchantRepositoryInterface;
use App\Domain\Payment\Payment;
use App\Domain\Payment\PaymentRepositoryInterface;
use App\Domain\Payment\PaymentStatus;
use Psr\Log\LoggerInterface;
use Throwable;

final class ChargePayment
{
    public function __construct(
        private readonly MerchantRepositoryInterface $merchants,
        private readonly PaymentRepositoryInterface $payments,
        private readonly PaymentGatewayResolverInterface $gateways,
        private readonly MerchantNotifier $notifier,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function execute(ChargeRequest $request): Payment
    {
        $existing = $this->payments->findByMerchantRef($request->merchantUuid, $request->merchantRef);
        if ($existing !== null) {
            return $this->replay($existing, $request);
        }
        $merchant = $this->merchants->findWithActiveConfiguration($request->merchantUuid);
        if ($merchant === null) {
            throw new MerchantUnavailable();
        }
        $gateway = $this->gateways->resolve($merchant);
        $gateway->validate($request);
        $payment = new Payment(
            $this->uuid(),
            $merchant->uuid,
            $request->merchantRef,
            $merchant->configurationId,
            $request->amount,
            $request->currency,
            $request->fingerprint(),
            PaymentStatus::Processing,
            description: $request->description,
            providerIdempotencyKey: $this->uuid(),
            providerRequestRef: bin2hex(random_bytes(10)),
        );
        if (!$this->payments->reserve($payment)) {
            $existing = $this->payments->findByMerchantRef($merchant->uuid, $request->merchantRef);
            if ($existing === null) {
                throw new \RuntimeException('Could not retrieve reserved payment.');
            }
            return $this->replay($existing, $request);
        }

        // No open database transaction spans the external request.
        try {
            $result = $gateway->charge($request, $merchant, $payment->providerIdempotencyKey, $payment->providerRequestRef);
        } catch (GatewayUnavailable $exception) {
            $payment->complete(PaymentStatus::Failed, null, 'provider_configuration_error', $exception->failureDetails);
            $this->payments->save($payment);
            throw $exception;
        } catch (Throwable $exception) {
            $this->logger->error('Payment outcome is uncertain', ['exception' => $exception, 'payment_id' => $payment->uuid]);
            $result = new ChargeResult(PaymentStatus::Unknown, failureReason: 'provider_outcome_unknown');
        }
        $payment->complete($result->status, $result->providerReference, $result->failureReason, $result->failureDetails);
        $this->logFailure($payment, $merchant);
        $this->payments->save($payment);
        if ($payment->status === PaymentStatus::Succeeded) {
            $this->sendSuccessNotification($payment, $merchant);
        }
        return $payment;
    }

    private function sendSuccessNotification(Payment $payment, Merchant $merchant): void
    {
        try {
            $this->notifier->paymentSucceeded($merchant, $payment);
            $payment->recordNotification();
        } catch (Throwable $exception) {
            $payment->recordNotification($exception->getMessage());
            $this->logger->error('Successful-payment email delivery failed', ['exception' => $exception, 'payment_id' => $payment->uuid]);
        }
        try {
            $this->payments->saveNotification($payment);
        } catch (Throwable $exception) {
            $this->logger->error('Payment notification status could not be saved', ['exception' => $exception, 'payment_id' => $payment->uuid]);
        }
    }

    private function logFailure(Payment $payment, Merchant $merchant): void
    {
        if ($payment->failureDetails !== null && $payment->status !== PaymentStatus::Succeeded) {
            $this->logger->warning('Payment provider failure', [
                'payment_id' => $payment->uuid,
                'merchant_id' => $merchant->uuid,
                'provider' => $merchant->provider,
                'failure_reason' => $payment->failureReason,
                ...$payment->failureDetails,
            ]);
        }
    }

    private function replay(Payment $payment, ChargeRequest $request): Payment
    {
        if (!hash_equals($payment->requestFingerprint, $request->fingerprint())) {
            throw new IdempotencyConflict();
        }
        // Processing/unknown outcomes are returned as-is, never charged again.
        return $payment;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
