<?php

declare(strict_types=1);

namespace App\Domain\Payment;

final class Payment
{
    public readonly \DateTimeImmutable $createdAt;

    /**
     * @param array<string, string|int>|null $failureDetails
     *     Selected provider diagnostics, such as codes, description and request ID.
     */
    public function __construct(
        /** Public payment UUID used in API responses and provider correlation. */
        public readonly string $uuid,
        /** Public merchant UUID; database foreign keys use the numeric merchants.id. */
        public readonly string $merchantUuid,
        public readonly string $merchantRef,
        public readonly int $configurationId,
        public readonly int $amount,
        public readonly string $currency,
        public readonly string $requestFingerprint,
        public private(set) PaymentStatus $status,
        public private(set) ?string $providerReference = null,
        public private(set) ?string $failureReason = null,
        public readonly ?string $description = null,
        public private(set) ?array $failureDetails = null,
        public readonly string $providerIdempotencyKey = '',
        public readonly string $providerRequestRef = '',
        public private(set) ?\DateTimeImmutable $notificationSentAt = null,
        public private(set) ?string $notificationError = null,
        ?\DateTimeImmutable $createdAt = null,
        /** Internal numeric database ID; assigned when reservation succeeds. */
        public private(set) ?int $id = null,
    ) {
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function assignDatabaseId(int $id): void
    {
        if ($this->id !== null || $id < 1) {
            throw new \LogicException('Payment database ID must be assigned once after insertion.');
        }
        $this->id = $id;
    }

    public function recordNotification(?string $error = null): void
    {
        if ($this->status !== PaymentStatus::Succeeded) {
            throw new \LogicException('Only a successful payment can have a success notification.');
        }
        $this->notificationSentAt = $error === null ? new \DateTimeImmutable() : null;
        $this->notificationError = $error;
    }

    public function complete(PaymentStatus $status, ?string $reference, ?string $failureReason, ?array $failureDetails = null): void
    {
        if ($this->status !== PaymentStatus::Processing
            || !in_array($status, [PaymentStatus::Succeeded, PaymentStatus::Failed, PaymentStatus::Unknown], true)) {
            throw new \LogicException('Invalid payment transition.');
        }
        $this->status = $status;
        $this->providerReference = $reference;
        $this->failureReason = $failureReason;
        $this->failureDetails = $failureDetails;
    }
}
