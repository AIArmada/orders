<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies\Concerns;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Orders\Models\Order;
use Illuminate\Database\Eloquent\Model;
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

        return $action === 'view'
            && OwnerScopeConfigFactory::fromConfig('orders.owner')->includeGlobal
            && ! $order->hasOwner();
    }

    private function resolvePolicyOrder(Model $model): ?Order
    {
        if ($model->relationLoaded('order')) {
            $order = $model->getRelation('order');

            if ($order instanceof Order) {
                return $order;
            }
        }

        $orderId = $model->getAttribute('order_id');

        return is_string($orderId) || is_int($orderId)
            ? Order::query()->withoutOwnerScope()->find($orderId)
            : null;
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
