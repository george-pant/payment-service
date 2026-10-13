<?php

declare(strict_types=1);

namespace App\Application\Security;

final readonly class AuthenticatedMerchand
{
    public function __construct(public string $uuid)
    {
    }
}
