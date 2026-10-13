<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Contract\MerchantNotifier;
use App\Application\Contract\PaymentGatewayInterface;
use App\Application\Contract\PaymentGatewayResolverInterface;
use App\Application\Exception\IdempotencyConflict;
use App\Application\Exception\InvalidPaymentInput;
use App\Application\Payment\CardDetails;
use App\Application\Payment\ChargePayment;
use App\Application\Payment\ChargeRequest;
use App\Application\Payment\ChargeResult;
use App\Domain\Merchant\Merchant;
use App\Domain\Merchant\MerchantRepositoryInterface;
use App\Domain\Payment\Payment;
use App\Domain\Payment\PaymentRepositoryInterface;
use App\Domain\Payment\PaymentStatus;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Support\InMemoryPaymentRepository;
use Tests\Support\TestCard;

final class ChargePaymentTest extends TestCase
{
    private const MERCHANT = '00000000-0000-0000-0000-000000000001';

    private function request(int $amount = 100): ChargeRequest
    {
        return new ChargeRequest(self::MERCHANT, $amount, 'EUR', TestCard::stripe(), 'test-key');
    }

    private function useCase(PaymentRepositoryInterface $payments, PaymentGatewayInterface $gateway, MerchantNotifier $notifier, ?LoggerInterface $logger = null): ChargePayment
    {
        $merchant = new Merchant(self::MERCHANT, 'merchant_a@example.invalid', 1, 'stripe');
        $merchants = $this->createMock(MerchantRepositoryInterface::class);
        $merchants->expects($this->once())->method('findWithActiveConfiguration')->with(self::MERCHANT)->willReturn($merchant);
        $resolver = $this->createMock(PaymentGatewayResolverInterface::class);
        $resolver->expects($this->once())->method('resolve')->with($merchant)->willReturn($gateway);
        return new ChargePayment(
            $merchants,
            $payments,
            $resolver,
            $notifier,
            $logger ?? new NullLogger(),
        );
    }

    public function testPersistsBeforeChargingAndReplaysWithoutChargingOrEmailingAgain(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willReturnCallback(function (ChargeRequest $request, Merchant $merchant, string $key, string $ref) use ($payments): ChargeResult {
            $row = $payments->findByMerchantRef(self::MERCHANT, 'test-key');
            $this->assertSame(PaymentStatus::Processing, $row->status);
            $this->assertNotNull($row->id);
            $this->assertSame($row->providerIdempotencyKey, $key);
            $this->assertSame($row->providerRequestRef, $ref);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $key);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{20}$/', $ref);
            return new ChargeResult(PaymentStatus::Succeeded, 'pi_test');
        });
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->once())->method('paymentSucceeded');
        $useCase = $this->useCase($payments, $gateway, $notifier);
        $first = $useCase->execute($this->request());
        $again = $useCase->execute($this->request());
        $this->assertSame($first->uuid, $again->uuid);
        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->providerIdempotencyKey, $again->providerIdempotencyKey);
        $this->assertSame($first->providerRequestRef, $again->providerRequestRef);
        $this->assertSame(PaymentStatus::Succeeded, $again->status);
        $this->assertNotNull($again->notificationSentAt);
        $this->assertEquals($first->notificationSentAt, $again->notificationSentAt);
        $this->assertNull($again->notificationError);
        $this->assertSame([PaymentStatus::Succeeded], $payments->savedStatuses);
    }

    public function testChangedPayloadWithSameKeyConflicts(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willReturn(new ChargeResult(PaymentStatus::Succeeded, 'pi_test'));
        $useCase = $this->useCase($payments, $gateway, $this->createStub(MerchantNotifier::class));
        $useCase->execute($this->request());
        $this->expectException(IdempotencyConflict::class);
        $useCase->execute($this->request(200));
    }

    public function testWrongProviderInputIsRejectedBeforePersistingOrCharging(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('validate')->willThrowException(new InvalidPaymentInput());
        $gateway->expects($this->never())->method('charge');
        $useCase = $this->useCase($payments, $gateway, $this->createStub(MerchantNotifier::class));
        try {
            $useCase->execute($this->request());
            $this->fail('Invalid provider input was accepted.');
        } catch (InvalidPaymentInput $exception) {
            $this->assertSame([], $payments->rows);
        }
    }

    public function testDescriptionIsPersistedAndChangingItWithTheSameKeyConflicts(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willReturn(new ChargeResult(PaymentStatus::Succeeded, 'pi_test'));
        $useCase = $this->useCase($payments, $gateway, $this->createStub(MerchantNotifier::class));
        $request = new ChargeRequest(self::MERCHANT, 100, 'EUR', TestCard::stripe(), 'test-key', 'Order #1');
        $useCase->execute($request);
        $stored = $payments->findByMerchantRef(self::MERCHANT, 'test-key');
        $this->assertSame('Order #1', $stored->description);
        $this->assertSame($stored->uuid, $useCase->execute($request)->uuid);
        $this->expectException(IdempotencyConflict::class);
        $useCase->execute(new ChargeRequest(self::MERCHANT, 100, 'EUR', TestCard::stripe(), 'test-key', 'Order #2'));
    }

    public function testRetryFingerprintContainsOnlyBusinessParameters(): void
    {
        $this->assertSame(hash('sha256', json_encode([
            'amount' => 100,
            'currency' => 'EUR',
            'description' => null,
            'token' => null,
        ], JSON_THROW_ON_ERROR)), $this->request()->fingerprint());
    }

    public function testFingerprintDistinguishesDescriptionFromTokenWithTheSameValue(): void
    {
        $descriptionRequest = new ChargeRequest(
            self::MERCHANT,
            100,
            'EUR',
            TestCard::authorize(),
            'test-key',
            description: 'pm_card_visa',
        );
        $tokenRequest = new ChargeRequest(
            self::MERCHANT,
            100,
            'EUR',
            null,
            'test-key',
            token: 'pm_card_visa',
        );

        $this->assertNotSame($descriptionRequest->fingerprint(), $tokenRequest->fingerprint());
    }

    public function testCardDetailsDoNotEnterThePersistedRetryFingerprint(): void
    {
        $otherCard = new CardDetails('4111111111111111', 1, 2031, '900');
        $request = new ChargeRequest(self::MERCHANT, 100, 'EUR', $otherCard, 'test-key');
        $this->assertSame($this->request()->fingerprint(), $request->fingerprint());
    }

    public function testTimeoutIsUnknownAndNeverRetried(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willThrowException(new \RuntimeException('timeout'));
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->never())->method('paymentSucceeded');
        $useCase = $this->useCase($payments, $gateway, $notifier);
        $this->assertSame(PaymentStatus::Unknown, $useCase->execute($this->request())->status);
        $this->assertSame(PaymentStatus::Unknown, $useCase->execute($this->request())->status);
    }

    public function testNotificationFailureDoesNotChangeSuccessfulPayment(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willReturn(new ChargeResult(PaymentStatus::Succeeded, 'pi_test'));
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->once())->method('paymentSucceeded')->willThrowException(new \RuntimeException('smtp down'));
        $payment = $this->useCase($payments, $gateway, $notifier)->execute($this->request());
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $stored = $payments->findByMerchantRef(self::MERCHANT, 'test-key');
        $this->assertSame(PaymentStatus::Succeeded, $stored->status);
        $this->assertNull($stored->notificationSentAt);
        $this->assertSame('smtp down', $stored->notificationError);
        $this->assertSame('smtp down', $payment->notificationError);
    }

    public function testDeclineIsPersistedWithoutEmail(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willReturn(new ChargeResult(PaymentStatus::Failed, 'pi_declined', 'payment_declined'));
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->never())->method('paymentSucceeded');
        $this->assertSame(PaymentStatus::Failed, $this->useCase($payments, $gateway, $notifier)->execute($this->request())->status);
    }

    public function testFailureDetailsAreLoggedPersistedAndReturnedOnReplay(): void
    {
        $details = ['provider' => 'stripe', 'code' => 'card_declined', 'description' => 'Your card was declined.', 'request_id' => 'req_example'];
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->once())->method('charge')->willReturn(
            new ChargeResult(PaymentStatus::Failed, 'pi_declined', 'payment_declined', $details),
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Payment provider failure', $this->callback(
            static fn (array $context): bool => isset($context['payment_id'])
                && $context['merchant_id'] === self::MERCHANT && $context['code'] === 'card_declined'
                && $context['request_id'] === 'req_example',
        ));
        $useCase = $this->useCase($payments, $gateway, $this->createStub(MerchantNotifier::class), $logger);
        $first = $useCase->execute($this->request());
        $replay = $useCase->execute($this->request());
        $this->assertSame($details, $first->failureDetails);
        $this->assertSame($details, $replay->failureDetails);
        $this->assertSame($details, $payments->findByMerchantRef(self::MERCHANT, 'test-key')->failureDetails);
    }
    public function testLosingConcurrentReservationDoesNotCallProvider(): void
    {
        $request = $this->request();
        $winner = new Payment(
            '00000000-0000-4000-8000-000000000099',
            self::MERCHANT,
            'test-key',
            1,
            100,
            'EUR',
            $request->fingerprint(),
            PaymentStatus::Processing,
        );
        $payments = $this->createMock(PaymentRepositoryInterface::class);
        $payments->method('findByMerchantRef')->willReturnOnConsecutiveCalls(null, $winner);
        $payments->expects($this->once())->method('reserve')->willReturn(false);
        $payments->expects($this->never())->method('save');
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects($this->never())->method('charge');
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->never())->method('paymentSucceeded');
        $this->assertSame($winner, $this->useCase($payments, $gateway, $notifier)->execute($request));
    }


    public function testGatewayConfigurationErrorIsNotLoggedAgainBeforeRethrowing(): void
    {
        $payments = new InMemoryPaymentRepository();
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $exception = new \App\Application\Exception\GatewayUnavailable([
            'provider' => 'stripe', 'code' => 'authentication_error',
        ]);
        $gateway->expects($this->once())->method('charge')->willThrowException($exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('log');
        $logger->expects($this->never())->method('warning');
        $logger->expects($this->never())->method('error');
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->never())->method('paymentSucceeded');
        try {
            $this->useCase($payments, $gateway, $notifier, $logger)->execute($this->request());
            $this->fail('Expected gateway configuration error.');
        } catch (\App\Application\Exception\GatewayUnavailable $caught) {
            $this->assertSame($exception, $caught);
            $stored = $payments->findByMerchantRef(self::MERCHANT, 'test-key');
            $this->assertSame(PaymentStatus::Failed, $stored->status);
            $this->assertSame($exception->failureDetails, $stored->failureDetails);
        }
    }
}
