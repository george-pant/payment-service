<?php

declare(strict_types=1);

namespace App\Application\Contract;

use App\Domain\Merchant\Merchant;
use App\Domain\Payment\Payment;
use DateTimeImmutable;

interface MerchantNotifier
{
    /**
     * Sends a success notification without updating payment records.
     * Sending failures propagate to the caller.
     */
    public function paymentSucceeded(Merchant $merchant, Payment $payment): void;

    /**
     * Sends a report for the supplied inclusive UTC date range.
     * Sending failures propagate to the caller.
     *
     * @param list<Payment> $payments
     */
    public function paymentReport(
        Merchant $merchant,
        array $payments,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): void;
}
