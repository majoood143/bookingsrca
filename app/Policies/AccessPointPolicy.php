<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AccessPoint;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class AccessPointPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AccessPoint');
    }

    public function view(AuthUser $authUser, AccessPoint $accessPoint): bool
    {
        return $authUser->can('View:AccessPoint');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AccessPoint');
    }

    public function update(AuthUser $authUser, AccessPoint $accessPoint): bool
    {
        return $authUser->can('Update:AccessPoint');
    }

    public function delete(AuthUser $authUser, AccessPoint $accessPoint): bool
    {
        return $authUser->can('Delete:AccessPoint');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:AccessPoint');
    }

    public function restore(AuthUser $authUser, AccessPoint $accessPoint): bool
    {
        return $authUser->can('Restore:AccessPoint');
    }

    public function forceDelete(AuthUser $authUser, AccessPoint $accessPoint): bool
    {
        return $authUser->can('ForceDelete:AccessPoint');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:AccessPoint');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:AccessPoint');
    }

    public function replicate(AuthUser $authUser, AccessPoint $accessPoint): bool
    {
        return $authUser->can('Replicate:AccessPoint');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:AccessPoint');
    }
}
