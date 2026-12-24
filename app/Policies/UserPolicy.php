<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function accessAdmin(User $user): bool
    {
        return (bool) $user->is_admin && (bool) $user->is_active;
    }
}
