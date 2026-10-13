<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth;

use App\Application\Contract\TokenVerifier;
use App\Application\Security\AuthenticatedMerchand;
use PDO;

final class MerchantApiKeyVerifier implements TokenVerifier
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function verify(string $token): ?AuthenticatedMerchand
    {
        if (!preg_match('/\Aepk_[0-9a-f]{64}\z/', $token)) {
            return null;
        }

        $statement = $this->pdo->prepare('SELECT uuid FROM public.merchants WHERE api_key_hash = :hash');
        $statement->execute(['hash' => hash('sha256', $token)]);
        $merchantUuid = $statement->fetchColumn();

        return $merchantUuid === false ? null : new AuthenticatedMerchand($merchantUuid);
    }
}
