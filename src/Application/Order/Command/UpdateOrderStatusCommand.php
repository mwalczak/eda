<?php

declare(strict_types=1);

namespace App\Application\Order\Command;

class UpdateOrderStatusCommand
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $status,
    ) {
    }
}
