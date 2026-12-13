<?php

namespace App\Services\Media;

use App\Models\User;
use App\Services\RoleService;

/**
 * W-0449 - the one check for who can change films in the video manager.
 *
 * An operator can. The agent of an active organization (role R-23) can, unless
 * the box turns that off in config('cga.media_local.upload.role_holders').
 * Everybody else reads the page and changes nothing. Uploads write real files,
 * so the demo waiver does not open this gate.
 */
class VideoManagerAccess
{
    public function __construct(private readonly RoleService $roles) {}

    public function allows(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ((bool) $user->is_operator) {
            return true;
        }

        if (! (bool) config('cga.media_local.upload.role_holders', true)) {
            return false;
        }

        try {
            return $this->roles->hasOrgAgency((string) $user->getKey());
        } catch (\Throwable) {
            // A box with no organizations table has no role holders.
            return false;
        }
    }
}
