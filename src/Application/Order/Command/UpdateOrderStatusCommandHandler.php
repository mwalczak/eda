<?php

declare(strict_types=1);

namespace App\Application\Order\Command;

use App\Domain\Order\Entity\Order;
use App\Domain\Order\Entity\OrderStatus;
use App\Domain\Order\Repository\OrderRepositoryInterface;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Ramsey\Uuid\Uuid;

class UpdateOrderStatusCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private OutboxRepositoryInterface $outboxRepository,
    ) {}

    public function __invoke(UpdateOrderStatusCommand $command): void
    {
        $status = OrderStatus::from($command->status);

        $order = $this->orderRepository->findById($command->orderId);

        if ($order === null) {
            $order = new Order($command->orderId, $status);
        } else {
            $order->updateStatus($status);
        }

        $this->orderRepository->save($order);

        $outboxMessage = new OutboxMessage(
            Uuid::uuid4()->toString(),
            $command->orderId,
            'Order',
            $order->getVersion(),
            'OrderStatusChanged',
            json_encode([
                'order_id' => $command->orderId,
                'status' => $command->status,
            ], JSON_THROW_ON_ERROR),
        );

        $this->outboxRepository->save($outboxMessage);
    }
}
