<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controller;

use App\Application\Order\Command\UpdateOrderStatusCommand;
use App\Application\Order\Command\UpdateOrderStatusCommandHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class OrderEventController
{
    public function __construct(
        private UpdateOrderStatusCommandHandler $handler,
        private EntityManagerInterface $entityManager,
    ) {}

    #[Route('/api/order-events', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $content = $request->getContent();
        assert(is_string($content));

        /** @var array{order_id: string, status: string} $data */
        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        $this->entityManager->wrapInTransaction(function () use ($data): void {
            ($this->handler)(new UpdateOrderStatusCommand(
                orderId: $data['order_id'],
                status: $data['status'],
            ));
        });

        return new JsonResponse(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }
}
