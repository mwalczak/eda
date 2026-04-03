<?php

namespace App\Domain\Shared\Repository;

use App\Domain\Shared\Entity\OutboxMessage;

interface OutboxRepositoryInterface
{
    public function save(OutboxMessage $message): void;
    /**
     * @return OutboxMessage[]
     */
    public function findUnprocessed(int $limit = 10): array;
}
