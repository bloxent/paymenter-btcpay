<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay;

use App\Models\User;

class Policy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('admin.bxbtcpay.view');
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user): bool
    {
        return $user->hasPermission('admin.bxbtcpay.update');
    }

    public function delete(User $user): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
