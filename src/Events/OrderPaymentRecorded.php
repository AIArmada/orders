<?php

declare(strict_types=1);

namespace AIArmada\Orders\Events;

use AIArmada\Orders\Events\Concerns\HasOrderOwnerTuple;
use AIArmada\Orders\Models\Order;

final class OrderPaymentRecorded
{
    use HasOrderOwnerTuple;

    public function __construct(
        public Order $order,
        public string $transactionId,
        public string $gateway,
        public int $amount,
        public string $occurredAt,
    ) {
        $this->hydrateOrderOwnerTuple($order);
    }
}
