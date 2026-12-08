<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LuckyDraw;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class LuckyDrawPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:LuckyDraw');
    }

    public function view(AuthUser $authUser, LuckyDraw $luckyDraw): bool
    {
        return $authUser->can('View:LuckyDraw');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:LuckyDraw');
    }

    public function update(AuthUser $authUser, LuckyDraw $luckyDraw): bool
    {
        return $authUser->can('Update:LuckyDraw');
    }

    public function delete(AuthUser $authUser, LuckyDraw $luckyDraw): bool
    {
        return $authUser->can('Delete:LuckyDraw');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:LuckyDraw');
    }

    public function restore(AuthUser $authUser, LuckyDraw $luckyDraw): bool
    {
        return $authUser->can('Restore:LuckyDraw');
    }

    public function forceDelete(AuthUser $authUser, LuckyDraw $luckyDraw): bool
    {
        return $authUser->can('ForceDelete:LuckyDraw');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:LuckyDraw');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:LuckyDraw');
    }

    public function replicate(AuthUser $authUser, LuckyDraw $luckyDraw): bool
    {
        return $authUser->can('Replicate:LuckyDraw');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:LuckyDraw');
    }
}
