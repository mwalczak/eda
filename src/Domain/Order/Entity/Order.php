<?php

declare(strict_types=1);

namespace App\Domain\Order\Entity;

class Order
{
    private string $id;
    private OrderStatus $status;
    private int $version;

    public function __construct(string $id, OrderStatus $status)
    {
        $this->id = $id;
        $this->status = $status;
        $this->version = 1;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function updateStatus(OrderStatus $status): void
    {
        $this->status = $status;
        $this->version++;
    }
}
