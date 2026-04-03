<?php

declare(strict_types=1);

namespace App\Application\Order\Command;

readonly class UpdateOrderStatusCommand
{
    public function __construct(
        public string $orderId,
        public string $status,
    ) {}
}
