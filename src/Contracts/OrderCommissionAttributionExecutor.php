<?php

declare(strict_types=1);

namespace AIArmada\Orders\Contracts;

use AIArmada\Orders\Events\CommissionAttributionRequired;
use Closure;

interface OrderCommissionAttributionExecutor
{
    /** @param Closure(CommissionAttributionRequired): void $attribution */
    public function execute(CommissionAttributionRequired $event, ?string $ownerType, ?string $ownerId, Closure $attribution): void;
}
