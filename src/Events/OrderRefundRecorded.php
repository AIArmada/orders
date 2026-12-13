<?php

declare(strict_types=1);

namespace AIArmada\Orders\Events;

use AIArmada\Orders\Events\Concerns\HasOrderOwnerTuple;
use AIArmada\Orders\Models\Order;

final class OrderRefundRecorded
{
    use HasOrderOwnerTuple;

    public function __construct(
        public Order $order,
        public int $amount,
        public string $reason,
        public string $refundId,
        public string $occurredAt,
    ) {
        $this->hydrateOrderOwnerTuple($order);
    }
}
