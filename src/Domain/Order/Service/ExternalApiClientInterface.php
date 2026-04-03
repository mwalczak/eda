<?php

declare(strict_types=1);

namespace App\Domain\Order\Service;

interface ExternalApiClientInterface
{
    /**
     * Send an order status update to the External downstream system.
     *
     * @throws \RuntimeException when the API call fails
     */
    public function sendOrderUpdate(string $orderId, string $status): void;
}
