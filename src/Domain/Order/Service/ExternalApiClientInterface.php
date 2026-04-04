<?php

declare(strict_types=1);

namespace App\Domain\Order\Service;

interface ExternalApiClientInterface
{
    public function sendOrderUpdate(string $orderId, string $status): void;
}
