<?php

declare(strict_types=1);

namespace App\Application\Payment;

final readonly class CardDetails
{
    public function __construct(
        #[\SensitiveParameter]
        public string $number,
        public int $expirationMonth,
        public int $expirationYear,
        #[\SensitiveParameter]
        public string $cvv,
        public ?string $holderName = null,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['card' => '[redacted]'];
    }
}
