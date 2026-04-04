<?php

declare(strict_types=1);

namespace App\Domain\Shared\Repository;

use App\Domain\Shared\Entity\OutboxMessage;

interface OutboxRepositoryInterface
{
    public function save(OutboxMessage $message): void;

    /**
     * Find UNSENT messages whose aggregate has no FAILED/DEAD predecessor.
     *
     * @return OutboxMessage[]
     */
    public function findProcessable(int $limit = 10): array;

    /**
     * Find FAILED messages that are due for retry.
     *
     * @return OutboxMessage[]
     */
    public function findRetryable(int $limit = 10): array;
}
