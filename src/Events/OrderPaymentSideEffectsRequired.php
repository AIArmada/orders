<?php

declare(strict_types=1);

namespace AIArmada\Orders\Events;

final readonly class OrderPaymentSideEffectsRequired
{
    public string $orderId;

    public ?string $owner_type;

    public ?string $owner_id;

    public bool $owner_is_global;

    public string $transactionId;

    public string $gateway;

    public bool $settled;

    public function __construct(OrderPaid $event)
    {
        $this->orderId = (string) $event->order->getKey();
        $this->owner_type = $event->owner_type;
        $this->owner_id = $event->owner_id;
        $this->owner_is_global = $event->owner_is_global;
        $this->transactionId = $event->transactionId;
        $this->gateway = $event->gateway;
        $this->settled = $event->settled;
    }
}
