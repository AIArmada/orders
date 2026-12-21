<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Policies\Concerns\HandlesOrderRelationAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class OrderPaymentPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOrderRelationAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, Order::class, 'viewAny');
    }

    public function view(User $user, OrderPayment $payment): bool
    {
        return $this->canAccessOrder($user, $payment->order, 'view');
    }

    public function create(User $user): bool
    {
        return $this->canCreateForOwner($user, 'create');
    }

    public function update(User $user, OrderPayment $payment): bool
    {
        return $this->canAccessOrder($user, $payment->order, 'update');
    }

    public function delete(User $user, OrderPayment $payment): bool
    {
        return $this->canAccessOrder($user, $payment->order, 'update');
    }
}
