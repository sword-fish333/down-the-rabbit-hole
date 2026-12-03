<?php

namespace App\Services\FrontEnd;

use App\Models\User;
use App\Services\Gamification\RankingService;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * The changes a learner makes to their own account — the same rules whether
 * they arrive from the profile page or from the API.
 */
class ProfileService
{
    public function __construct(private readonly RankingService $rankings) {}

    /**
     * Save the learner's details. A changed address is unverified again, and
     * the old signed link — it hashes the previous address — stops working on
     * its own.
     *
     * @param  array<string, mixed>  $details
     */
    public function updateDetails(User $user, array $details): void
    {
        if ($details['email'] !== $user->email) {
            $user->forceFill(['email_verified_at' => null]);
        }

        $user->update($details);
    }

    /**
     * Set a new password, and revoke every API token but the one making this
     * request. Tokens never expire on their own, so this is how a learner signs
     * a lost phone out.
     */
    public function changePassword(User $user, string $password): void
    {
        $user->update(['password' => $password]);

        $others = $user->tokens();
        $current = $user->currentAccessToken();

        if ($current instanceof PersonalAccessToken) {
            $others->whereKeyNot($current->getKey());
        }

        $others->delete();
    }

    /**
     * Join or leave the boards. They are cached for minutes, and without the
     * flush, joining is followed by a board you are visibly not on — which
     * reads as the switch having failed, on the one feature a learner has to
     * opt into.
     */
    public function setRanked(User $user, bool $ranked): void
    {
        $user->update(['ranked' => $ranked]);

        $this->rankings->forgetBoards();
    }

    /**
     * Swap the learner's picture. The new file is stored before the old one is
     * deleted, so a failed upload leaves the old picture in place rather than a
     * reference to a file that is gone. False (and logged) on failure.
     */
    public function replaceAvatar(User $user, UploadedFile $file): bool
    {
        $previous = $user->profile_image;

        try {
            $user->update(['profile_image' => saveFileToStorage($file, User::IMAGES_DIRECTORY)]);
        } catch (Throwable $e) {
            fullLog($e);

            return false;
        }

        // Best effort: the learner already has their new picture, and a stray
        // old file is not worth failing the request over. rescue() reports it.
        rescue(fn () => deleteFile($previous, User::IMAGES_DIRECTORY));

        return true;
    }
}
