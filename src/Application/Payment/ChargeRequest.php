<?php

declare(strict_types=1);

namespace App\Application\Payment;

final readonly class ChargeRequest
{
    public function __construct(
        /** Public merchant UUID; database foreign keys use the numeric merchants.id. */
        public string $merchantUuid,
        public int $amount,
        public string $currency,
        public ?CardDetails $card,
        public string $merchantRef,
        public ?string $description = null,
        public ?string $token = null,
    ) {
    }

    /**
     * Hashes amount, currency, description and token for retry comparison.
     * Excludes merchant reference, raw card details and CVV.
     */
    public function fingerprint(): string
    {
        // The merchant reference identifies the business payment. Never persist
        // raw card data, CVV, or a hash of those values as its retry fingerprint.
        return hash('sha256', json_encode([
            'amount' => $this->amount,
            'currency' => $this->currency,
            'description' => $this->description,
            'token' => $this->token,
        ], JSON_THROW_ON_ERROR));
    }
}
