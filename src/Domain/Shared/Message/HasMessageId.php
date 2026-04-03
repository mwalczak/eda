<?php

declare(strict_types=1);

namespace App\Domain\Shared\Message;

interface HasMessageId
{
    public function getMessageId(): string;
}
