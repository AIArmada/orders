<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class OrderItemPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, Order::class, 'viewAny');
    }

    public function view(User $user, OrderItem $item): bool
    {
        return $this->hasModelPermission($user, Order::class, 'view');
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, Order::class, 'create');
    }

    public function update(User $user, OrderItem $item): bool
    {
        if ($item->order->isFinal()) {
            return false;
        }

        return $this->hasModelPermission($user, Order::class, 'update');
    }

    public function delete(User $user, OrderItem $item): bool
    {
        if ($item->order->isFinal()) {
            return false;
        }

        return $this->hasModelPermission($user, Order::class, 'update');
    }
}
