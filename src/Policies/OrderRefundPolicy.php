<?php

declare(strict_types=1);

namespace AIArmada\Orders\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderRefund;
use AIArmada\Orders\Policies\Concerns\HandlesOrderRelationAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class OrderRefundPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOrderRelationAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, Order::class, 'viewAny');
    }

    public function view(User $user, OrderRefund $refund): bool
    {
        return $this->canAccessOrder($user, $refund->order, 'view');
    }

    public function create(User $user): bool
    {
        return $this->canCreateForOwner($user, 'refund');
    }

    public function update(User $user, OrderRefund $refund): bool
    {
        return $this->canAccessOrder($user, $refund->order, 'refund');
    }

    public function delete(User $user, OrderRefund $refund): bool
    {
        return $this->canAccessOrder($user, $refund->order, 'refund');
    }
}
