<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * A subject belongs to the learner who opened it and to nobody else — not even
 * to read. Anyone else is told it does not exist (404, not 403): whether another
 * learner's subject exists is not public.
 *
 * A guest's subject is the web session's business (ChatController::canAccess);
 * a policy only ever sees signed-in learners.
 */
class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): Response
    {
        return $this->owner($user, $conversation);
    }

    public function update(User $user, Conversation $conversation): Response
    {
        return $this->owner($user, $conversation);
    }

    private function owner(User $user, Conversation $conversation): Response
    {
        return $conversation->user()->is($user)
            ? Response::allow()
            : Response::denyAsNotFound(__('frontend.general.not-found'));
    }
}
