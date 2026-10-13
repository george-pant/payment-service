<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Payment\Payment;
use App\Domain\Payment\PaymentRepositoryInterface;

final class InMemoryPaymentRepository implements PaymentRepositoryInterface
{
    public array $rows = [];
    public array $savedStatuses = [];

    public function findByMerchantRef(string $merchantUuid, string $merchantRef): ?Payment
    {
        $row = $this->rows[$merchantUuid . ':' . $merchantRef] ?? null;
        return $row === null ? null : clone $row;
    }
    public function reserve(Payment $payment): bool
    {
        $key = $payment->merchantUuid . ':' . $payment->merchantRef;
        if (isset($this->rows[$key])) {
            return false;
        }
        $payment->assignDatabaseId(count($this->rows) + 1);
        $this->rows[$key] = clone $payment;
        return true;
    }
    public function save(Payment $payment): void
    {
        $this->savedStatuses[] = $payment->status;
        $this->rows[$payment->merchantUuid . ':' . $payment->merchantRef] = clone $payment;
    }

    public function saveNotification(Payment $payment): void
    {
        $this->rows[$payment->merchantUuid . ':' . $payment->merchantRef] = clone $payment;
    }

    public function findForMerchantPeriod(string $merchantUuid, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        $charges = array_filter($this->rows, static fn (Payment $payment): bool =>
            $payment->merchantUuid === $merchantUuid && $payment->createdAt >= $from && $payment->createdAt < $toExclusive);
        usort($charges, static fn (Payment $a, Payment $b): int => $a->createdAt <=> $b->createdAt);
        return array_map(static fn (Payment $payment): Payment => clone $payment, $charges);
    }
}
