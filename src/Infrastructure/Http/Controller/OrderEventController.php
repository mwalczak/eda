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
        private readonly UpdateOrderStatusCommandHandler $handler,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/api/order-events', name: 'api_order_events', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        /** @var array{order_id: string, status: string} $data */
        $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->entityManager->beginTransaction();

        try {
            ($this->handler)(new UpdateOrderStatusCommand(
                orderId: $data['order_id'],
                status: $data['status'],
            ));

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();

            throw $e;
        }

        return new JsonResponse(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }
}
