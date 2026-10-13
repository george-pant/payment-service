<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Payment\Payment;
use App\Domain\Payment\PaymentRepositoryInterface;
use App\Domain\Payment\PaymentStatus;
use PDO;

final class PdoPaymentRepository implements PaymentRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findByMerchantRef(string $merchantUuid, string $merchantRef): ?Payment
    {
        $statement = $this->pdo->prepare(
            'SELECT ch.*, ch.uuid AS payment_uuid, m.uuid AS merchant_uuid, c.id AS configuration_id
             FROM public.charges ch
             JOIN public.merchants m ON m.id = ch.merchant_id
             JOIN public.merchant_psp_configs c ON c.id = ch.psp_config_id AND c.merchant_id = ch.merchant_id
             WHERE m.uuid = :merchantUuid AND ch.merchant_ref = :merchantRef',
        );
        $statement->execute(['merchantUuid' => $merchantUuid, 'merchantRef' => $merchantRef]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->hydrate($row);
    }

    public function findForMerchantPeriod(string $merchantUuid, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ch.*, ch.uuid AS payment_uuid, m.uuid AS merchant_uuid, ch.psp_config_id AS configuration_id
             FROM public.charges ch
             JOIN public.merchants m ON m.id = ch.merchant_id
             WHERE m.uuid = :merchantUuid AND ch.created_at >= :from AND ch.created_at < :to
             ORDER BY ch.created_at, ch.id',
        );
        $statement->execute([
            'merchantUuid' => $merchantUuid,
            'from' => $from->format('Y-m-d H:i:s.uP'),
            'to' => $toExclusive->format('Y-m-d H:i:s.uP'),
        ]);
        return array_map($this->hydrate(...), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    private function hydrate(array $row): Payment
    {
        return new Payment(
            $row['payment_uuid'],
            $row['merchant_uuid'],
            $row['merchant_ref'],
            (int) $row['configuration_id'],
            (int) $row['amount'],
            $row['currency'],
            $row['request_fingerprint'] ?? '',
            PaymentStatus::from($row['status']),
            $row['psp_transaction_reference'],
            $row['failure_reason'],
            $row['description'] ?? null,
            isset($row['failure_details']) ? json_decode($row['failure_details'], true, 512, JSON_THROW_ON_ERROR) : null,
            providerIdempotencyKey: $row['provider_idempotency_key'],
            providerRequestRef: $row['provider_request_ref'],
            notificationSentAt: isset($row['notification_sent_at']) ? new \DateTimeImmutable($row['notification_sent_at']) : null,
            notificationError: $row['notification_error'] ?? null,
            createdAt: isset($row['created_at']) ? new \DateTimeImmutable($row['created_at']) : null,
            id: (int) $row['id'],
        );
    }

    public function reserve(Payment $payment): bool
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO public.charges
             (uuid, merchant_id, merchant_ref, psp_config_id, amount, currency, status, provider_idempotency_key, provider_request_ref, request_fingerprint, description)
             SELECT :paymentUuid, m.id, :merchantRef, c.id, :amount, :currency, :status, :provider_key, :provider_request_ref, :fingerprint, :description
             FROM public.merchants m
             JOIN public.merchant_psp_configs c ON c.merchant_id = m.id
             WHERE m.uuid = :merchantUuid AND c.id = :configuration
             ON CONFLICT (merchant_id, merchant_ref) DO NOTHING RETURNING id',
        );
        $statement->execute([
            'paymentUuid' => $payment->uuid, 'merchantUuid' => $payment->merchantUuid, 'configuration' => $payment->configurationId,
            'amount' => $payment->amount, 'currency' => $payment->currency, 'status' => $payment->status->value,
            'provider_key' => $payment->providerIdempotencyKey,
            'provider_request_ref' => $payment->providerRequestRef,
            'merchantRef' => $payment->merchantRef, 'fingerprint' => $payment->requestFingerprint,
            'description' => $payment->description,
        ]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            return false;
        }
        $payment->assignDatabaseId((int) $id);
        return true;
    }

    public function save(Payment $payment): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE public.charges SET status = :status, psp_transaction_reference = :reference, failure_reason = :reason,
             failure_details = CAST(:details AS jsonb)
             WHERE uuid = :paymentUuid
               AND merchant_id = (SELECT id FROM public.merchants WHERE uuid = :merchantUuid)
               AND status = :expected',
        );
        $statement->execute([
            'status' => $payment->status->value, 'reference' => $payment->providerReference,
            'reason' => $payment->failureReason, 'paymentUuid' => $payment->uuid, 'merchantUuid' => $payment->merchantUuid,
            'details' => $payment->failureDetails === null ? null : json_encode($payment->failureDetails, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'expected' => PaymentStatus::Processing->value,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Payment state update was not applied.');
        }
    }

    public function saveNotification(Payment $payment): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE public.charges SET notification_sent_at = :sent_at, notification_error = :error
             WHERE uuid = :paymentUuid
               AND merchant_id = (SELECT id FROM public.merchants WHERE uuid = :merchantUuid)
               AND status = :status',
        );
        $statement->execute([
            'sent_at' => $payment->notificationSentAt?->format('Y-m-d H:i:s.uP'),
            'error' => $payment->notificationError,
            'paymentUuid' => $payment->uuid,
            'merchantUuid' => $payment->merchantUuid,
            'status' => PaymentStatus::Succeeded->value,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Payment notification update was not applied.');
        }
    }
}
