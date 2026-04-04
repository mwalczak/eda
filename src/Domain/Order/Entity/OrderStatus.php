<?php

declare(strict_types=1);

namespace App\Domain\Order\Entity;

enum OrderStatus: string
{
    case CREATED = 'created';
    case PAID = 'paid';
    case SENT = 'sent';
    case DELIVERED = 'delivered';
}
