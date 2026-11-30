<?php

declare(strict_types=1);

namespace AIArmada\Orders\Events;

use AIArmada\Orders\Events\Concerns\HasOrderOwnerTuple;
use AIArmada\Orders\Models\Order;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;

final class OrderProcessingStarted
{
    use Dispatchable;
    use HasOrderOwnerTuple;
    use InteractsWithSockets;

    public readonly string $orderId;

    public function __construct(
        Order $order,
        public string $transactionId,
        public string $gateway,
    ) {
        $this->orderId = (string) $order->getKey();
        $this->hydrateOrderOwnerTuple($order);
    }
}
