<?php

declare(strict_types=1);

namespace App\Domain\Payment;

interface PaymentRepositoryInterface
{
    /**
     * Finds a charge using the merchant's public UUID and reference.
     *
     * @param string $merchantUuid Merchant UUID, not the internal numeric database ID.
     */
    public function findByMerchantRef(string $merchantUuid, string $merchantRef): ?Payment;
    /**
     * Atomically reserves the merchant reference before contacting the PSP.
     * Assigns the generated numeric database ID to the payment on success.
     * Returns false when another request already owns that reference.
     */
    public function reserve(Payment $payment): bool;
    /**
     * Saves the outcome of a persisted Processing charge.
     *
     * @throws \RuntimeException If the state update cannot be applied.
     */
    public function save(Payment $payment): void;
    /**
     * Updates notification fields without changing payment status.
     *
     * @throws \RuntimeException If the notification update cannot be applied.
     */
    public function saveNotification(Payment $payment): void;
    /**
     * Returns all charge statuses within [from, toExclusive),
     * ordered by creation time and internal ID.
     *
     * @param string $merchantUuid Merchant UUID, not the internal numeric database ID.
     * @return list<Payment>
     */
    public function findForMerchantPeriod(string $merchantUuid, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array;
}
