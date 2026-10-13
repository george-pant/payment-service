<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Contract\MerchantNotifier;
use App\Application\Exception\MerchantUnavailable;
use App\Application\Report\SendPaymentReport;
use App\Domain\Merchant\Merchant;
use App\Domain\Merchant\MerchantRepositoryInterface;
use App\Domain\Payment\Payment;
use App\Domain\Payment\PaymentRepositoryInterface;
use App\Domain\Payment\PaymentStatus;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryPaymentRepository;

final class SendPaymentReportTest extends TestCase
{
    private function useCase(PaymentRepositoryInterface $payments, MerchantNotifier $notifier): SendPaymentReport
    {
        $merchants = $this->createMock(MerchantRepositoryInterface::class);
        $merchants->expects($this->never())->method('findWithActiveConfiguration');
        $merchants->expects($this->once())->method('findByUuid')->with('merchant-a')
            ->willReturn(new Merchant('merchant-a', 'merchant_a@example.invalid', name: 'Merchant_A'));
        return new SendPaymentReport(
            $merchants,
            $payments,
            $notifier,
        );
    }

    public function testReportIncludesBothBoundaryDatesAndAllStatusesForOnlyOneMerchant(): void
    {
        $from = new DateTimeImmutable('2026-10-01 UTC');
        $to = new DateTimeImmutable('2026-10-02 UTC');

        $payments = new InMemoryPaymentRepository();
        foreach ([
            ['start', 'merchant-a', '2026-10-01T00:00:00Z', PaymentStatus::Succeeded],
            ['end', 'merchant-a', '2026-10-02T23:59:59Z', PaymentStatus::Failed],
            ['pending', 'merchant-a', '2026-10-02T12:00:00Z', PaymentStatus::Unknown],
            ['before', 'merchant-a', '2026-09-30T23:59:59Z', PaymentStatus::Succeeded],
            ['after', 'merchant-a', '2026-10-03T00:00:00Z', PaymentStatus::Succeeded],
            ['other-merchant', 'merchant-b', '2026-10-01T12:00:00Z', PaymentStatus::Succeeded],
        ] as [$ref, $merchant, $date, $status]) {
            $payments->reserve(new Payment(
                $ref,
                $merchant,
                $ref,
                1,
                1099,
                'EUR',
                'fingerprint',
                $status,
                createdAt: new DateTimeImmutable($date),
            ));
        }
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->once())->method('paymentReport')->with(
            $this->callback(static fn (Merchant $merchant): bool => $merchant->uuid === 'merchant-a'
                && $merchant->email === 'merchant_a@example.invalid'),
            $this->callback(function (array $charges): bool {
                $this->assertSame(['start', 'pending', 'end'], array_map(
                    static fn (Payment $payment): string => $payment->merchantRef,
                    $charges,
                ));
                $this->assertSame([PaymentStatus::Succeeded, PaymentStatus::Unknown, PaymentStatus::Failed], array_map(
                    static fn (Payment $payment): PaymentStatus => $payment->status,
                    $charges,
                ));
                return true;
            }),
            $from,
            $to,
        );
        $this->useCase($payments, $notifier)->execute(
            'merchant-a',
            $from,
            $to,
        );
    }

    public function testEmptyPeriodStillSendsAReport(): void
    {
        $from = new DateTimeImmutable('2026-10-01 UTC');
        $to = new DateTimeImmutable('2026-10-01 UTC');

        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->once())->method('paymentReport')->with(
            $this->callback(static fn (Merchant $merchant): bool => $merchant->uuid === 'merchant-a'),
            [],
            $from,
            $to,
        );
        $this->useCase(new InMemoryPaymentRepository(), $notifier)->execute(
            'merchant-a',
            $from,
            $to,
        );
    }

    public function testReversedDateRangeIsRejectedBeforeLoadingMerchantOrSendingEmail(): void
    {
        $merchants = $this->createMock(MerchantRepositoryInterface::class);
        $merchants->expects($this->never())->method('findWithActiveConfiguration');
        $merchants->expects($this->never())->method('findByUuid');
        $payments = $this->createMock(PaymentRepositoryInterface::class);
        $payments->expects($this->never())->method('findForMerchantPeriod');
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->never())->method('paymentReport');
        $useCase = new SendPaymentReport(
            $merchants,
            $payments,
            $notifier,
        );
        $this->expectException(\InvalidArgumentException::class);
        $useCase->execute('merchant-a', new DateTimeImmutable('2026-10-02 UTC'), new DateTimeImmutable('2026-10-01 UTC'));
    }

    public function testUnknownMerchantDoesNotSendAReport(): void
    {
        $merchants = $this->createMock(MerchantRepositoryInterface::class);
        $merchants->expects($this->never())->method('findWithActiveConfiguration');
        $merchants->expects($this->once())->method('findByUuid')->willReturn(null);
        $payments = $this->createMock(PaymentRepositoryInterface::class);
        $payments->expects($this->never())->method('findForMerchantPeriod');
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->never())->method('paymentReport');
        $useCase = new SendPaymentReport(
            $merchants,
            $payments,
            $notifier,
        );
        $this->expectException(MerchantUnavailable::class);
        $useCase->execute('missing', new DateTimeImmutable('2026-10-01 UTC'), new DateTimeImmutable('2026-10-01 UTC'));
    }

    public function testNotificationFailurePropagatesToTheCaller(): void
    {
        $notifier = $this->createMock(MerchantNotifier::class);
        $notifier->expects($this->once())->method('paymentReport')->willThrowException(new \RuntimeException('SMTP unavailable'));
        $useCase = $this->useCase(new InMemoryPaymentRepository(), $notifier);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SMTP unavailable');
        $useCase->execute(
            'merchant-a',
            new DateTimeImmutable('2026-10-01 UTC'),
            new DateTimeImmutable('2026-10-01 UTC'),
        );
    }
}
