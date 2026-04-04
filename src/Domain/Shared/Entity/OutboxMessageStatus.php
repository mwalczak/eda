<?php

declare(strict_types=1);

namespace App\Domain\Shared\Entity;

enum OutboxMessageStatus: string
{
    case UNSENT = 'unsent';
    case PROCESSED = 'processed';
    case FAILED = 'failed';
    case DEAD = 'dead';
}
