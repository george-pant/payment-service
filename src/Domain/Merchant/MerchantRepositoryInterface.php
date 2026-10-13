<?php

declare(strict_types=1);

namespace App\Domain\Merchant;

interface MerchantRepositoryInterface
{
    /**
     * Loads identity and contact details without requiring PSP configuration.
     *
     * @param string $merchantUuid Merchant UUID, not the internal numeric database ID.
     */
    public function findByUuid(string $merchantUuid): ?Merchant;
    /**
     * Loads the merchant with its selected PSP configuration.
     *
     * @param string $merchantUuid Merchant UUID, not the internal numeric database ID.
     * @return Merchant|null Null if the merchant or configuration is missing.
     */
    public function findWithActiveConfiguration(string $merchantUuid): ?Merchant;
}
