<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Merchant\Merchant;
use App\Domain\Merchant\MerchantRepositoryInterface;
use PDO;

final class PdoMerchantRepository implements MerchantRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findByUuid(string $merchantUuid): ?Merchant
    {
        $statement = $this->pdo->prepare(
            'SELECT id, uuid, name, email FROM public.merchants WHERE uuid = :merchantUuid',
        );
        $statement->execute(['merchantUuid' => $merchantUuid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : new Merchant(
            uuid: $row['uuid'],
            email: $row['email'],
            name: $row['name'],
            id: (int) $row['id'],
        );
    }

    public function findWithActiveConfiguration(string $merchantUuid): ?Merchant
    {
        $statement = $this->pdo->prepare(
            'SELECT m.id, m.uuid, m.name, m.email, c.id AS configuration_id, p.code AS provider, c.currency
             FROM public.merchants m
             JOIN public.psp_providers p ON p.id = m.provider_id
             JOIN public.merchant_psp_configs c ON c.merchant_id = m.id AND c.provider_id = m.provider_id
             WHERE m.uuid = :merchantUuid',
        );
        $statement->execute(['merchantUuid' => $merchantUuid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : new Merchant(
            $row['uuid'],
            $row['email'],
            (int) $row['configuration_id'],
            $row['provider'],
            $row['currency'],
            $row['name'],
            id: (int) $row['id'],
        );
    }
}
