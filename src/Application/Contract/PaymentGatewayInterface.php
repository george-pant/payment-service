<?php

declare(strict_types=1);

namespace App\Application\Contract;

use App\Application\Payment\ChargeRequest;
use App\Application\Payment\ChargeResult;
use App\Domain\Merchant\Merchant;

interface PaymentGatewayInterface
{
    /**
     * Checks provider-specific input without performing a charge.
     *
     * @throws \App\Application\Exception\InvalidPaymentInput
     */
    public function validate(ChargeRequest $request): void;

    /**
     * Charges through the provider selected for the merchant.
     *
     * @param string $providerIdempotencyKey Stable UUID used where supported.
     * @param string $providerRequestRef Stable 20-character correlation reference.
     *
     * @throws \App\Application\Exception\InvalidPaymentInput
     * @throws \App\Application\Exception\GatewayUnavailable
     */
    public function charge(ChargeRequest $request, Merchant $merchant, string $providerIdempotencyKey, string $providerRequestRef): ChargeResult;
}
