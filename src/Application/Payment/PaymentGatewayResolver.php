<?php

declare(strict_types=1);

namespace App\Application\Payment;

use App\Application\Contract\PaymentGatewayInterface;
use App\Application\Contract\PaymentGatewayResolverInterface;
use App\Application\Exception\GatewayUnavailable;
use App\Domain\Merchant\Merchant;

final class PaymentGatewayResolver implements PaymentGatewayResolverInterface
{
    /** @param array<string, PaymentGatewayInterface> $gateways */
    public function __construct(private readonly array $gateways)
    {
    }

    public function resolve(Merchant $merchant): PaymentGatewayInterface
    {
        return $this->gateways[$merchant->provider] ?? throw new GatewayUnavailable();
    }
}
