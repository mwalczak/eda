<?php

declare(strict_types=1);

namespace App\Domain\Shared\Repository;

use App\Domain\Shared\Entity\InboxMessage;

interface InboxRepositoryInterface
{
    public function save(InboxMessage $message): void;

    public function exists(string $id): bool;
}
