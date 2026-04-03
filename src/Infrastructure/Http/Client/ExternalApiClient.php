<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Client;

use App\Domain\Order\Service\ExternalApiClientInterface;

class ExternalApiClient implements ExternalApiClientInterface
{
    public function sendOrderUpdate(string $orderId, string $status): void
    {
        // TODO: implement actual HTTP call to External API
        throw new \RuntimeException('ExternalApiClient not yet implemented — use a test double in tests');
    }
}
