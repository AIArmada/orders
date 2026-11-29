<?php

declare(strict_types=1);

namespace AIArmada\Orders\Runtime;

use AIArmada\Orders\Models\Order;
use Closure;

interface OrderDeletion
{
    /** @param Closure(): (?bool) $delete */
    public function execute(Order $order, bool $force, Closure $delete): ?bool;
}
