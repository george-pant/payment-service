<?php

declare(strict_types=1);

namespace App\Infrastructure\PaymentGateway;

use App\Application\Contract\PaymentGatewayInterface;
use App\Application\Exception\GatewayUnavailable;
use App\Application\Exception\InvalidPaymentInput;
use App\Application\Payment\ChargeRequest;
use App\Application\Payment\ChargeResult;
use App\Domain\Merchant\Merchant;
use App\Domain\Payment\PaymentStatus;
use net\authorize\api\contract\v1 as Anet;
use Throwable;

final class AuthorizeNetGateway implements PaymentGatewayInterface
{
    public function __construct(
        private readonly AuthorizeNetClient $client,
        private readonly string $apiLoginId,
        private readonly string $transactionKey,
    ) {
    }

    public function validate(ChargeRequest $request): void
    {
        if ($request->card === null) {
            throw new InvalidPaymentInput('Authorize.net accepts card data only.');
        }
    }

    public function charge(
        ChargeRequest $request,
        Merchant $merchant,
        string $providerIdempotencyKey,
        string $providerRequestRef,
    ): ChargeResult {
        $this->validate($request);
        $this->validateConfiguration($merchant);
        // Authorize.net accounts process one configured currency.
        if ($request->currency !== $merchant->currency) {
            return new ChargeResult(
                PaymentStatus::Failed,
                failureReason: 'invalid_provider_request',
                failureDetails: $this->failureDetails('currency_mismatch', 'Currency does not match the configured account.'),
            );
        }
        $providerRequest = $this->buildRequest($request, $providerRequestRef);

        try {
            $response = $this->client->createTransaction($providerRequest);
        } catch (Throwable $exception) {
            return new ChargeResult(
                PaymentStatus::Unknown,
                failureReason: 'provider_outcome_unknown',
                failureDetails: $this->failureDetails('transport_error', $exception->getMessage()),
            );
        }

        return $this->mapResponse($response);
    }

    private function validateConfiguration(Merchant $merchant): void
    {
        if ($this->apiLoginId === '' || $this->transactionKey === '') {
            throw new GatewayUnavailable(['provider' => 'authorize_net', 'code' => 'missing_credentials',
                'description' => 'AUTHORIZENET_API_LOGIN_ID and AUTHORIZENET_TRANSACTION_KEY must be set in the app environment.']);
        }
        if ($merchant->currency === null || $merchant->currency === '') {
            throw new GatewayUnavailable(['provider' => 'authorize_net', 'code' => 'missing_currency',
                'description' => 'The selected merchant PSP configuration requires an account currency.']);
        }
    }

    private function buildRequest(ChargeRequest $request, string $providerRequestRef): Anet\CreateTransactionRequest
    {
        $authentication = new Anet\MerchantAuthenticationType();
        $authentication->setName($this->apiLoginId);
        $authentication->setTransactionKey($this->transactionKey);

        $transaction = new Anet\TransactionRequestType();
        $transaction->setTransactionType('authCaptureTransaction');
        // Both supported currencies use cents; avoid floating-point amount conversion.
        $transaction->setAmount(intdiv($request->amount, 100) . '.' . str_pad((string) ($request->amount % 100), 2, '0', STR_PAD_LEFT));
        $transaction->setCurrencyCode($request->currency);
        $card = new Anet\CreditCardType();
        $card->setCardNumber($request->card->number);
        $card->setExpirationDate(sprintf('%04d-%02d', $request->card->expirationYear, $request->card->expirationMonth));
        $card->setCardCode($request->card->cvv);
        $payment = new Anet\PaymentType();
        $payment->setCreditCard($card);
        $transaction->setPayment($payment);
        if ($request->card->holderName !== null) {
            $name = explode(' ', $request->card->holderName, 2);
            $billing = new Anet\CustomerAddressType();
            $billing->setFirstName($name[0]);
            $billing->setLastName($name[1] ?? '');
            $transaction->setBillTo($billing);
        }
        $correlationId = $providerRequestRef;
        $order = new Anet\OrderType();
        $order->setInvoiceNumber($correlationId);
        if ($request->description !== null) {
            $order->setDescription($request->description);
        }
        $transaction->setOrder($order);

        $duplicateWindow = new Anet\SettingType();
        $duplicateWindow->setSettingName('duplicateWindow');
        $duplicateWindow->setSettingValue('120');
        $transaction->setTransactionSettings([$duplicateWindow]);

        $providerRequest = new Anet\CreateTransactionRequest();
        $providerRequest->setMerchantAuthentication($authentication);
        $providerRequest->setTransactionRequest($transaction);
        // Correlation only: refId is not a provider idempotency key.
        $providerRequest->setRefId($correlationId);

        return $providerRequest;
    }

    private function mapResponse(?Anet\CreateTransactionResponse $response): ChargeResult
    {
        if ($response === null) {
            return new ChargeResult(
                PaymentStatus::Unknown,
                failureReason: 'provider_outcome_unknown',
                failureDetails: $this->failureDetails('no_response', 'No valid response received from Authorize.net.'),
            );
        }
        foreach ($response->getMessages()?->getMessage() ?? [] as $message) {
            if (in_array($message->getCode(), ['E00007', 'E00008'], true)) {
                throw new GatewayUnavailable($this->failureDetails($message->getCode(), $message->getText()));
            }
        }
        $result = $response->getTransactionResponse();
        if ($result === null) {
            $message = ($response->getMessages()?->getMessage() ?? [])[0] ?? null;
            return $response->getMessages()?->getResultCode() === 'Error'
                ? new ChargeResult(
                    PaymentStatus::Failed,
                    failureReason: 'invalid_provider_request',
                    failureDetails: $this->failureDetails($message?->getCode(), $message?->getText()),
                )
                : new ChargeResult(
                    PaymentStatus::Unknown,
                    failureReason: 'provider_outcome_unknown',
                    failureDetails: $this->failureDetails('invalid_response', 'No transaction result received.'),
                );
        }
        $reference = $result->getTransId();
        $reference = $reference === null || $reference === '' || $reference === '0' ? null : $reference;
        $code = (string) $result->getResponseCode();
        if ($code === '1' && $reference !== null) {
            return new ChargeResult(PaymentStatus::Succeeded, $reference);
        }
        // Duplicate detection is not Stripe-style idempotency. Never re-submit or
        // treat a duplicate response as proof that this particular payment succeeded.
        foreach ($result->getErrors() ?? [] as $error) {
            if ((string) $error->getErrorCode() === '11') {
                return new ChargeResult(
                    PaymentStatus::Unknown,
                    failureReason: 'provider_duplicate_transaction',
                    failureDetails: $this->failureDetails((string) $error->getErrorCode(), $error->getErrorText(), $code),
                );
            }
        }

        $error = ($result->getErrors() ?? [])[0] ?? null;
        $details = $this->failureDetails(
            $error?->getErrorCode() ?? $code,
            $error?->getErrorText() ?? match ($code) {
                '2' => 'Payment declined.',
                '3' => 'Transaction request rejected.',
                '4' => 'Transaction held for review.',
                default => 'Payment outcome requires reconciliation.',
            },
            $code,
        );
        return match ($code) {
            '2' => new ChargeResult(PaymentStatus::Failed, $reference, 'payment_declined', $details),
            '3' => new ChargeResult(PaymentStatus::Failed, $reference, 'invalid_provider_request', $details),
            default => new ChargeResult(PaymentStatus::Unknown, $reference, 'provider_outcome_unknown', $details),
        };
    }

    private function failureDetails(?string $code, ?string $description, ?string $responseCode = null): array
    {
        return array_filter([
            'provider' => 'authorize_net',
            'operation' => 'charge',
            'code' => $code,
            'description' => $description,
            'response_code' => $responseCode,
        ], static fn ($value): bool => $value !== null);
    }

}
