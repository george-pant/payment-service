<?php

declare(strict_types=1);

namespace App\Infrastructure\PaymentGateway;

use net\authorize\api\contract\v1\CreateTransactionRequest;
use net\authorize\api\contract\v1\CreateTransactionResponse;

class AuthorizeNetClient
{
    /**
     * Calls the Authorize.net sandbox without automatically retrying.
     * Returns null for a transport failure, non-200 response or missing response messages.
     *
     * @throws \JsonException If JSON encoding or decoding fails.
     * @throws \RuntimeException If the transport cannot be initialized.
     */
    public function createTransaction(CreateTransactionRequest $request): ?CreateTransactionResponse
    {
        // Use the SDK's request/response types without its payload-logging HTTP client.
        // This basic adapter is sandbox-only and sends exactly one request, without retries.
        $handle = curl_init('https://apitest.authorize.net/xml/v1/request.api');
        if ($handle === false) {
            throw new \RuntimeException('Could not initialize payment transport.');
        }

        try {
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode(['createTransactionRequest' => $request], JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $raw = curl_exec($handle);
            if ($raw === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                return null;
            }
        } finally {
            curl_close($handle);
        }

        // Authorize.net responses may begin with a UTF-8 BOM.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['messages'])) {
            return null;
        }
        $response = new CreateTransactionResponse();
        $response->set($data);

        return $response;
    }
}
