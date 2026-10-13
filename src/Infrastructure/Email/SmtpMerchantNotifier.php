<?php

declare(strict_types=1);

namespace App\Infrastructure\Email;

use App\Application\Contract\MerchantNotifier;
use App\Domain\Merchant\Merchant;
use App\Domain\Payment\Payment;
use DateTimeImmutable;

final class SmtpMerchantNotifier implements MerchantNotifier
{
    public function __construct(
        private readonly SmtpEmailSender $email,
        private readonly EmailTemplateRenderer $templates,
    ) {
    }

    public function paymentSucceeded(Merchant $merchant, Payment $payment): void
    {
        $this->email->send(
            $merchant->email,
            'Payment successful',
            $this->templates->render('payment-success', compact('merchant', 'payment')),
        );
    }

    public function paymentReport(
        Merchant $merchant,
        array $payments,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): void {
        $this->email->send(
            $merchant->email,
            'Payment report: ' . $from->format('Y-m-d') . ' to ' . $to->format('Y-m-d'),
            $this->templates->render('payment-report', [
                'merchant' => $merchant,
                'charges' => $payments,
                'from' => $from,
                'to' => $to,
            ]),
        );
    }
}
