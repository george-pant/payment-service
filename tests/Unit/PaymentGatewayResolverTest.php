<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Contract\PaymentGatewayInterface;
use App\Application\Exception\GatewayUnavailable;
use App\Application\Payment\PaymentGatewayResolver;
use App\Domain\Merchant\Merchant;
use App\Infrastructure\PaymentGateway\StripeGateway;
use PHPUnit\Framework\TestCase;
use Stripe\StripeClient;

final class PaymentGatewayResolverTest extends TestCase
{
    public function testResolvesStripeWithoutPuttingProviderLogicInUseCase(): void
    {
        $stripe = new StripeGateway(new StripeClient(), 'sk_test_unit_dummy_not_real');
        $merchant = new Merchant('merchant', 'merchant_a@example.invalid', 1, 'stripe');
        $this->assertSame($stripe, (new PaymentGatewayResolver(['stripe' => $stripe]))->resolve($merchant));
    }

    public function testUnimplementedProviderIsRejectedBeforeCharging(): void
    {
        $merchant = new Merchant('merchant', 'merchant_a@example.invalid', 1, 'unsupported');
        $this->expectException(GatewayUnavailable::class);
        (new PaymentGatewayResolver(['stripe' => new StripeGateway(new StripeClient(), 'sk_test_unit_dummy_not_real')]))->resolve($merchant);
    }

    public function testResolvesAuthorizeNetAndCanSwitchTheSameMerchant(): void
    {
        $stripe = $this->createStub(PaymentGatewayInterface::class);
        $authorize = $this->createStub(PaymentGatewayInterface::class);
        $resolver = new PaymentGatewayResolver(['stripe' => $stripe, 'authorize_net' => $authorize]);
        $this->assertSame($stripe, $resolver->resolve(
            new Merchant('merchant', 'merchant_a@example.invalid', 1, 'stripe'),
        ));
        $this->assertSame($authorize, $resolver->resolve(
            new Merchant('merchant', 'merchant_a@example.invalid', 2, 'authorize_net'),
        ));
    }
}
