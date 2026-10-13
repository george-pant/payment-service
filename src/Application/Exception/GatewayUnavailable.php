<?php

declare(strict_types=1);

namespace App\Application\Exception;

final class GatewayUnavailable extends \RuntimeException
{
    /**
     * @param array<string, string|int>|null $failureDetails
     *     Provider error details: error code, message and request ID.
     */
    public function __construct(public readonly ?array $failureDetails = null)
    {
        parent::__construct('Payment provider is unavailable.');
    }
}
