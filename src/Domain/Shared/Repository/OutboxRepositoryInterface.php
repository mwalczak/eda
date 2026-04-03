<?php

namespace App\Domain\Shared\Repository;

use App\Domain\Shared\Entity\OutboxMessage;

interface OutboxRepositoryInterface
{
    public function save(OutboxMessage $message): void;

    /**
     * Find UNSENT messages for a given channel whose aggregate has no FAILED/DEAD predecessor.
     *
     * @return OutboxMessage[]
     */
    public function findProcessable(int $limit = 10, string $channel = 'kafka'): array;

    /**
     * Find FAILED messages for a given channel that are due for retry.
     *
     * @return OutboxMessage[]
     */
    public function findRetryable(int $limit = 10, string $channel = 'kafka'): array;
}
