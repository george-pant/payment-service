<?php

declare(strict_types=1);

namespace App\Application\Contract;

use App\Application\Security\AuthenticatedMerchand;

interface TokenVerifier
{
    public function verify(string $token): ?AuthenticatedMerchand;
}
