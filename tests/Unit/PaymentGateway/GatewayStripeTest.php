<?php

declare(strict_types=1);

namespace Tests\Unit\PaymentGateway;

use App\Application\Exception\GatewayUnavailable;
use App\Application\Exception\InvalidPaymentInput;
use App\Application\Payment\ChargeRequest;
use App\Domain\Merchant\Merchant;
use App\Domain\Payment\PaymentStatus;
use App\Infrastructure\PaymentGateway\StripeGateway;
use PHPUnit\Framework\TestCase;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\Service\PaymentIntentService;
use Stripe\StripeClient;
use Tests\Support\TestCard;

final class GatewayStripeTest extends TestCase
{
    private const API_KEY = 'sk_test_unit_dummy_not_real';
    private const IDEMPOTENCY_KEY = '00000000-0000-4000-8000-000000000010';
    private const REQUEST_REF = '0123456789abcdef0123';

    private function merchant(): Merchant
    {
        return new Merchant(
            '00000000-0000-0000-0000-000000000001',
            'merchant_a@example.invalid',
            1,
            'stripe',
        );
    }

    private function request(?string $description = null): ChargeRequest
    {
        return new ChargeRequest(
            $this->merchant()->uuid,
            100,
            'EUR',
            null,
            'key',
            $description,
            token: 'pm_card_visa',
        );
    }

    public function testMapsRequestAndUsesPlatformCredentialsAndStableProviderKey(): void
    {
        $service = $this->createMock(PaymentIntentService::class);
        $service->expects($this->once())->method('create')->with(
            $this->callback(static fn (array $params): bool => $params['amount'] === 100
                && $params['currency'] === 'eur' && $params['payment_method'] === 'pm_card_visa'
                && $params['confirm'] === true && $params['description'] === 'Order #GGA-435167'),
            $this->callback(static fn (array $options): bool => $options['api_key'] === self::API_KEY
                && $options['idempotency_key'] === self::IDEMPOTENCY_KEY),
        )->willReturn(PaymentIntent::constructFrom(['id' => 'pi_test', 'status' => 'succeeded']));
        $client = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $client->expects($this->once())->method('getService')->with('paymentIntents')->willReturn($service);
        $result = (new StripeGateway($client, self::API_KEY))->charge(
            $this->request('Order #GGA-435167'),
            $this->merchant(),
            self::IDEMPOTENCY_KEY,
            self::REQUEST_REF,
        );
        $this->assertSame(PaymentStatus::Succeeded, $result->status);
        $this->assertSame('pi_test', $result->providerReference);
    }

    public function testConnectionFailureIsUnknown(): void
    {
        $service = $this->createMock(PaymentIntentService::class);
        $service->expects($this->once())->method('create')->willThrowException(new ApiConnectionException('timeout'));
        $client = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $client->expects($this->once())->method('getService')->with('paymentIntents')->willReturn($service);
        $result = (new StripeGateway($client, self::API_KEY))->charge(
            $this->request(),
            $this->merchant(),
            self::IDEMPOTENCY_KEY,
            self::REQUEST_REF,
        );
        $this->assertSame(PaymentStatus::Unknown, $result->status);
    }

    public function testRejectsLiveKeysWithoutCallingStripe(): void
    {
        $client = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $client->expects($this->never())->method('getService');
        $this->expectException(GatewayUnavailable::class);
        (new StripeGateway($client, 'sk_live_unit_dummy_not_real'))->charge(
            $this->request(),
            $this->merchant(),
            self::IDEMPOTENCY_KEY,
            self::REQUEST_REF,
        );
    }

    public function testMissingKeyIsRejectedOnlyWhenStripeIsUsed(): void
    {
        $client = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $client->expects($this->never())->method('getService');
        $gateway = new StripeGateway($client, '');
        $this->expectException(GatewayUnavailable::class);
        $gateway->charge(
            $this->request(),
            $this->merchant(),
            self::IDEMPOTENCY_KEY,
            self::REQUEST_REF,
        );
    }

    public function testCardInputIsRejectedWithoutCallingStripe(): void
    {
        $client = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $client->expects($this->never())->method('getService');
        $request = new ChargeRequest(
            $this->merchant()->uuid,
            100,
            'EUR',
            TestCard::stripe(),
            'key',
        );
        $this->expectException(InvalidPaymentInput::class);
        (new StripeGateway($client, self::API_KEY))->charge(
            $request,
            $this->merchant(),
            self::IDEMPOTENCY_KEY,
            self::REQUEST_REF,
        );
    }

    public function testDeclineRetainsSelectedProviderDetailsWithoutFullResponse(): void
    {
        $message = 'Your card has insufficient funds.';
        $exception = CardException::factory(
            $message,
            402,
            null,
            [
                'error' => [
                    'code' => 'card_declined',
                    'decline_code' => 'insufficient_funds',
                    'message' => $message,
                    'payment_intent' => [
                        'id' => 'pi_declined',
                        'status' => 'requires_payment_method',
                    ],
                    'payment_method' => [
                        'card' => [
                            'number' => '4242424242424242',
                            'cvc' => '123',
                        ],
                    ],
                ],
            ],
            ['Request-Id' => 'req_example'],
            'card_declined',
            'insufficient_funds',
        );
        $intents = $this->createMock(PaymentIntentService::class);
        $intents->expects($this->once())->method('create')->willThrowException($exception);
        $client = $this->getMockBuilder(StripeClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getService'])
            ->getMock();
        $client->expects($this->once())->method('getService')->with('paymentIntents')->willReturn($intents);
        $result = (new StripeGateway($client, self::API_KEY))->charge(
            $this->request(),
            $this->merchant(),
            self::IDEMPOTENCY_KEY,
            self::REQUEST_REF,
        );
        $this->assertSame(PaymentStatus::Failed, $result->status);
        $this->assertSame('pi_declined', $result->providerReference);
        $this->assertSame('card_declined', $result->failureDetails['code']);
        $this->assertSame('insufficient_funds', $result->failureDetails['decline_code']);
        $this->assertSame('req_example', $result->failureDetails['request_id']);
        $this->assertSame(402, $result->failureDetails['http_status']);
        $this->assertSame('charge', $result->failureDetails['operation']);
        $this->assertSame($message, $result->failureDetails['description']);
        $this->assertArrayNotHasKey('payment_method', $result->failureDetails);
        $this->assertArrayNotHasKey('error', $result->failureDetails);
    }
}
