<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Payment\CardDetails;

final class TestCard
{
    public static function stripe(): CardDetails
    {
        return new CardDetails('4242424242424242', 12, 2030, '123', 'John Doe');
    }

    public static function authorize(): CardDetails
    {
        return new CardDetails('4111111111111111', 12, 2030, '900', 'John Doe');
    }

    public static function fields(): array
    {
        return [
            'card_number' => '4242424242424242',
            'expiration_month' => 12,
            'expiration_year' => 2030,
            'cvv' => '123',
            'holder_name' => 'John Doe',
        ];
    }
}
