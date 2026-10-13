<?php

declare(strict_types=1);

namespace App\Application\Report;

use App\Application\Contract\MerchantNotifier;
use App\Application\Exception\MerchantUnavailable;
use App\Domain\Merchant\MerchantRepositoryInterface;
use App\Domain\Payment\PaymentRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

final class SendPaymentReport
{
    public function __construct(
        private readonly MerchantRepositoryInterface $merchants,
        private readonly PaymentRepositoryInterface $payments,
        private readonly MerchantNotifier $notifier,
    ) {
    }

    /**
     * Sends all recorded charges for the merchant, including an empty report.
     * Dates are normalized to UTC calendar days; both boundary days are included.
     *
     * @param string $merchantUuid Merchant UUID.
     *
     * @throws \InvalidArgumentException If the date range is reversed.
     * @throws MerchantUnavailable If the merchant does not exist.
     */
    public function execute(string $merchantUuid, DateTimeImmutable $from, DateTimeImmutable $to): void
    {
        $utc = new DateTimeZone('UTC');
        $from = $from->setTimezone($utc)->setTime(0, 0);
        $to = $to->setTimezone($utc)->setTime(0, 0);
        if ($from > $to) {
            throw new \InvalidArgumentException('The start date must not be after the end date.');
        }

        $merchant = $this->merchants->findByUuid($merchantUuid);
        if ($merchant === null) {
            throw new MerchantUnavailable();
        }
        $charges = $this->payments->findForMerchantPeriod($merchantUuid, $from, $to->modify('+1 day'));
        $this->notifier->paymentReport($merchant, $charges, $from, $to);
    }
}
