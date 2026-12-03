<?php

namespace App\Policies;

use App\Models\SubjectFolder;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * A folder is its learner's alone. Anyone else gets a 404 — the same answer a
 * folder that never existed gets, so ids reveal nothing.
 */
class SubjectFolderPolicy
{
    public function update(User $user, SubjectFolder $folder): Response
    {
        return $this->owner($user, $folder);
    }

    public function delete(User $user, SubjectFolder $folder): Response
    {
        return $this->owner($user, $folder);
    }

    private function owner(User $user, SubjectFolder $folder): Response
    {
        return $folder->user()->is($user)
            ? Response::allow()
            : Response::denyAsNotFound(__('frontend.general.not-found'));
    }
}
