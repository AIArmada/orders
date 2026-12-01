<?php

declare(strict_types=1);

namespace AIArmada\Orders\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Orders\Models\Order;
use Closure;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

trait AssertsOrderOwnerBoundary
{
    private function assertOwnerBoundaryForMutation(Order $order, string $operation): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled) {
            return;
        }

        $owner = OwnerContext::resolve();

        if ($order->hasOwner()) {
            if ($owner === null) {
                throw new RuntimeException(sprintf(
                    'A matching owner context is required for %s when mutating owned orders. Use OwnerContext::withOwner($owner, ...).',
                    $operation,
                ));
            }

            if (! $order->belongsToOwner($owner)) {
                throw new RuntimeException(sprintf(
                    'Cross-owner mutation blocked for %s. The current owner context does not match the order owner.',
                    $operation,
                ));
            }

            return;
        }

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf(
                'Explicit global owner context is required for %s when mutating global orders. Use OwnerContext::withOwner(null, ...).',
                $operation,
            ),
        );

        if (! OwnerContext::isExplicitGlobal()) {
            throw new RuntimeException(sprintf(
                'Explicit global owner context is required for %s when mutating global orders. Use OwnerContext::withOwner(null, ...).',
                $operation,
            ));
        }
    }

    protected function afterCommitInOwner(Order $order, Closure $callback): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled) {
            $order->getConnection()->afterCommit($callback);

            return;
        }

        $owner = $this->ownerForDispatch($order);
        $order->getConnection()->afterCommit(static fn () => OwnerContext::withOwner($owner, $callback));
    }

    private function ownerForDispatch(Order $order): ?Model
    {
        $current = OwnerContext::resolve();

        if ($current !== null && $order->belongsToOwner($current)) {
            return $current;
        }

        if (! $order->hasOwner() && OwnerContext::isExplicitGlobal()) {
            return null;
        }

        return OwnerContext::fromTypeAndIdOrFail($order->owner_type, $order->owner_id);
    }
}
