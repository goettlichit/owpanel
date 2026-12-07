<?php

namespace App\Policies;

use App\Models\DockerApp;
use App\Models\User;

/**
 * Docker apps are for administrators only (E-163, E-222,
 * docs/SICHERHEIT.md "Docker-Apps" rule 1). Customers neither see nor reach
 * them.
 */
class DockerAppPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, DockerApp $app): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Changes wait while the app is being removed.
     */
    public function update(User $user, DockerApp $app): bool
    {
        return $user->isAdmin() && $app->status !== DockerApp::STATUS_REMOVING;
    }

    public function delete(User $user, DockerApp $app): bool
    {
        return $user->isAdmin() && $app->status !== DockerApp::STATUS_REMOVING;
    }

    /**
     * Showing the variables is logged (E-222).
     */
    public function viewSecrets(User $user, DockerApp $app): bool
    {
        return $user->isAdmin();
    }
}
