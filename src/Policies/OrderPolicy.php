<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Policies\Concerns\HandlesOrderRelationAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class OrderPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOrderRelationAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, Order::class, 'viewAny');
    }

    public function view(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order, 'view');
    }

    public function create(User $user): bool
    {
        return $this->canCreateForOwner($user, 'create');
    }

    public function update(User $user, Order $order): bool
    {
        if ($order->isFinal()) {
            return false;
        }

        return $this->canAccessOrder($user, $order, 'update');
    }

    public function addNote(User $user, Order $order): bool
    {
        if (! $this->view($user, $order)) {
            return false;
        }

        return $this->canAccessOrder($user, $order, 'update')
            || $this->canAccessOrder($user, $order, 'addNote');
    }

    public function delete(User $user, Order $order): bool
    {
        return $this->canAccessOrder($user, $order, 'delete');
    }

    public function cancel(User $user, Order $order): bool
    {
        if (! $order->canBeCanceled()) {
            return false;
        }

        return $this->canAccessOrder($user, $order, 'cancel');
    }

    public function refund(User $user, Order $order): bool
    {
        if (! $order->canBeRefunded()) {
            return false;
        }

        return $this->canAccessOrder($user, $order, 'refund');
    }
}
