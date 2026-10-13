<?php

declare(strict_types=1);

namespace App\Application\Payment;

use App\Domain\Payment\PaymentStatus;

final readonly class ChargeResult
{
    /**
     * @param array<string, string|int>|null $failureDetails
     *     Selected provider diagnostics, such as codes, description and request ID.
     */
    public function __construct(
        public PaymentStatus $status,
        public ?string $providerReference = null,
        public ?string $failureReason = null,
        public ?array $failureDetails = null,
    ) {
        if (!in_array($status, [PaymentStatus::Succeeded, PaymentStatus::Failed, PaymentStatus::Unknown], true)) {
            throw new \InvalidArgumentException('Invalid gateway result.');
        }
    }
}
