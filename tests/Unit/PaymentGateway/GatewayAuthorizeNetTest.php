<?php

declare(strict_types=1);

namespace Tests\Unit\PaymentGateway;

use App\Application\Exception\GatewayUnavailable;
use App\Application\Exception\InvalidPaymentInput;
use App\Application\Payment\ChargeRequest;
use App\Domain\Merchant\Merchant;
use App\Domain\Payment\PaymentStatus;
use App\Infrastructure\PaymentGateway\AuthorizeNetClient;
use App\Infrastructure\PaymentGateway\AuthorizeNetGateway;
use net\authorize\api\contract\v1 as Anet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestCard;

final class GatewayAuthorizeNetTest extends TestCase
{
    private function gateway(AuthorizeNetClient $client): AuthorizeNetGateway
    {
        return new AuthorizeNetGateway($client, 'test-login', 'test-key');
    }

    private function merchant(): Merchant
    {
        return new Merchant('merchant', 'merchant_b@example.invalid', 1, 'authorize_net', 'USD');
    }

    private function request(string $currency = 'USD'): ChargeRequest
    {
        return new ChargeRequest('merchant', 1099, $currency, TestCard::authorize(), 'ORDER-001', 'Order #1');
    }

    private function response(string $code, ?string $error = null): Anet\CreateTransactionResponse
    {
        $transaction = ['responseCode' => $code, 'transId' => '123456'];
        if ($error !== null) {
            $transaction['errors'] = [['errorCode' => $error, 'errorText' => 'Sensitive provider detail']];
        }
        $response = new Anet\CreateTransactionResponse();
        $response->set([
            'messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]],
            'transactionResponse' => $transaction,
        ]);
        return $response;
    }

    public function testMapsSandboxCardPlatformCredentialsAndIntegerMinorUnits(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->once())->method('createTransaction')->with(
            $this->callback(static function (Anet\CreateTransactionRequest $request): bool {
                $transaction = $request->getTransactionRequest();
                return $request->getMerchantAuthentication()->getName() === 'test-login'
                    && $request->getMerchantAuthentication()->getTransactionKey() === 'test-key'
                    && $transaction->getTransactionType() === 'authCaptureTransaction'
                    && $transaction->getAmount() === '10.99'
                    && $transaction->getCurrencyCode() === 'USD'
                    && $transaction->getPayment()->getCreditCard()->getCardNumber() === '4111111111111111'
                    && $transaction->getPayment()->getCreditCard()->getCardCode() === '900'
                    && $transaction->getPayment()->getCreditCard()->getExpirationDate() === '2030-12'
                    && $transaction->getOrder()->getDescription() === 'Order #1'
                    && $transaction->getOrder()->getInvoiceNumber() === '0123456789abcdef0123'
                    && $request->getRefId() === '0123456789abcdef0123';
            }),
        )->willReturn($this->response('1'));
        $result = $this->gateway($client)->charge($this->request(), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
        $this->assertSame(PaymentStatus::Succeeded, $result->status);
        $this->assertSame('123456', $result->providerReference);
    }

    public static function outcomes(): array
    {
        return [
            'decline' => ['2', null, PaymentStatus::Failed, 'payment_declined'],
            'invalid provider request' => ['3', '33', PaymentStatus::Failed, 'invalid_provider_request'],
            'fraud review' => ['4', null, PaymentStatus::Unknown, 'provider_outcome_unknown'],
            'duplicate' => ['3', '11', PaymentStatus::Unknown, 'provider_duplicate_transaction'],
        ];
    }

    #[DataProvider('outcomes')]
    public function testMapsOutcomesWithoutExposingProviderDetails(
        string $code,
        ?string $error,
        PaymentStatus $status,
        string $reason,
    ): void {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->once())->method('createTransaction')->willReturn($this->response($code, $error));
        $result = $this->gateway($client)->charge($this->request(), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
        $this->assertSame($status, $result->status);
        $this->assertSame($reason, $result->failureReason);
        $this->assertSame('authorize_net', $result->failureDetails['provider']);
        $this->assertSame($code, $result->failureDetails['response_code']);
        if ($error !== null) {
            $this->assertSame($error, $result->failureDetails['code']);
            $this->assertSame('Sensitive provider detail', $result->failureDetails['description']);
        }
        if ($error === '11') {
            $this->assertNull($result->providerReference);
        }
    }

    public function testConnectionFailureIsUnknownAndIsNotRetried(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->once())->method('createTransaction')->willThrowException(new \RuntimeException('Transport failure'));
        $result = $this->gateway($client)->charge($this->request(), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
        $this->assertSame(PaymentStatus::Unknown, $result->status);
    }

    public function testMissingResponseIsUnknown(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->once())->method('createTransaction')->willReturn(null);
        $this->assertSame(
            PaymentStatus::Unknown,
            $this->gateway($client)->charge($this->request(), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123')->status,
        );
    }

    public function testMissingCredentialsAreRejectedBeforeSending(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->never())->method('createTransaction');
        $this->expectException(GatewayUnavailable::class);
        (new AuthorizeNetGateway($client, 'test-login', ''))->charge($this->request(), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
    }

    public function testCurrencyMismatchDoesNotSendACharge(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->never())->method('createTransaction');
        $result = $this->gateway($client)->charge($this->request('EUR'), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    public function testMissingAccountCurrencyIsIdentifiedBeforeSending(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->never())->method('createTransaction');
        $merchant = new Merchant('merchant', 'merchant_b@example.invalid', 1, 'authorize_net');
        try {
            $this->gateway($client)->charge($this->request(), $merchant, '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
            $this->fail('Missing account currency was accepted.');
        } catch (GatewayUnavailable $exception) {
            $this->assertSame('missing_currency', $exception->failureDetails['code']);
        }
    }

    public function testTokenInputIsRejectedWithoutCallingAuthorizeNet(): void
    {
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->never())->method('createTransaction');
        $request = new ChargeRequest('merchant', 100, 'USD', null, 'key', token: 'pm_card_visa');
        $this->expectException(InvalidPaymentInput::class);
        $this->gateway($client)->charge($request, $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
    }

    public function testProviderAuthenticationErrorIsUnavailable(): void
    {
        $response = new Anet\CreateTransactionResponse();
        $response->set(['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00007', 'text' => 'Invalid authentication']]]]);
        $client = $this->createMock(AuthorizeNetClient::class);
        $client->expects($this->once())->method('createTransaction')->willReturn($response);
        $this->expectException(GatewayUnavailable::class);
        $this->gateway($client)->charge($this->request(), $this->merchant(), '00000000-0000-4000-8000-000000000010', '0123456789abcdef0123');
    }
}
