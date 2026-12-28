<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Policies\Concerns\HandlesOrderRelationAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class OrderItemPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOrderRelationAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, Order::class, 'viewAny');
    }

    public function view(User $user, OrderItem $item): bool
    {
        $order = $this->resolvePolicyOrder($item);

        if (! $order instanceof Order) {
            if ($item->exists || $item->getKey() !== null) {
                return false;
            }

            return $this->hasModelPermission($user, Order::class, 'view');
        }

        return $this->canAccessOrder($user, $order, 'view');
    }

    public function create(User $user): bool
    {
        return $this->canCreateForOwner($user, 'create');
    }

    public function update(User $user, OrderItem $item): bool
    {
        $order = $this->resolvePolicyOrder($item);

        if (! $order instanceof Order || ! $order->canBeModified()) {
            return false;
        }

        return $this->canAccessOrder($user, $order, 'update');
    }

    public function delete(User $user, OrderItem $item): bool
    {
        $order = $this->resolvePolicyOrder($item);

        if (! $order instanceof Order || ! $order->canBeModified()) {
            return false;
        }

        return $this->canAccessOrder($user, $order, 'update');
    }
}
