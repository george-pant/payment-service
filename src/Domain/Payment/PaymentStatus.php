<?php

declare(strict_types=1);

namespace App\Domain\Payment;

enum PaymentStatus: string
{
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Unknown = 'unknown';
}
