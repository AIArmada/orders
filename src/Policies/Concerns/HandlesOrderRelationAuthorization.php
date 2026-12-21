<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies\Concerns;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Orders\Models\Order;
use Illuminate\Foundation\Auth\User;

trait HandlesOrderRelationAuthorization
{
    private function canAccessOrder(User $user, Order $order, string $action): bool
    {
        if (! $user->can(PermissionKey::forModel(Order::class, $action))) {
            return false;
        }

        if (! OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled) {
            return true;
        }

        $owner = OwnerContext::resolve();

        if ($owner === null) {
            return OwnerContext::isExplicitGlobal() && ! $order->hasOwner();
        }

        if ($order->belongsToOwner($owner)) {
            return true;
        }

        return OwnerScopeConfigFactory::fromConfig('orders.owner')->includeGlobal && ! $order->hasOwner();
    }

    private function canCreateForOwner(User $user, string $action): bool
    {
        if (! $user->can(PermissionKey::forModel(Order::class, $action))) {
            return false;
        }

        if (! OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled) {
            return true;
        }

        return OwnerContext::resolve() !== null || OwnerContext::isExplicitGlobal();
    }
}
