<?php

namespace App\Policies;

use App\Models\ApiToken;
use App\Models\User;

/**
 * Only administrators see, create, change and revoke tokens for the API
 * (E-261, E-264).
 */
class ApiTokenPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, ApiToken $token): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, ApiToken $token): bool
    {
        return $user->isAdmin();
    }
}
