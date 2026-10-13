<?php

declare(strict_types=1);

namespace App\Domain\Merchant;

final readonly class Merchant
{
    public function __construct(
        /** Public merchant UUID; database foreign keys use the numeric merchants.id. */
        public string $uuid,
        public string $email,
        public ?int $configurationId = null,
        public ?string $provider = null,
        public ?string $currency = null,
        public string $name = '',
        /** Internal numeric database ID; null for an unpersisted merchant. */
        public ?int $id = null,
    ) {
    }
}
