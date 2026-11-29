<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments\Api;

interface PaymentConfirmationDelivery
{
    public function deliver(
        string $orderId,
        ?string $ownerType,
        string | int | null $ownerId,
        string $transactionId,
        string $gateway,
    ): void;
}
